// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

//! codenav-analyzer: extracts definitions, scopes and identifier occurrences
//! from source files for Phabricator's code navigation.
//!
//!   codenav-analyzer --version
//!   codenav-analyzer analyze < request.json > response.json
//!   codenav-analyzer analyze-file LANGUAGE PATH     (for debugging)
//!   codenav-analyzer dump LANGUAGE PATH             (prints the syntax tree)
//!   codenav-analyzer prepare PATH                   (prints the text as parsed)

mod cpp;
mod model;

use std::io::{Read, Write};
use std::panic::{self, AssertUnwindSafe};
use std::process::ExitCode;

use model::{FileRequest, FileResult, Request, Response};

/// Reported with every response and stored with each diff's analysis. When
/// the output changes in a way that makes stored results wrong, bump
/// `CodeNavDiffSummary::FORMAT` in Phabricator too: that is what makes it
/// analyze stored diffs again. The grammar's commit is part of the version,
/// since a new grammar changes results.
const VERSION: &str = concat!(
    env!("CARGO_PKG_VERSION"),
    "+mozcpp.50f61cd7"
);

// The walk recurses along the syntax tree, whose depth cpp.rs limits.
const STACK_SIZE: usize = 256 * 1024 * 1024;

fn analyze_file(file: &FileRequest, context: &cpp::Context) -> FileResult {
    let mut result = FileResult {
        id: file.id.clone(),
        ..Default::default()
    };
    let outcome = match file.language.as_str() {
        // A bug that panics on one file fails only that file.
        "cpp" | "c" => panic::catch_unwind(AssertUnwindSafe(|| {
            cpp::analyze(&file.text, &mut result, context)
        }))
        .unwrap_or_else(|_| Err("internal error".to_string())),
        _ => {
            result.status = "unsupported".into();
            return result;
        }
    };
    match outcome {
        Ok(()) => {
            // Gecko's macros often confuse the parser locally; the lines are
            // reported in syntaxErrors, but the rest of the file is fine.
            result.status = if file.complete {
                "ok".into()
            } else {
                "partial".into()
            };
        }
        Err(error) => {
            result = FileResult {
                id: file.id.clone(),
                status: "error".into(),
                error: Some(error),
                ..Default::default()
            };
        }
    }
    result
}

fn run(args: Vec<String>) -> Result<(), String> {
    match args.get(1).map(String::as_str) {
        Some("--version") => {
            println!("{}", VERSION);
            Ok(())
        }
        Some("analyze") => {
            let mut input = String::new();
            std::io::stdin()
                .read_to_string(&mut input)
                .map_err(|e| e.to_string())?;
            let request: Request = serde_json::from_str(&input).map_err(|e| e.to_string())?;
            let mut context = cpp::Context::default();
            for file in request.files.iter().filter(|f| f.context) {
                if matches!(file.language.as_str(), "cpp" | "c") {
                    let more = panic::catch_unwind(|| cpp::collect_context(&file.text));
                    if let Ok(Ok(more)) = more {
                        context.merge(more);
                    }
                }
            }
            let response = Response {
                version: VERSION.to_string(),
                files: request
                    .files
                    .iter()
                    .filter(|f| !f.context)
                    .map(|f| analyze_file(f, &context))
                    .collect(),
            };
            let stdout = std::io::stdout();
            let mut out = stdout.lock();
            serde_json::to_writer(&mut out, &response).map_err(|e| e.to_string())?;
            out.write_all(b"\n").map_err(|e| e.to_string())
        }
        Some("analyze-file") => {
            let (language, path) = (arg(&args, 2)?, arg(&args, 3)?);
            let text = std::fs::read_to_string(path).map_err(|e| e.to_string())?;
            let file = FileRequest {
                id: path.to_string(),
                path: path.to_string(),
                language: language.to_string(),
                text,
                complete: true,
                context: false,
            };
            let response = Response {
                version: VERSION.to_string(),
                files: vec![analyze_file(&file, &cpp::Context::default())],
            };
            println!(
                "{}",
                serde_json::to_string_pretty(&response).map_err(|e| e.to_string())?
            );
            Ok(())
        }
        Some("prepare") => {
            let path = arg(&args, 2)?;
            let text = std::fs::read_to_string(path).map_err(|e| e.to_string())?;
            print!("{}", cpp::prepare_for_debugging(&text));
            Ok(())
        }
        Some("dump") => {
            let path = arg(&args, 3)?;
            let text = std::fs::read_to_string(path).map_err(|e| e.to_string())?;
            let mut parser = tree_sitter::Parser::new();
            parser
                .set_language(&tree_sitter_mozcpp::LANGUAGE.into())
                .map_err(|e| e.to_string())?;
            let tree = parser.parse(&text, None).ok_or("parse failed")?;
            println!("{}", tree.root_node().to_sexp());
            Ok(())
        }
        _ => Err("usage: codenav-analyzer (--version | analyze | analyze-file LANG PATH | dump LANG PATH)".into()),
    }
}

fn arg(args: &[String], index: usize) -> Result<&str, String> {
    args.get(index)
        .map(String::as_str)
        .ok_or_else(|| "missing argument".to_string())
}

fn main() -> ExitCode {
    // Panics are caught per file and reported in its result.
    panic::set_hook(Box::new(|info| eprintln!("codenav-analyzer: {}", info)));
    let args: Vec<String> = std::env::args().collect();
    let child = std::thread::Builder::new()
        .stack_size(STACK_SIZE)
        .spawn(move || run(args))
        .expect("spawn analyzer thread");
    match child.join() {
        Ok(Ok(())) => ExitCode::SUCCESS,
        Ok(Err(message)) => {
            eprintln!("codenav-analyzer: {}", message);
            ExitCode::FAILURE
        }
        Err(_) => {
            eprintln!("codenav-analyzer: internal error");
            ExitCode::FAILURE
        }
    }
}
