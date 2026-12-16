// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

//! The analyzer's input and output. This is the contract with Phabricator,
//! which stores the output per diff; keep it stable and versioned.

use serde::{Deserialize, Serialize};

#[derive(Deserialize)]
pub struct Request {
    pub files: Vec<FileRequest>,
}

#[derive(Deserialize)]
pub struct FileRequest {
    /// Opaque to the analyzer, e.g. "1234:new" for changeset 1234's new side.
    pub id: String,
    #[allow(dead_code)]
    pub path: String,
    /// "cpp", ... Phabricator decides; the analyzer never guesses.
    pub language: String,
    pub text: String,
    /// False when unknown lines were filled with blank lines.
    #[serde(default = "default_true")]
    pub complete: bool,
    /// Only read for what it tells about other files, e.g. the header of a
    /// .cpp file: its classes' fields, methods and bases. No output.
    #[serde(default)]
    pub context: bool,
}

fn default_true() -> bool {
    true
}

#[derive(Serialize)]
pub struct Response {
    pub version: String,
    pub files: Vec<FileResult>,
}

#[derive(Serialize, Default)]
pub struct FileResult {
    pub id: String,
    /// "ok", "partial" (incomplete input or syntax errors), "unsupported" or
    /// "error".
    pub status: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub error: Option<String>,
    pub definitions: Vec<Definition>,
    pub occurrences: Vec<Occurrence>,
    pub scopes: Vec<Scope>,
    /// Lines (1-based) where the parser found errors.
    #[serde(rename = "syntaxErrors")]
    pub syntax_errors: Vec<u32>,
}

/// Lines are 1-based. Columns are 0-based UTF-16 code units, like offsets in
/// a browser's text, so a click position matches an occurrence exactly.
#[derive(Serialize, Clone, Debug)]
pub struct Definition {
    /// "<language>:<qualified name>", e.g. "cpp:mozilla::dom::Foo::Init".
    pub key: String,
    pub name: String,
    /// "function", "method", "class", "struct", "union", "enum",
    /// "enumerator", "field", "typedef", "macro", "variable", "namespace".
    pub kind: String,
    pub line: u32,
    pub col: u32,
    #[serde(rename = "endLine")]
    pub end_line: u32,
    /// Only a declaration, e.g. a prototype or a method declared in a class.
    pub declaration: bool,
    /// Normalized parameter list, for functions.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub signature: Option<String>,
}

#[derive(Serialize, Clone, Debug)]
pub struct Occurrence {
    pub name: String,
    pub line: u32,
    pub col: u32,
    pub len: u32,
    /// "declaration", "local", "type", "member", "qualified", "namespace",
    /// "macro" or "other".
    pub role: String,
    /// The identifier is called, e.g. "Foo" in "Foo()" or "a->Foo()".
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    pub call: bool,
    /// The qualifier written before the name, e.g. "dom" for "dom::Element".
    #[serde(skip_serializing_if = "Option::is_none")]
    pub qualifier: Option<String>,
    /// The declared type of the object a member is accessed on, if known.
    #[serde(rename = "receiverType", skip_serializing_if = "Option::is_none")]
    pub receiver_type: Option<String>,
    /// For locals: the line declaring them.
    #[serde(rename = "declLine", skip_serializing_if = "Option::is_none")]
    pub decl_line: Option<u32>,
    /// For declarations: the key of what is declared.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub key: Option<String>,
    /// Key of the innermost function (or class) around the occurrence.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub enclosing: Option<String>,
    /// Keys the name may refer to, in the language's lookup order.
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub candidates: Vec<String>,
    /// The first candidate this file defines, if any.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub resolved: Option<String>,
}

#[derive(Serialize, Clone, Debug)]
pub struct Scope {
    /// "namespace", "class", "function" or "lambda".
    pub kind: String,
    /// Qualified key, e.g. "cpp:mozilla::dom::Foo::Bar". None for lambdas.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub key: Option<String>,
    pub line: u32,
    #[serde(rename = "endLine")]
    pub end_line: u32,
}
