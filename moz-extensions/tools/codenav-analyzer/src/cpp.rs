// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

//! C and C++, with Mozilla's grammar that understands Gecko's macros.
//!
//! One walk over the syntax tree keeps a stack of scopes (namespaces,
//! classes, functions, lambdas and blocks) and records:
//!
//! - definitions, with their qualified names;
//! - every identifier, with its role (local, type, member, ...);
//! - for names that aren't locals, the qualified names they may refer to, in
//!   C++'s lookup order: the enclosing class, then the enclosing namespaces
//!   from inner to outer, then the global scope and `using` declarations.
//!
//! This is syntax, not semantics: there are no types across files, no
//! overload resolution and no macro expansion. Searchfox and the stack's own
//! definitions decide which candidate exists.

use std::collections::{HashMap, HashSet};
use std::time::{Duration, Instant};

use tree_sitter::{Node, Parser, Tree};

use crate::model::{Definition, FileResult, Occurrence, Scope};

const LANG: &str = "cpp";

// The walk and its helpers recurse along the syntax tree, and finding a
// node's parent takes time proportional to its depth, so a file nested
// deeper than real code is, e.g. a generated expression "a + a + ... + a",
// is rejected rather than walked. Real Gecko files stay well below 1000.
const MAX_TREE_DEPTH: usize = 2000;

// How long one file may take, so one pathological file can't use up the
// time of a whole diff's analysis.
const FILE_TIME_LIMIT: Duration = Duration::from_secs(10);

// How often the walk checks the time, in nodes.
const TIME_CHECK_INTERVAL: u32 = 4096;

// Smart pointers and wrappers whose "->" reaches their first template
// argument.
const POINTER_WRAPPERS: &[&str] = &[
    "RefPtr",
    "nsRefPtr",
    "nsCOMPtr",
    "UniquePtr",
    "already_AddRefed",
    "OwningNonNull",
    "NonNull",
    "NotNull",
    "WeakPtr",
    "Maybe",
    "StaticRefPtr",
    "StaticAutoPtr",
    "nsAutoPtr",
    "unique_ptr",
    "shared_ptr",
    "SafeRefPtr",
    "CheckedUnsafePtr",
    "MOZ_KnownLive",
];

const KEYWORDS: &[&str] = &[
    "void", "bool", "char", "short", "int", "long", "float", "double", "signed",
    "unsigned", "auto", "const", "static", "inline", "virtual", "override", "final",
    "explicit", "return", "if", "else", "for", "while", "do", "switch", "case",
    "default", "break", "continue", "goto", "new", "delete", "this", "nullptr",
    "true", "false", "class", "struct", "union", "enum", "namespace", "template",
    "typename", "public", "private", "protected", "friend", "operator", "sizeof",
    "typedef", "using", "constexpr", "noexcept", "decltype", "mutable", "volatile",
    "extern", "register", "thread_local", "static_cast", "dynamic_cast",
    "reinterpret_cast", "const_cast",
];

#[derive(Clone, Copy, PartialEq, Debug)]
enum FrameKind {
    Namespace,
    Class,
    Function,
    Lambda,
    Block,
}

struct Local {
    line: u32,
    ty: Option<String>,
}

/// What is known about a class: from the file itself, or from context files
/// such as its header.
#[derive(Clone, Default)]
pub struct ClassInfo {
    /// The namespace or class the class is declared in, for resolving the
    /// names of its bases.
    scope: Option<String>,
    /// Fields and their types.
    fields: HashMap<String, Option<String>>,
    /// Methods and their return types.
    methods: HashMap<String, Option<String>>,
    /// Base classes as written.
    bases: Vec<String>,
}

/// Knowledge carried from context files into the analysis of a file.
#[derive(Clone, Default)]
pub struct Context {
    classes: HashMap<String, ClassInfo>,
    /// Free functions and their return types.
    functions: HashMap<String, Option<String>>,
    /// Qualified names defined or declared.
    defined: HashSet<String>,
}

impl Context {
    pub fn merge(&mut self, other: Context) {
        for (name, info) in other.classes {
            let entry = self.classes.entry(name).or_default();
            if entry.scope.is_none() {
                entry.scope = info.scope;
            }
            entry.fields.extend(info.fields);
            entry.methods.extend(info.methods);
            for base in info.bases {
                if !entry.bases.contains(&base) {
                    entry.bases.push(base);
                }
            }
        }
        self.functions.extend(other.functions);
        self.defined.extend(other.defined);
    }
}

struct Frame {
    kind: FrameKind,
    /// Qualified name without the language prefix, for namespaces, classes
    /// and functions.
    qname: Option<String>,
    /// For functions: the class they are a member of.
    class_ctx: Option<String>,
    /// For enums: whether enumerators are scoped ("enum class").
    scoped_enum: bool,
    locals: HashMap<String, Local>,
}

impl Frame {
    fn new(kind: FrameKind) -> Frame {
        Frame {
            kind,
            qname: None,
            class_ctx: None,
            scoped_enum: false,
            locals: HashMap::new(),
        }
    }
}

struct Walker<'a> {
    src: &'a [u8],
    text: &'a str,
    line_starts: Vec<usize>,
    stack: Vec<Frame>,
    handled: HashSet<usize>,
    /// Occurrences in a function's own name, e.g. "Foo" in "void Foo::Bar()",
    /// which belong to the function once its scope is open.
    signature_occurrences: Vec<usize>,
    context: Context,
    usings: Vec<String>,
    using_namespaces: Vec<UsingDirective>,
    definitions: Vec<Definition>,
    occurrences: Vec<Occurrence>,
    scopes: Vec<Scope>,
    errors: Vec<u32>,
    deadline: Instant,
    nodes_since_check: u32,
    timed_out: bool,
}

pub fn analyze(text: &str, result: &mut FileResult, context: &Context) -> Result<(), String> {
    let prepared = prepare_source(text);
    let mut walker = run_walker(&prepared, context.clone())?;
    walker.resolve();

    walker.errors.sort();
    walker.errors.dedup();
    result.definitions = walker.definitions;
    // Nodes error recovery inserted, e.g. the missing type of the compound
    // literal "{}" in "Flags aFlags = {}", have no text to click.
    result.occurrences = walker
        .occurrences
        .into_iter()
        .filter(|o| o.len > 0 && !o.name.is_empty())
        .collect();
    result.scopes = walker.scopes;
    result.syntax_errors = walker.errors;
    Ok(())
}

/// The text as the parser sees it, for debugging.
pub fn prepare_for_debugging(text: &str) -> String {
    prepare_source(text)
}

/// Collect what a context file (e.g. the header of a .cpp file) tells about
/// classes and functions.
pub fn collect_context(text: &str) -> Result<Context, String> {
    let prepared = prepare_source(text);
    let walker = run_walker(&prepared, Context::default())?;
    let mut context = walker.context;
    context
        .defined
        .extend(walker.definitions.iter().map(|d| d.key[LANG.len() + 1..].to_string()));
    Ok(context)
}

fn run_walker(text: &str, context: Context) -> Result<Walker<'_>, String> {
    let mut parser = Parser::new();
    parser
        .set_language(&tree_sitter_mozcpp::LANGUAGE.into())
        .map_err(|e| e.to_string())?;
    let tree = parser
        .parse(text, None)
        .ok_or_else(|| "parse failed".to_string())?;
    if tree_depth(&tree) > MAX_TREE_DEPTH {
        return Err("too deeply nested".to_string());
    }

    let mut line_starts = vec![0];
    for (i, b) in text.bytes().enumerate() {
        if b == b'\n' {
            line_starts.push(i + 1);
        }
    }

    let mut walker = Walker {
        src: text.as_bytes(),
        text,
        line_starts,
        stack: vec![Frame::new(FrameKind::Namespace)],
        handled: HashSet::new(),
        signature_occurrences: Vec::new(),
        context,
        usings: Vec::new(),
        using_namespaces: Vec::new(),
        definitions: Vec::new(),
        occurrences: Vec::new(),
        scopes: Vec::new(),
        errors: Vec::new(),
        deadline: Instant::now() + FILE_TIME_LIMIT,
        nodes_since_check: 0,
        timed_out: false,
    };
    walker.walk(tree.root_node());
    if walker.timed_out {
        return Err("timed out".to_string());
    }
    Ok(walker)
}

/// The depth of the deepest node, found without recursion.
fn tree_depth(tree: &Tree) -> usize {
    let mut cursor = tree.walk();
    let mut depth = 0;
    let mut max = 0;
    loop {
        if depth > max {
            max = depth;
        }
        if cursor.goto_first_child() {
            depth += 1;
            continue;
        }
        loop {
            if cursor.goto_next_sibling() {
                break;
            }
            if !cursor.goto_parent() {
                return max;
            }
            depth -= 1;
        }
    }
}

// Annotation macros that stand alone on the line before a declaration, e.g.
// "NS_IMETHODIMP" before "Foo::Bar() {".
const PREFIX_MACROS: &[&str] = &[
    "NS_IMETHOD", "NS_EXPORT", "NS_HIDDEN", "NS_VISIBILITY", "MOZ_CAN_RUN_SCRIPT",
    "MOZ_ALWAYS_INLINE", "MOZ_NEVER_INLINE", "MOZ_MUST_USE", "MOZ_NODISCARD",
    "MOZ_IMPLICIT", "MOZ_NONNULL", "MOZ_EXPORT", "MOZ_STACK_CLASS", "MOZ_RAII",
    "MOZ_MUST_OVERRIDE", "MOZ_NON_TEMPORARY_CLASS", "MOZ_HEAP_CLASS", "JS_PUBLIC_API",
    "JS_PUBLIC_DATA", "JS_FRIEND_API", "JS_EXPORT", "MOZ_ASAN_IGNORE", "MOZ_NO_SANITIZE",
    "MOZ_COLD", "MOZ_NORETURN", "MOZ_FORMAT_PRINTF", "MOZ_ALLOCATOR", "MOZ_NEVER_INLINE_DEBUG",
    "MOZ_CONSTINIT", "MOZ_RUNINIT", "MOZ_GLOBINIT", "MOZ_EXPORT_DATA", "NS_IMPORT",
];

/// Make statement-like macro invocations parse.
///
/// Gecko code is full of macros that stand alone on a line without a
/// semicolon, e.g. "NS_DECL_ISUPPORTS" or "NS_IMPL_CYCLE_COLLECTION_..._END".
/// Without expanding them, the parser takes them as the start of the next
/// declaration and often loses the function after them. This appends ";" to
/// such lines, and "{" / "}" to "..._BEGIN(...)" / "..._END" pairs so their
/// bodies form a block. Characters are only ever appended at the end of a
/// line, so no line or column of the original text moves.
fn prepare_source(text: &str) -> String {
    let blanked = fix_lambda_init_captures(&quote_concatenated_macros(&blank_unbalanced_branches(
        &defuse_define_strings(text),
    )));
    let lines: Vec<&str> = blanked.split('\n').collect();
    let mut appended: Vec<Option<&str>> = vec![None; lines.len()];
    let mut open_blocks = 0usize;
    let mut i = 0;
    let mut in_define = false;
    while i < lines.len() {
        let line = lines[i];
        let trimmed = line.trim();
        let continues = line.trim_end().ends_with('\\');
        if in_define || trimmed.starts_with('#') {
            in_define = continues;
            i += 1;
            continue;
        }

        let Some((name, rest)) = split_macro_name(trimmed) else {
            i += 1;
            continue;
        };

        // Find where the invocation ends: the same line, or the line its
        // parentheses close on.
        let mut end = i;
        let mut ok = false;
        if rest.is_empty() {
            ok = true;
        } else if rest.starts_with('(') {
            let mut depth: i32 = 0;
            let mut j = i;
            let mut text_after_close = String::new();
            'outer: while j < lines.len() {
                let part = if j == i { rest } else { lines[j] };
                let mut closed_at = None;
                for (k, c) in part.char_indices() {
                    match c {
                        '(' => depth += 1,
                        ')' => {
                            depth -= 1;
                            if depth == 0 {
                                closed_at = Some(k);
                                break;
                            }
                        }
                        _ => {}
                    }
                }
                if let Some(k) = closed_at {
                    text_after_close = part[k + 1..].trim().to_string();
                    end = j;
                    break 'outer;
                }
                j += 1;
                if j - i > 40 {
                    break;
                }
            }
            ok = depth == 0 && text_after_close.is_empty();
        }
        if !ok {
            i += 1;
            continue;
        }

        let prev = lines[..i]
            .iter()
            .rev()
            .map(|l| l.trim())
            .find(|l| !l.is_empty() && !l.starts_with("//"))
            .unwrap_or("");
        let next = lines[end + 1..]
            .iter()
            .map(|l| l.trim())
            .find(|l| !l.is_empty() && !l.starts_with("//"))
            .unwrap_or("");
        let prev_ends_statement = prev.is_empty()
            || prev.ends_with(';')
            || prev.ends_with('{')
            || prev.ends_with('}')
            || prev.ends_with(':')
            || prev.ends_with("*/")
            || prev.ends_with(')') && split_macro_name(prev).is_some()
            || split_macro_name(prev).map(|(_, r)| r.is_empty()).unwrap_or(false)
            || prev.starts_with('#');
        let next_continues = next.starts_with('}') && !name.ends_with("_END")
            || next.starts_with(',')
            || next.starts_with(')')
            || next.starts_with('?')
            || next.starts_with("&&")
            || next.starts_with("||")
            || next.starts_with('{');

        let opens = (name.contains("_BEGIN") || name.ends_with("_HEAD")) && !rest.is_empty();
        let closes = name.contains("_END") || name.contains("_TAIL");
        if opens && prev_ends_statement {
            appended[end] = Some("{");
            open_blocks += 1;
        } else if closes && open_blocks > 0 {
            appended[end] = Some(";}");
            open_blocks -= 1;
        } else if PREFIX_MACROS.iter().any(|p| name.starts_with(p)) {
            // An annotation of the next declaration.
        } else if prev_ends_statement && !next_continues {
            appended[end] = Some(";");
        }
        i = end + 1;
    }

    let mut out = String::with_capacity(text.len() + 64);
    for (n, line) in lines.iter().enumerate() {
        if n > 0 {
            out.push('\n');
        }
        out.push_str(line);
        if let Some(extra) = appended[n] {
            out.push_str(extra);
        }
    }
    out
}

/// Keep only the first branch of `#if` groups whose branches don't balance
/// their braces or parentheses on their own, e.g.
///
///   #ifdef A
///     if (x) {
///   #else
///     if (y) {
///   #endif
///
/// A parser that doesn't run the preprocessor can't make sense of both
/// branches at once and loses the whole function. Other branches are emptied
/// line by line, so no line or column moves.
fn blank_unbalanced_branches(text: &str) -> String {
    let lines: Vec<&str> = text.split('\n').collect();
    let mut blank = vec![false; lines.len()];

    struct Group {
        // Line numbers of #if, each #elif/#else, and the balance of each
        // branch.
        starts: Vec<usize>,
        balances: Vec<i32>,
        // The group sits inside an expression, e.g. between "a +" and "b".
        in_expression: bool,
    }
    let mut stack: Vec<Group> = Vec::new();
    let mut in_comment = false;
    let mut last_code_char: Option<char> = None;

    for (n, line) in lines.iter().enumerate() {
        let trimmed = line.trim_start();
        if let Some(directive) = trimmed.strip_prefix('#') {
            let directive = directive.trim_start();
            if directive.starts_with("if") {
                let in_expression = !matches!(last_code_char, None | Some(';' | '{' | '}' | ':' | ')' | '/'));
                stack.push(Group { starts: vec![n], balances: vec![0], in_expression });
                continue;
            } else if directive.starts_with("elif") || directive.starts_with("else") {
                if let Some(group) = stack.last_mut() {
                    group.starts.push(n);
                    group.balances.push(0);
                }
                continue;
            } else if directive.starts_with("endif") {
                if let Some(group) = stack.pop() {
                    let unbalanced = group.balances.iter().any(|b| *b != 0);
                    if group.in_expression || unbalanced {
                        // Keep the first branch as plain code: the parser
                        // also expects balanced code between directives.
                        blank[group.starts[0]] = true;
                        blank[n] = true;
                        if group.starts.len() > 1 {
                            for line in blank.iter_mut().take(n).skip(group.starts[1]) {
                                *line = true;
                            }
                        }
                    }
                    // The group as a whole counts toward its parent branch.
                    if let (Some(parent), Some(first)) = (stack.last_mut(), group.balances.first()) {
                        if let Some(b) = parent.balances.last_mut() {
                            *b += first;
                        }
                    }
                }
                continue;
            }
        }
        let balance = brace_balance(line, &mut in_comment);
        let code = line.split("//").next().unwrap_or("").trim_end();
        if let Some(c) = code.chars().last() {
            last_code_char = Some(c);
        }
        if let Some(group) = stack.last_mut() {
            if let Some(b) = group.balances.last_mut() {
                *b += balance;
            }
        }
    }

    let mut out = String::with_capacity(text.len());
    for (n, line) in lines.iter().enumerate() {
        if n > 0 {
            out.push('\n');
        }
        if !blank[n] {
            out.push_str(line);
        }
    }
    out
}

/// Opened minus closed braces and parentheses on a line, outside strings and
/// comments.
fn brace_balance(line: &str, in_comment: &mut bool) -> i32 {
    let bytes = line.as_bytes();
    let mut balance = 0;
    let mut i = 0;
    let mut quote: Option<u8> = None;
    while i < bytes.len() {
        let c = bytes[i];
        if *in_comment {
            if c == b'*' && bytes.get(i + 1) == Some(&b'/') {
                *in_comment = false;
                i += 1;
            }
        } else if let Some(q) = quote {
            if c == b'\\' {
                i += 1;
            } else if c == q {
                quote = None;
            }
        } else {
            match c {
                b'/' if bytes.get(i + 1) == Some(&b'/') => break,
                b'/' if bytes.get(i + 1) == Some(&b'*') => {
                    *in_comment = true;
                    i += 1;
                }
                b'"' | b'\'' => quote = Some(c),
                b'{' | b'(' => balance += 1,
                b'}' | b')' => balance -= 1,
                _ => {}
            }
        }
        i += 1;
    }
    balance
}

/// In "#define X "*/*"", the parser sees "/*" as the start of a comment that
/// runs to some later "*/" and swallows the code in between. Replace comment
/// markers inside string literals on #define lines with "x".
fn defuse_define_strings(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    let mut in_define = false;
    for (n, line) in text.split('\n').enumerate() {
        if n > 0 {
            out.push('\n');
        }
        let is_define = in_define || line.trim_start().starts_with('#');
        in_define = is_define && line.trim_end().ends_with('\\');
        if !is_define || !(line.contains('"') || line.contains("/*")) {
            out.push_str(line);
            continue;
        }
        let chars: Vec<char> = line.chars().collect();
        let mut in_string = false;
        let mut i = 0;
        while i < chars.len() {
            let c = chars[i];
            if in_string {
                if c == '\\' && i + 1 < chars.len() {
                    out.push(c);
                    out.push(chars[i + 1]);
                    i += 2;
                    continue;
                }
                if c == '"' {
                    in_string = false;
                    out.push(c);
                } else if (c == '/' && chars.get(i + 1) == Some(&'*'))
                    || (c == '*' && chars.get(i + 1) == Some(&'/'))
                {
                    out.push('x');
                } else {
                    out.push(c);
                }
            } else if c == '/' && chars.get(i + 1) == Some(&'*') {
                // A comment inside a macro ends the macro for the parser.
                let mut j = i + 2;
                while j + 1 < chars.len() && !(chars[j] == '*' && chars[j + 1] == '/') {
                    j += 1;
                }
                let end = if j + 1 < chars.len() { j + 2 } else { chars.len() };
                for _ in i..end {
                    out.push(' ');
                }
                i = end;
                continue;
            } else {
                if c == '"' {
                    in_string = true;
                }
                out.push(c);
            }
            i += 1;
        }
    }
    out
}

/// The grammar only knows "[x = y]" init-captures in lambdas. Rewrite
/// "[x(y)]" and "[x{y}]" to "[x=y ]", which keeps every position.
fn fix_lambda_init_captures(text: &str) -> String {
    let mut out: Vec<u8> = text.as_bytes().to_vec();
    let bytes = text.as_bytes();
    let n = bytes.len();

    // The index of the bracket closing the one at `open`, if any.
    let matching = |open: usize| -> Option<usize> {
        let mut depth = 0i32;
        let mut quote: Option<u8> = None;
        let mut k = open;
        while k < n && k - open < 4000 {
            let c = bytes[k];
            if let Some(q) = quote {
                if c == b'\\' {
                    k += 2;
                    continue;
                }
                if c == q {
                    quote = None;
                }
            } else {
                match c {
                    b'"' | b'\'' => quote = Some(c),
                    b'[' | b'(' | b'{' => depth += 1,
                    b']' | b')' | b'}' => {
                        depth -= 1;
                        if depth == 0 {
                            return Some(k);
                        }
                    }
                    _ => {}
                }
            }
            k += 1;
        }
        None
    };

    let mut i = 0;
    while i < n {
        if bytes[i] != b'[' {
            i += 1;
            continue;
        }
        // A lambda introducer follows an operator or punctuation, not a name.
        let before = bytes[..i].iter().rev().find(|b| !b.is_ascii_whitespace()).copied();
        let introducer = matches!(before, Some(b'=' | b'(' | b',' | b'{' | b';' | b'?' | b':'))
            || text[..i].trim_end().ends_with("return");
        let Some(close) = (if introducer { matching(i) } else { None }) else {
            i += 1;
            continue;
        };
        let after = bytes[close + 1..].iter().find(|b| !b.is_ascii_whitespace()).copied();
        if !matches!(after, Some(b'(' | b'{' | b'm' | b'<')) {
            i += 1;
            continue;
        }
        // Each capture: optional '&', a name, then '(' or '{'.
        let mut k = i + 1;
        while k < close {
            while k < close && (bytes[k].is_ascii_whitespace() || bytes[k] == b'&') {
                k += 1;
            }
            let name_start = k;
            while k < close && (bytes[k].is_ascii_alphanumeric() || bytes[k] == b'_') {
                k += 1;
            }
            if k > name_start && k < close && (bytes[k] == b'(' || bytes[k] == b'{') {
                if let Some(end) = matching(k) {
                    if end < close {
                        out[k] = b'=';
                        out[end] = b' ';
                        k = end + 1;
                    }
                }
            }
            // Skip to the next capture.
            let mut depth = 0i32;
            while k < close {
                match bytes[k] {
                    b'(' | b'{' | b'[' => depth += 1,
                    b')' | b'}' | b']' => depth -= 1,
                    b',' if depth == 0 => break,
                    _ => {}
                }
                k += 1;
            }
            k += 1;
        }
        i = close + 1;
    }
    String::from_utf8(out).unwrap_or_else(|_| text.to_string())
}

/// Turn macros concatenated with string literals into string literals of the
/// same length: `"Firefox/" MOZILLA_UAVERSION` becomes
/// `"Firefox/" "MOZILLA_UAVERSIO"`. The parser can't know the macro is a
/// string and otherwise loses the code around it.
fn quote_concatenated_macros(text: &str) -> String {
    let mut out: Vec<u8> = text.as_bytes().to_vec();
    let bytes = text.as_bytes();
    let mut i = 0;
    let mut in_string = false;
    let mut last_string_end: Option<usize> = None;
    while i < bytes.len() {
        let c = bytes[i];
        if in_string {
            if c == b'\\' {
                i += 2;
                continue;
            }
            if c == b'"' {
                in_string = false;
                last_string_end = Some(i);
            } else if c == b'\n' {
                in_string = false;
            }
            i += 1;
            continue;
        }
        if c == b'"' {
            // A macro right before a string: `MACRO "text"`.
            in_string = true;
            i += 1;
            continue;
        }
        if c == b'/' && bytes.get(i + 1) == Some(&b'/') {
            while i < bytes.len() && bytes[i] != b'\n' {
                i += 1;
            }
            last_string_end = None;
            continue;
        }
        if c.is_ascii_uppercase() || c == b'_' {
            let start = i;
            let mut end = i;
            while end < bytes.len() && (bytes[end].is_ascii_uppercase() || bytes[end].is_ascii_digit() || bytes[end] == b'_') {
                end += 1;
            }
            let is_word_start = start == 0 || !(bytes[start - 1].is_ascii_alphanumeric() || bytes[start - 1] == b'_');
            let is_word_end = end >= bytes.len() || !(bytes[end].is_ascii_alphanumeric() || bytes[end] == b'_');
            let after_string = last_string_end
                .map(|e| bytes[e + 1..start].iter().all(|b| *b == b' ' || *b == b'\t'))
                .unwrap_or(false);
            let mut next = end;
            while next < bytes.len() && (bytes[next] == b' ' || bytes[next] == b'\t') {
                next += 1;
            }
            let before_string = next < bytes.len() && bytes[next] == b'"';
            if is_word_start && is_word_end && end - start >= 3 && (after_string || before_string)
                && bytes[start..end].contains(&b'_')
            {
                out[start] = b'"';
                out[end - 1] = b'"';
                for b in out.iter_mut().take(end - 1).skip(start + 1) {
                    *b = b'x';
                }
            }
            i = end;
            if !after_string {
                last_string_end = None;
            }
            continue;
        }
        if !(c == b' ' || c == b'\t') {
            last_string_end = None;
        }
        i += 1;
    }
    String::from_utf8(out).unwrap_or_else(|_| text.to_string())
}

/// "NS_FOO(a, b)" -> ("NS_FOO", "(a, b)") for all-caps macro names.
fn split_macro_name(trimmed: &str) -> Option<(&str, &str)> {
    let end = trimmed
        .find(|c: char| !(c.is_ascii_uppercase() || c.is_ascii_digit() || c == '_'))
        .unwrap_or(trimmed.len());
    let name = &trimmed[..end];
    if name.len() < 4
        || !name.contains('_')
        || !name.starts_with(|c: char| c.is_ascii_uppercase())
    {
        return None;
    }
    let rest = trimmed[end..].trim_end();
    let rest = rest.split("//").next().unwrap_or("").trim_end();
    if rest.is_empty() || rest.starts_with('(') {
        Some((name, rest))
    } else {
        None
    }
}

fn key(qname: &str) -> String {
    format!("{}:{}", LANG, qname)
}

fn join(prefix: Option<&str>, rest: &str) -> String {
    match prefix {
        Some(p) if !p.is_empty() && !rest.is_empty() => format!("{}::{}", p, rest),
        Some(p) if rest.is_empty() => p.to_string(),
        _ => rest.to_string(),
    }
}

/// A using-directive: the namespace it names, and the namespace whose level
/// its names are visible at.
#[derive(Clone, Debug)]
struct UsingDirective {
    namespace: String,
    level: String,
}

/// The innermost namespace enclosing both: "a::b::c", "a::d" -> "a".
fn common_namespace(a: &str, b: &str) -> String {
    let mut common: Vec<&str> = Vec::new();
    for (x, y) in a.split("::").zip(b.split("::")) {
        if x != y || x.is_empty() {
            break;
        }
        common.push(x);
    }
    common.join("::")
}

/// "A::B::C" -> ["A::B::C", "A::B", "A"].
fn prefixes(name: &str) -> Vec<String> {
    let mut out = Vec::new();
    let mut current = name.to_string();
    while !current.is_empty() {
        out.push(current.clone());
        match current.rfind("::") {
            Some(i) => current.truncate(i),
            None => break,
        }
    }
    out
}

/// Remove template arguments and whitespace: "Foo<int>::Bar" -> "Foo::Bar".
fn strip_templates(s: &str) -> String {
    let mut out = String::new();
    let mut depth = 0;
    for c in s.chars() {
        match c {
            '<' => depth += 1,
            '>' if depth > 0 => depth -= 1,
            c if depth == 0 && !c.is_whitespace() => out.push(c),
            _ => {}
        }
    }
    out
}

fn normalize_space(s: &str) -> String {
    s.split_whitespace().collect::<Vec<_>>().join(" ")
}

impl<'a> Walker<'a> {
    fn text_of(&self, node: Node) -> &'a str {
        node.utf8_text(self.src).unwrap_or("")
    }

    fn line(&self, node: Node) -> u32 {
        node.start_position().row as u32 + 1
    }

    fn end_line(&self, node: Node) -> u32 {
        node.end_position().row as u32 + 1
    }

    fn col(&self, node: Node) -> u32 {
        let row = node.start_position().row;
        let start = self.line_starts[row];
        let byte = node.start_byte();
        self.text
            .get(start..byte)
            .map(|s| s.encode_utf16().count() as u32)
            .unwrap_or(0)
    }

    fn utf16_len(&self, node: Node) -> u32 {
        self.text_of(node).encode_utf16().count() as u32
    }

    /// The innermost namespace or class.
    fn named_scope(&self) -> Option<String> {
        self.stack
            .iter()
            .rev()
            .find(|f| matches!(f.kind, FrameKind::Namespace | FrameKind::Class))
            .and_then(|f| f.qname.clone())
    }

    fn innermost_class(&self) -> Option<String> {
        for frame in self.stack.iter().rev() {
            match frame.kind {
                FrameKind::Class => return frame.qname.clone(),
                FrameKind::Function if frame.class_ctx.is_some() => {
                    return frame.class_ctx.clone()
                }
                FrameKind::Namespace => return None,
                _ => {}
            }
        }
        None
    }

    fn in_function(&self) -> bool {
        self.stack
            .iter()
            .any(|f| matches!(f.kind, FrameKind::Function | FrameKind::Lambda))
    }

    fn enclosing_key(&self) -> Option<String> {
        for frame in self.stack.iter().rev() {
            match frame.kind {
                FrameKind::Function | FrameKind::Class => {
                    return frame.qname.as_deref().map(key)
                }
                _ => {}
            }
        }
        None
    }

    /// Scopes a bare name is looked up in, innermost first, without the
    /// global scope.
    fn lookup_scopes(&self) -> Vec<String> {
        let (context, is_class) = self
            .stack
            .iter()
            .rev()
            .find_map(|f| match f.kind {
                FrameKind::Function => match &f.class_ctx {
                    Some(c) => Some((c.clone(), true)),
                    // A free function: its namespace.
                    None => f
                        .qname
                        .as_deref()
                        .and_then(|q| q.rfind("::").map(|i| (q[..i].to_string(), false))),
                },
                FrameKind::Class => f.qname.clone().map(|q| (q, true)),
                FrameKind::Namespace => f.qname.clone().map(|q| (q, false)),
                _ => None,
            })
            .unwrap_or_default();
        let mut scopes = prefixes(&context);
        if is_class && !scopes.is_empty() {
            // Members of base classes come right after the class's own.
            let hierarchy = self.class_hierarchy(&scopes[0]);
            scopes.splice(0..1, hierarchy);
        }
        scopes
    }

    /// A class followed by its known base classes, nearest first.
    fn class_hierarchy(&self, class: &str) -> Vec<String> {
        let mut out = vec![class.to_string()];
        let mut i = 0;
        while i < out.len() && out.len() < 16 {
            if let Some(info) = self.context.classes.get(&out[i]) {
                let scope = info.scope.clone().unwrap_or_default();
                for base in info.bases.clone() {
                    for resolved in self.resolve_class_name(&base, &scope) {
                        if !out.contains(&resolved) {
                            out.push(resolved);
                        }
                    }
                }
            }
            i += 1;
        }
        out
    }

    /// The classes a name written in `scope` may refer to: the known one if
    /// there is one, otherwise every guess in lookup order.
    fn resolve_class_name(&self, name: &str, scope: &str) -> Vec<String> {
        if let Some(stripped) = name.strip_prefix("::") {
            return vec![stripped.to_string()];
        }
        let mut guesses: Vec<String> = prefixes(scope)
            .iter()
            .map(|p| join(Some(p), name))
            .collect();
        guesses.push(name.to_string());
        match guesses.iter().find(|g| self.context.classes.contains_key(*g)) {
            Some(known) => vec![known.clone()],
            // Unknown: as written, which for Gecko's global nsFoo classes
            // and fully qualified bases is right.
            None => vec![name.to_string()],
        }
    }

    /// The scope an out-of-line definition's qualifier names, e.g.
    /// "js::jit::IonScript" for "IonScript::New" at file scope after
    /// "using namespace js::jit;", when the class is known.
    fn resolve_definition_scope(&self, qualifier: &str, outer: Option<&str>) -> String {
        let written = join(outer, qualifier);
        if self.context.classes.contains_key(&written) {
            return written;
        }
        let mut guesses: Vec<String> = Vec::new();
        if let Some(outer) = outer {
            guesses.extend(prefixes(outer).iter().map(|p| join(Some(p), qualifier)));
        }
        guesses.extend(
            self.using_namespaces
                .iter()
                .map(|u| join(Some(&u.namespace), qualifier)),
        );
        guesses.push(qualifier.to_string());
        guesses
            .into_iter()
            .find(|g| self.context.classes.contains_key(g))
            .unwrap_or(written)
    }

    /// The type of a field, looked up through the class hierarchy.
    fn field_type(&self, class: &str, field: &str) -> Option<String> {
        self.class_hierarchy(class).iter().find_map(|c| {
            self.context
                .classes
                .get(c)
                .and_then(|info| info.fields.get(field))
                .cloned()
                .flatten()
        })
    }

    /// The return type of a method, looked up through the class hierarchy.
    fn method_return_type(&self, class: &str, method: &str) -> Option<String> {
        self.class_hierarchy(class).iter().find_map(|c| {
            self.context
                .classes
                .get(c)
                .and_then(|info| info.methods.get(method))
                .cloned()
                .flatten()
        })
    }

    /// The class a written type refers to, if known.
    fn known_class(&self, ty: &str) -> Option<String> {
        self.type_candidates(ty)
            .into_iter()
            .find(|c| self.context.classes.contains_key(c))
    }

    fn find_local(&self, name: &str) -> Option<&Local> {
        for frame in self.stack.iter().rev() {
            if let Some(local) = frame.locals.get(name) {
                return Some(local);
            }
            if matches!(frame.kind, FrameKind::Function | FrameKind::Namespace | FrameKind::Class) {
                return None;
            }
        }
        None
    }

    fn add_local(&mut self, name: &str, line: u32, ty: Option<String>) {
        if let Some(frame) = self.stack.last_mut() {
            frame.locals.insert(name.to_string(), Local { line, ty });
        }
    }

    fn push(&mut self, frame: Frame) {
        self.stack.push(frame);
    }

    fn pop(&mut self) {
        self.stack.pop();
    }

    fn walk_children(&mut self, node: Node) {
        let mut cursor = node.walk();
        let children: Vec<Node> = node.children(&mut cursor).collect();
        for child in children {
            self.walk(child);
        }
    }

    fn walk(&mut self, node: Node) {
        if self.timed_out {
            return;
        }
        self.nodes_since_check += 1;
        if self.nodes_since_check >= TIME_CHECK_INTERVAL {
            self.nodes_since_check = 0;
            if Instant::now() > self.deadline {
                self.timed_out = true;
                return;
            }
        }
        if node.is_error() || node.is_missing() {
            self.errors.push(self.line(node));
        }
        if self.handled.contains(&node.id()) {
            return;
        }

        match node.kind() {
            "comment" | "string_literal" | "raw_string_literal" | "char_literal"
            | "system_lib_string" | "number_literal" => {}
            "namespace_definition" => self.walk_namespace(node),
            "class_specifier" | "struct_specifier" | "union_specifier" | "enum_specifier" => {
                self.walk_class(node)
            }
            "enumerator" => self.walk_enumerator(node),
            "function_definition" => self.walk_function(node),
            "declaration" | "field_declaration" => self.walk_declaration(node),
            "type_definition" => self.walk_typedef(node),
            "alias_declaration" => self.walk_alias(node),
            "using_declaration" => self.walk_using(node),
            "preproc_def" | "preproc_function_def" => self.walk_macro(node),
            "template_declaration" => {
                let mut frame = Frame::new(FrameKind::Block);
                frame.qname = None;
                self.push(frame);
                self.register_template_params(node);
                self.walk_children(node);
                self.pop();
            }
            "lambda_expression" => self.walk_lambda(node),
            "for_range_loop" => {
                self.walk_for_range(node);
                self.add_block_scope(node);
            }
            "compound_statement" | "for_statement" | "if_statement" | "while_statement"
            | "switch_statement" | "catch_clause" | "do_statement" => {
                self.push(Frame::new(FrameKind::Block));
                if node.kind() == "catch_clause" {
                    if let Some(params) = node.child_by_field_name("parameters") {
                        self.register_parameters(params);
                    }
                }
                self.walk_children(node);
                self.pop();
                if node.kind() != "compound_statement" {
                    self.add_block_scope(node);
                }
            }
            "else_clause" | "case_statement" | "try_statement" => {
                self.walk_children(node);
                self.add_block_scope(node);
            }
            "identifier" | "field_identifier" | "type_identifier" | "namespace_identifier" => {
                self.classify(node)
            }
            _ => self.walk_children(node),
        }
    }

    // -- Scopes -------------------------------------------------------------

    /// A statement that has a body, e.g. "if (a) {", as a scope of kind
    /// "block", so a viewer can show the start of each block around a line.
    /// An "if" ends with its own branch: an "else" is a block of its own,
    /// starting at the "else". Likewise a "try" ends with its body, before
    /// its "catch" blocks. In "else if", the "if" is the block: the
    /// "else" would contain the rest of the chain, so a line in its last
    /// branch would be in every branch before. Blocks on one line are left
    /// out.
    fn add_block_scope(&mut self, node: Node) {
        if node.kind() == "else_clause"
            && node.named_child(0).map(|c| c.kind()) == Some("if_statement")
        {
            return;
        }
        let end = match node.kind() {
            "if_statement" => node.child_by_field_name("consequence").unwrap_or(node),
            "try_statement" => node.child_by_field_name("body").unwrap_or(node),
            _ => node,
        };
        let line = self.line(node);
        let end_line = self.end_line(end);
        if end_line > line {
            self.scopes.push(Scope {
                kind: "block".into(),
                key: None,
                line,
                end_line,
            });
        }
    }

    fn walk_namespace(&mut self, node: Node) {
        let name = node
            .child_by_field_name("name")
            .map(|n| strip_templates(self.text_of(n)))
            .unwrap_or_default();
        if let Some(n) = node.child_by_field_name("name") {
            self.mark_handled_tree(n);
        }
        let outer = self.named_scope();
        // Anonymous namespaces don't change how names are looked up.
        let qname = join(outer.as_deref(), &name);
        let mut frame = Frame::new(FrameKind::Namespace);
        frame.qname = if qname.is_empty() { None } else { Some(qname.clone()) };
        self.push(frame);
        if let Some(body) = node.child_by_field_name("body") {
            self.walk_children(body);
        }
        self.pop();
        self.scopes.push(Scope {
            kind: "namespace".into(),
            key: if qname.is_empty() { None } else { Some(key(&qname)) },
            line: self.line(node),
            end_line: self.end_line(node),
        });
    }

    fn walk_class(&mut self, node: Node) {
        let body = node.child_by_field_name("body");
        let name_node = node.child_by_field_name("name");
        let Some(body) = body else {
            // "class Foo;" or "struct Foo* p": a reference to a type.
            self.walk_children(node);
            return;
        };

        let kind = match node.kind() {
            "class_specifier" => "class",
            "struct_specifier" => "struct",
            "union_specifier" => "union",
            _ => "enum",
        };
        let outer = self.named_scope();
        let name = name_node.map(|n| strip_templates(self.text_of(n)));
        let qname = name.as_deref().map(|n| join(outer.as_deref(), n));

        if let (Some(name_node), Some(qname)) = (name_node, qname.as_deref()) {
            let leaf = self.leaf_name(name_node);
            self.add_definition(qname, kind, leaf, node, false, None);
            self.add_declaration_occurrence(leaf, qname);
            self.mark_handled_tree(name_node);
        }

        // Base classes and the enum's underlying type are outside the body.
        let mut cursor = node.walk();
        let children: Vec<Node> = node.children(&mut cursor).collect();
        let mut bases = Vec::new();
        for child in &children {
            if child.kind() == "base_class_clause" {
                let mut c2 = child.walk();
                for base in child.named_children(&mut c2) {
                    if matches!(base.kind(), "type_identifier" | "qualified_identifier" | "template_type") {
                        bases.push(strip_templates(self.text_of(base)));
                    }
                }
            }
        }
        for child in children {
            if child.id() != body.id() && Some(child.id()) != name_node.map(|n| n.id()) {
                self.walk(child);
            }
        }
        if let Some(qname) = qname.as_deref() {
            if kind != "enum" {
                let info = self.context.classes.entry(qname.to_string()).or_default();
                info.scope = outer.clone();
                for base in bases {
                    if !info.bases.contains(&base) {
                        info.bases.push(base);
                    }
                }
            }
        }

        let mut frame = Frame::new(FrameKind::Class);
        frame.qname = qname.clone().or_else(|| outer.clone());
        if kind == "enum" {
            let text = self.text_of(node);
            frame.scoped_enum = text.starts_with("enum class") || text.starts_with("enum struct");
        }
        self.push(frame);
        self.walk_children(body);
        self.pop();

        if let Some(qname) = qname {
            self.scopes.push(Scope {
                kind: "class".into(),
                key: Some(key(&qname)),
                line: self.line(node),
                end_line: self.end_line(node),
            });
        }
    }

    fn walk_enumerator(&mut self, node: Node) {
        if let Some(name_node) = node.child_by_field_name("name") {
            let name = self.text_of(name_node);
            let frame = self.stack.last();
            let scope = match frame {
                Some(f) if f.scoped_enum => f.qname.clone(),
                // Unscoped enumerators belong to the enum's enclosing scope.
                Some(f) => f.qname.as_deref().and_then(|q| q.rfind("::").map(|i| q[..i].to_string())),
                None => None,
            };
            let qname = join(scope.as_deref(), name);
            self.add_definition(&qname, "enumerator", name_node, node, false, None);
            self.add_declaration_occurrence(name_node, &qname);
            self.handled.insert(name_node.id());
        }
        if let Some(value) = node.child_by_field_name("value") {
            self.walk(value);
        }
    }

    fn walk_lambda(&mut self, node: Node) {
        if let Some(captures) = node.child_by_field_name("captures") {
            self.walk(captures);
        }
        self.push(Frame::new(FrameKind::Lambda));
        if let Some(declarator) = node.child_by_field_name("declarator") {
            if let Some(params) = declarator.child_by_field_name("parameters") {
                self.register_parameters(params);
            }
        }
        if let Some(body) = node.child_by_field_name("body") {
            self.walk(body);
        }
        self.pop();
        self.scopes.push(Scope {
            kind: "lambda".into(),
            key: None,
            line: self.line(node),
            end_line: self.end_line(node),
        });
    }

    fn walk_for_range(&mut self, node: Node) {
        self.push(Frame::new(FrameKind::Block));
        let ty = node
            .child_by_field_name("type")
            .and_then(|t| self.type_name(t));
        if let Some(t) = node.child_by_field_name("type") {
            self.walk(t);
        }
        if let Some(declarator) = node.child_by_field_name("declarator") {
            self.register_declarator_as_local(declarator, ty);
        }
        if let Some(right) = node.child_by_field_name("right") {
            self.walk(right);
        }
        if let Some(body) = node.child_by_field_name("body") {
            self.walk(body);
        }
        self.pop();
    }

    // -- Functions ----------------------------------------------------------

    /// The function_declarator inside a declarator, if any, without looking
    /// into initializers.
    fn find_function_declarator<'t>(&self, node: Node<'t>) -> Option<Node<'t>> {
        match node.kind() {
            "function_declarator" => Some(node),
            "pointer_declarator" | "reference_declarator" | "attributed_declarator"
            | "parenthesized_declarator" | "init_declarator" => {
                let inner = node.child_by_field_name("declarator").or_else(|| {
                    let mut cursor = node.walk();
                    let found = node
                        .named_children(&mut cursor)
                        .find(|c| c.kind().ends_with("declarator") || c.kind() == "identifier");
                    found
                });
                inner.and_then(|n| self.find_function_declarator(n))
            }
            _ => None,
        }
    }

    /// Split a declarator name into (qualifier, base name, leaf node).
    fn split_name<'t>(&self, node: Node<'t>) -> (String, String, Node<'t>) {
        match node.kind() {
            "qualified_identifier" => {
                let scope = node
                    .child_by_field_name("scope")
                    .map(|s| strip_templates(self.text_of(s)))
                    .unwrap_or_default();
                match node.child_by_field_name("name") {
                    Some(name) => {
                        let (q, base, leaf) = self.split_name(name);
                        let qualifier = if scope.is_empty() {
                            q
                        } else {
                            join(Some(&scope), &q)
                        };
                        (qualifier, base, leaf)
                    }
                    None => (scope, String::new(), node),
                }
            }
            "template_function" | "template_type" | "template_method" => match node.child_by_field_name("name") {
                Some(name) => self.split_name(name),
                None => (String::new(), strip_templates(self.text_of(node)), node),
            },
            _ => (String::new(), normalize_space(self.text_of(node)).replace(' ', ""), node),
        }
    }

    fn walk_function(&mut self, node: Node) {
        let declarator = node.child_by_field_name("declarator");
        let fd = declarator.and_then(|d| self.find_function_declarator(d));
        let Some(fd) = fd else {
            // E.g. a macro the grammar doesn't know: walk it as code.
            self.push(Frame::new(FrameKind::Function));
            self.walk_children(node);
            self.pop();
            return;
        };

        self.signature_occurrences.clear();
        let (qname, class_ctx) = self.declare_function(fd, node, false);
        for index in std::mem::take(&mut self.signature_occurrences) {
            if let Some(occurrence) = self.occurrences.get_mut(index) {
                occurrence.enclosing = qname.as_deref().map(key);
            }
        }

        let mut frame = Frame::new(FrameKind::Function);
        frame.qname = qname.clone();
        frame.class_ctx = class_ctx;
        self.push(frame);

        // The return type is part of the function's signature, so names in
        // it count as inside the function.
        if let Some(ty) = node.child_by_field_name("type") {
            self.walk(ty);
        }

        if let Some(params) = fd.child_by_field_name("parameters") {
            self.register_parameters(params);
            self.mark_handled_tree(params);
        }
        // Trailing return types, qualifiers, etc.
        let mut cursor = fd.walk();
        let rest: Vec<Node> = fd.children(&mut cursor).collect();
        for child in rest {
            self.walk(child);
        }

        let mut cursor = node.walk();
        let children: Vec<Node> = node.children(&mut cursor).collect();
        for child in children {
            if Some(child.id()) == declarator.map(|d| d.id())
                || Some(child.id()) == node.child_by_field_name("type").map(|t| t.id())
            {
                continue;
            }
            self.walk(child);
        }
        self.pop();

        self.scopes.push(Scope {
            kind: "function".into(),
            key: qname.as_deref().map(key),
            line: self.line(node),
            end_line: self.end_line(node),
        });
    }

    /// Record a function or method definition or declaration. Returns its
    /// qualified name and the class it's a member of.
    fn declare_function(
        &mut self,
        fd: Node,
        whole: Node,
        is_declaration: bool,
    ) -> (Option<String>, Option<String>) {
        let Some(name_node) = fd.child_by_field_name("declarator") else {
            return (None, None);
        };
        let (qualifier, base, leaf) = self.split_name(name_node);
        if base.is_empty() {
            return (None, None);
        }
        // "NS_IMPL_..._BEGIN(Foo) {": a block opened by prepare_source, not a
        // function. Its arguments are still identifiers in the code.
        if qualifier.is_empty()
            && (base.contains("_BEGIN") || base.ends_with("_HEAD"))
            && split_macro_name(&base).is_some()
        {
            return (None, None);
        }
        self.classify_qualifier_parts(name_node);
        self.mark_handled_tree(name_node);

        let outer = self.named_scope();
        let in_class = matches!(self.stack.last().map(|f| f.kind), Some(FrameKind::Class));
        let return_type = whole
            .child_by_field_name("type")
            .and_then(|t| self.type_name(t));
        let scope = if qualifier.is_empty() {
            outer.clone()
        } else if let Some(stripped) = qualifier.strip_prefix("::") {
            Some(stripped.to_string())
        } else {
            Some(self.resolve_definition_scope(&qualifier, outer.as_deref()))
        };
        let qname = join(scope.as_deref(), &base);
        let class_ctx = if !qualifier.is_empty() || in_class {
            scope.clone()
        } else {
            None
        };
        let kind = if class_ctx.is_some() { "method" } else { "function" };

        let signature = fd
            .child_by_field_name("parameters")
            .map(|p| normalize_space(self.text_of(p)));

        self.add_definition(&qname, kind, leaf, whole, is_declaration, signature);
        self.add_declaration_occurrence(leaf, &qname);
        match &class_ctx {
            Some(class) => {
                let methods = &mut self.context.classes.entry(class.clone()).or_default().methods;
                if return_type.is_some() || !methods.contains_key(&base) {
                    methods.insert(base.clone(), return_type);
                }
            }
            None => {
                self.context.functions.insert(qname.clone(), return_type);
            }
        }
        (Some(qname), class_ctx)
    }

    fn register_parameters(&mut self, params: Node) {
        let mut cursor = params.walk();
        let children: Vec<Node> = params.named_children(&mut cursor).collect();
        for param in children {
            match param.kind() {
                "parameter_declaration" | "optional_parameter_declaration"
                | "variadic_parameter_declaration" => {
                    let ty = param.child_by_field_name("type").and_then(|t| self.type_name(t));
                    if let Some(t) = param.child_by_field_name("type") {
                        self.walk(t);
                    }
                    if let Some(d) = param.child_by_field_name("declarator") {
                        self.register_declarator_as_local(d, ty);
                    }
                    if let Some(v) = param.child_by_field_name("default_value") {
                        self.walk(v);
                    }
                }
                _ => self.walk(param),
            }
        }
    }

    fn register_template_params(&mut self, node: Node) {
        let Some(params) = node.child_by_field_name("parameters") else {
            return;
        };
        let mut cursor = params.walk();
        let children: Vec<Node> = params.named_children(&mut cursor).collect();
        for param in children {
            let mut c2 = param.walk();
            let names: Vec<Node> = param
                .named_children(&mut c2)
                .filter(|n| n.kind() == "type_identifier" || n.kind() == "identifier")
                .collect();
            if let Some(name) = names.last() {
                let text = self.text_of(*name).to_string();
                self.add_local(&text, self.line(*name), None);
                self.add_occurrence_local(*name, self.line(*name));
                self.handled.insert(name.id());
            }
            self.mark_handled_tree(param);
        }
        self.mark_handled_tree(params);
    }

    // -- Declarations -------------------------------------------------------

    fn walk_declaration(&mut self, node: Node) {
        let ty_node = node.child_by_field_name("type");
        let ty = ty_node.and_then(|t| self.type_name(t));
        if let Some(t) = ty_node {
            self.walk(t);
        }

        let mut cursor = node.walk();
        let declarators: Vec<Node> = node.children_by_field_name("declarator", &mut cursor).collect();
        for d in &declarators {
            if let Some(fd) = self.find_function_declarator(*d) {
                // A prototype: parameter names don't matter.
                self.declare_function(fd, node, true);
                if let Some(params) = fd.child_by_field_name("parameters") {
                    self.walk_prototype_params(params);
                }
                continue;
            }
            self.declare_variable(*d, node, ty.clone());
        }

        // Anything else: attributes, default member initializers, bitfields.
        let mut cursor = node.walk();
        let children: Vec<Node> = node.children(&mut cursor).collect();
        for child in children {
            if Some(child.id()) == ty_node.map(|t| t.id())
                || declarators.iter().any(|d| d.id() == child.id())
            {
                continue;
            }
            self.walk(child);
        }
    }

    fn walk_prototype_params(&mut self, params: Node) {
        let mut cursor = params.walk();
        let children: Vec<Node> = params.named_children(&mut cursor).collect();
        for param in children {
            if let Some(t) = param.child_by_field_name("type") {
                self.walk(t);
            }
            if let Some(d) = param.child_by_field_name("declarator") {
                self.mark_handled_tree(d);
            }
            if let Some(v) = param.child_by_field_name("default_value") {
                self.walk(v);
            }
        }
        self.mark_handled_tree(params);
    }

    fn declare_variable(&mut self, declarator: Node, whole: Node, ty: Option<String>) {
        let in_function = self.in_function();
        let in_class = matches!(self.stack.last().map(|f| f.kind), Some(FrameKind::Class));

        if in_function && !in_class {
            self.register_declarator_as_local(declarator, ty);
            return;
        }

        let (name_node, value) = self.declarator_name(declarator);
        if let Some(value) = value {
            self.walk(value);
            self.mark_handled_tree(value);
        }
        let Some(name_node) = name_node else {
            self.walk(declarator);
            return;
        };
        let (qualifier, base, leaf) = self.split_name(name_node);
        if base.is_empty() {
            return;
        }
        self.classify_qualifier_parts(name_node);
        self.mark_handled_tree(name_node);
        let outer = self.named_scope();
        let scope = if qualifier.is_empty() {
            outer
        } else {
            Some(join(outer.as_deref(), &qualifier))
        };
        let qname = join(scope.as_deref(), &base);
        let kind = if in_class { "field" } else { "variable" };
        if in_class {
            if let Some(class) = scope.clone() {
                self.context
                    .classes
                    .entry(class)
                    .or_default()
                    .fields
                    .insert(base.clone(), ty);
            }
        }
        self.add_definition(&qname, kind, leaf, whole, false, None);
        self.add_declaration_occurrence(leaf, &qname);
        // Array sizes and the like.
        self.walk(declarator);
    }

    /// The name inside a declarator and its initializer, if any.
    fn declarator_name<'t>(&self, node: Node<'t>) -> (Option<Node<'t>>, Option<Node<'t>>) {
        match node.kind() {
            "identifier" | "field_identifier" | "qualified_identifier" | "type_identifier" => {
                (Some(node), None)
            }
            "init_declarator" => {
                let (name, _) = node
                    .child_by_field_name("declarator")
                    .map(|d| self.declarator_name(d))
                    .unwrap_or((None, None));
                let value = node.child_by_field_name("value");
                (name, value)
            }
            "pointer_declarator" | "reference_declarator" | "array_declarator"
            | "attributed_declarator" | "parenthesized_declarator" | "bitfield_clause" => {
                let inner = node.child_by_field_name("declarator").or_else(|| {
                    let mut cursor = node.walk();
                    let found = node.named_children(&mut cursor).find(|c| {
                        c.kind().ends_with("declarator")
                            || matches!(c.kind(), "identifier" | "field_identifier" | "qualified_identifier")
                    });
                    found
                });
                inner.map(|n| self.declarator_name(n)).unwrap_or((None, None))
            }
            _ => (None, None),
        }
    }

    fn register_declarator_as_local(&mut self, declarator: Node, ty: Option<String>) {
        if declarator.kind() == "structured_binding_declarator" {
            let mut cursor = declarator.walk();
            let names: Vec<Node> = declarator
                .named_children(&mut cursor)
                .filter(|n| n.kind() == "identifier")
                .collect();
            for name in names {
                let text = self.text_of(name).to_string();
                self.add_local(&text, self.line(name), None);
                self.add_occurrence_local(name, self.line(name));
                self.handled.insert(name.id());
            }
            return;
        }

        let (name_node, value) = self.declarator_name(declarator);
        // The initializer is evaluated before the name is in scope, except
        // for the name itself, which C++ allows but code rarely relies on.
        if let Some(value) = value {
            self.walk(value);
            self.mark_handled_tree(value);
        }
        match name_node {
            Some(n) if n.kind() == "identifier" => {
                let text = self.text_of(n).to_string();
                self.add_local(&text, self.line(n), ty);
                self.add_occurrence_local(n, self.line(n));
                self.handled.insert(n.id());
                // Array sizes and the like.
                self.walk(declarator);
            }
            _ => self.walk(declarator),
        }
    }

    fn walk_typedef(&mut self, node: Node) {
        if let Some(t) = node.child_by_field_name("type") {
            self.walk(t);
        }
        let mut cursor = node.walk();
        let declarators: Vec<Node> = node.children_by_field_name("declarator", &mut cursor).collect();
        let outer = self.named_scope();
        for d in declarators {
            let (name, _) = self.declarator_name(d);
            if let Some(name) = name {
                let text = self.text_of(name).to_string();
                let qname = join(outer.as_deref(), &text);
                self.add_definition(&qname, "typedef", name, node, false, None);
                self.add_declaration_occurrence(name, &qname);
                self.handled.insert(name.id());
            }
            self.walk(d);
        }
    }

    fn walk_alias(&mut self, node: Node) {
        if let Some(name) = node.child_by_field_name("name") {
            let text = self.text_of(name).to_string();
            let outer = self.named_scope();
            let qname = join(outer.as_deref(), &text);
            self.add_definition(&qname, "typedef", name, node, false, None);
            self.add_declaration_occurrence(name, &qname);
            self.handled.insert(name.id());
        }
        if let Some(t) = node.child_by_field_name("type") {
            self.walk(t);
        }
    }

    fn walk_using(&mut self, node: Node) {
        let text = normalize_space(self.text_of(node));
        let is_namespace = text.starts_with("using namespace ");
        let mut cursor = node.walk();
        let name = node
            .named_children(&mut cursor)
            .find(|c| matches!(c.kind(), "qualified_identifier" | "identifier" | "namespace_identifier"));
        if let Some(name) = name {
            let full = strip_templates(self.text_of(name));
            let full = full.trim_start_matches("::").to_string();
            if is_namespace {
                // [namespace.udir]: the names become visible as if declared
                // in the nearest namespace enclosing both the directive and
                // the nominated namespace, the global one for file-scope
                // directives of other namespaces.
                let current = self
                    .stack
                    .iter()
                    .rev()
                    .find(|f| matches!(f.kind, FrameKind::Namespace))
                    .and_then(|f| f.qname.clone())
                    .unwrap_or_default();
                let level = common_namespace(&current, &full);
                self.using_namespaces.push(UsingDirective {
                    namespace: full,
                    level,
                });
            } else {
                self.usings.push(full);
            }
        }
        self.walk_children(node);
    }

    fn walk_macro(&mut self, node: Node) {
        if let Some(name) = node.child_by_field_name("name") {
            let text = self.text_of(name).to_string();
            self.add_definition(&text, "macro", name, node, false, None);
            self.add_declaration_occurrence(name, &text);
            self.handled.insert(name.id());
        }
        // Macro bodies are raw text.
        if let Some(params) = node.child_by_field_name("parameters") {
            self.mark_handled_tree(params);
        }
    }

    // -- Identifiers --------------------------------------------------------

    fn classify(&mut self, node: Node) {
        let name = self.text_of(node).to_string();
        // Error recovery can insert missing names, and turn keywords into
        // identifiers.
        if node.is_missing() || name.is_empty() || KEYWORDS.contains(&name.as_str()) {
            return;
        }
        let parent = node.parent();
        let parent_kind = parent.map(|p| p.kind()).unwrap_or("");

        // The scope part of a qualified name, e.g. "dom" in "dom::Element".
        if node.kind() == "namespace_identifier"
            || (parent_kind == "qualified_identifier"
                && parent.and_then(|p| p.child_by_field_name("scope")).map(|s| s.id()) == Some(node.id()))
        {
            let qualifier = parent
                .filter(|p| p.kind() == "qualified_identifier")
                .and_then(|p| self.qualifier_before(p, node));
            let candidates = self.candidates_for(&name, qualifier.as_deref());
            self.push_occurrence(node, "namespace", false, qualifier, None, None, candidates);
            return;
        }

        // Climb over the syntax that wraps the name: qualified names,
        // template arguments and member access.
        let mut expr = node;
        let mut qualifier: Option<String> = None;
        let mut receiver: Option<Node> = None;
        let mut member_of_this_class = false;
        while let Some(p) = expr.parent() {
            match p.kind() {
                "qualified_identifier" if p.child_by_field_name("name").map(|n| n.id()) == Some(expr.id()) => {
                    let scope = p
                        .child_by_field_name("scope")
                        .map(|s| strip_templates(self.text_of(s)))
                        .unwrap_or_default();
                    qualifier = Some(match qualifier {
                        Some(q) => join(Some(&scope), &q),
                        None => scope,
                    });
                    expr = p;
                }
                "template_function" | "template_type" | "template_method"
                    if p.child_by_field_name("name").map(|n| n.id()) == Some(expr.id()) =>
                {
                    expr = p;
                }
                "field_expression" if p.child_by_field_name("field").map(|n| n.id()) == Some(expr.id()) => {
                    receiver = p.child_by_field_name("argument");
                    expr = p;
                    break;
                }
                "field_initializer" => {
                    member_of_this_class = true;
                    break;
                }
                _ => break,
            }
        }
        let call = expr
            .parent()
            .filter(|p| p.kind() == "call_expression")
            .and_then(|p| p.child_by_field_name("function"))
            .map(|f| f.id())
            == Some(expr.id());

        if receiver.is_some() || member_of_this_class {
            let receiver_type = if member_of_this_class {
                self.innermost_class()
            } else {
                receiver.and_then(|r| self.receiver_type(r))
            };
            let candidates = match &receiver_type {
                Some(t) => {
                    let classes = match self.known_class(t) {
                        Some(class) => self.class_hierarchy(&class),
                        None => self.type_candidates(t),
                    };
                    classes
                        .into_iter()
                        .map(|c| key(&join(Some(&c), &name)))
                        .collect()
                }
                None => Vec::new(),
            };
            self.push_occurrence(node, "member", call, None, receiver_type, None, candidates);
            return;
        }

        if qualifier.is_none() && matches!(node.kind(), "identifier" | "type_identifier") {
            if let Some(local) = self.find_local(&name) {
                let line = local.line;
                self.push_occurrence(node, "local", call, None, None, Some(line), Vec::new());
                return;
            }
        }

        let role = if node.kind() == "type_identifier" {
            "type"
        } else if qualifier.is_some() {
            "qualified"
        } else {
            "other"
        };
        let candidates = self.candidates_for(&name, qualifier.as_deref());
        self.push_occurrence(node, role, call, qualifier, None, None, candidates);
    }

    /// The qualifier written before `node` inside a qualified name.
    fn qualifier_before(&self, qualified: Node, node: Node) -> Option<String> {
        let full = self.text_of(qualified);
        let offset = node.start_byte().checked_sub(qualified.start_byte())?;
        let before = strip_templates(&full[..offset]);
        let before = before.trim_end_matches("::");
        if before.is_empty() {
            None
        } else {
            Some(before.to_string())
        }
    }

    fn candidates_for(&self, name: &str, qualifier: Option<&str>) -> Vec<String> {
        let mut out: Vec<String> = Vec::new();
        let scopes = self.lookup_scopes();
        match qualifier {
            Some(q) if q.starts_with("::") => {
                out.push(join(Some(q.trim_start_matches("::")), name));
            }
            Some(q) if !q.is_empty() => {
                out = self.unqualified_lookup(&join(Some(q), name), &scopes, false);
            }
            _ => {
                out = self.unqualified_lookup(name, &scopes, true);
            }
        }
        let mut seen = HashSet::new();
        out.retain(|c| seen.insert(c.clone()));
        out.into_iter().map(|c| key(&c)).collect()
    }

    /// Qualified names a name written without a leading "::" may refer to,
    /// in lookup order: each scope from the innermost out, where names that
    /// using-directives make visible at a namespace's level come before the
    /// namespace's own, then the global namespace. `name` may itself be
    /// qualified, e.g. "dom::Helper::Run". With `self_names`, a scope named
    /// like `name` (a class's injected name) is a candidate too.
    fn unqualified_lookup(&self, name: &str, scopes: &[String], self_names: bool) -> Vec<String> {
        let last = name.rsplit("::").next().unwrap_or(name);
        let mut out: Vec<String> = Vec::new();
        let nominated = |out: &mut Vec<String>, level: &str| {
            for u in self.using_namespaces.iter().filter(|u| u.level == level) {
                out.push(join(Some(&u.namespace), name));
            }
        };
        for s in scopes {
            if self_names && (s == name || s.ends_with(&format!("::{}", name))) {
                out.push(s.clone());
            }
            nominated(&mut out, s);
            out.push(join(Some(s), name));
        }
        // The global namespace: using-declarations name the symbol itself.
        if self_names {
            for u in &self.usings {
                if u == last || u.ends_with(&format!("::{}", last)) {
                    out.push(u.clone());
                }
            }
        }
        nominated(&mut out, "");
        out.push(name.to_string());
        // Directives at levels outside the current scopes, e.g. in a
        // namespace that has been closed, as a last resort.
        for u in &self.using_namespaces {
            out.push(join(Some(&u.namespace), name));
        }
        out
    }

    /// Qualified names a written type name may refer to, in lookup order.
    fn type_candidates(&self, ty: &str) -> Vec<String> {
        if let Some(stripped) = ty.strip_prefix("::") {
            return vec![stripped.to_string()];
        }
        let mut out = self.unqualified_lookup(ty, &self.lookup_scopes(), true);
        let mut seen = HashSet::new();
        out.retain(|c| seen.insert(c.clone()));
        out
    }

    /// The declared type of the expression before "." or "->", if it is a
    /// name we know the type of.
    fn receiver_type(&self, receiver: Node) -> Option<String> {
        match receiver.kind() {
            "this" => self.innermost_class(),
            "identifier" => {
                let name = self.text_of(receiver);
                if let Some(local) = self.find_local(name) {
                    return local.ty.clone();
                }
                let class = self.innermost_class()?;
                self.field_type(&class, name)
            }
            "call_expression" => {
                let function = receiver.child_by_field_name("function")?;
                self.call_return_type(function)
            }
            "field_expression" => {
                let inner = receiver.child_by_field_name("argument")?;
                let field = receiver.child_by_field_name("field")?;
                let class = if inner.kind() == "this" {
                    self.innermost_class()?
                } else {
                    let ty = self.receiver_type(inner)?;
                    self.known_class(&ty)?
                };
                self.field_type(&class, self.text_of(field))
            }
            "parenthesized_expression" => {
                let mut cursor = receiver.walk();
                let inner = receiver.named_children(&mut cursor).next();
                inner.and_then(|i| self.receiver_type(i))
            }
            _ => None,
        }
    }

    /// The return type of the function a call expression calls, if known.
    fn call_return_type(&self, function: Node) -> Option<String> {
        match function.kind() {
            "identifier" => {
                let name = self.text_of(function);
                if let Some(class) = self.innermost_class() {
                    if let Some(ty) = self.method_return_type(&class, name) {
                        return Some(ty);
                    }
                }
                self.candidates_for(name, None).iter().find_map(|c| {
                    self.context.functions.get(&c[LANG.len() + 1..]).cloned().flatten()
                })
            }
            "field_expression" => {
                let inner = function.child_by_field_name("argument")?;
                let field = function.child_by_field_name("field")?;
                let ty = self.receiver_type(inner)?;
                let class = self.known_class(&ty)?;
                self.method_return_type(&class, self.text_of(field))
            }
            "qualified_identifier" => {
                let (qualifier, base, _) = self.split_name(function);
                if let Some(class) = self.known_class(&qualifier) {
                    if let Some(ty) = self.method_return_type(&class, &base) {
                        return Some(ty);
                    }
                }
                self.candidates_for(&base, Some(&qualifier)).iter().find_map(|c| {
                    self.context.functions.get(&c[LANG.len() + 1..]).cloned().flatten()
                })
            }
            "template_function" => {
                let name = function.child_by_field_name("name")?;
                self.call_return_type(name)
            }
            _ => None,
        }
    }

    /// The name of a written type, unwrapping smart pointers, e.g.
    /// "Element" for "const RefPtr<Element>&".
    fn type_name(&self, node: Node) -> Option<String> {
        match node.kind() {
            "type_identifier" => Some(self.text_of(node).to_string()),
            "qualified_identifier" => {
                let scope = node
                    .child_by_field_name("scope")
                    .map(|s| strip_templates(self.text_of(s)))
                    .unwrap_or_default();
                let name = node.child_by_field_name("name")?;
                let inner = self.type_name(name)?;
                // A wrapper's argument is already a full name.
                if name.kind() == "template_type" && inner != strip_templates(self.text_of(name)) {
                    return Some(inner);
                }
                Some(join(Some(&scope), &inner))
            }
            "template_type" => {
                let name = strip_templates(self.text_of(node.child_by_field_name("name")?));
                let base = name.rsplit("::").next().unwrap_or(&name);
                if POINTER_WRAPPERS.contains(&base) {
                    let args = node.child_by_field_name("arguments")?;
                    let mut cursor = args.walk();
                    let first = args.named_children(&mut cursor).next()?;
                    let ty = if first.kind() == "type_descriptor" {
                        first.child_by_field_name("type")?
                    } else {
                        first
                    };
                    return self.type_name(ty);
                }
                Some(name)
            }
            "type_descriptor" => self.type_name(node.child_by_field_name("type")?),
            "class_specifier" | "struct_specifier" | "union_specifier" | "enum_specifier" => {
                node.child_by_field_name("name").map(|n| strip_templates(self.text_of(n)))
            }
            _ => None,
        }
    }

    // -- Output -------------------------------------------------------------

    fn leaf_name<'t>(&self, node: Node<'t>) -> Node<'t> {
        let (_, _, leaf) = self.split_name(node);
        leaf
    }

    /// Record the scope parts of a declared name, e.g. "Foo" in
    /// "void Foo::Bar()", before the name is marked as handled.
    fn classify_qualifier_parts(&mut self, name_node: Node) {
        if name_node.kind() != "qualified_identifier" {
            return;
        }
        let mut parts = Vec::new();
        let mut stack = vec![name_node];
        while let Some(n) = stack.pop() {
            if let Some(scope) = n.child_by_field_name("scope") {
                let mut cursor = scope.walk();
                let mut found: Vec<Node> = Vec::new();
                let mut todo = vec![scope];
                while let Some(m) = todo.pop() {
                    if matches!(m.kind(), "namespace_identifier" | "type_identifier" | "identifier") {
                        found.push(m);
                    } else {
                        todo.extend(m.named_children(&mut cursor).collect::<Vec<_>>());
                    }
                }
                parts.extend(found);
            }
            if let Some(name) = n.child_by_field_name("name") {
                if name.kind() == "qualified_identifier" {
                    stack.push(name);
                }
            }
        }
        for part in parts {
            if !self.handled.contains(&part.id()) {
                self.classify(part);
                self.signature_occurrences.push(self.occurrences.len() - 1);
                self.handled.insert(part.id());
            }
        }
    }

    fn mark_handled_tree(&mut self, node: Node) {
        let mut todo = vec![node];
        while let Some(n) = todo.pop() {
            self.handled.insert(n.id());
            let mut cursor = n.walk();
            todo.extend(n.children(&mut cursor));
        }
    }

    fn add_definition(
        &mut self,
        qname: &str,
        kind: &str,
        name_node: Node,
        whole: Node,
        declaration: bool,
        signature: Option<String>,
    ) {
        let name = qname.rsplit("::").next().unwrap_or(qname).to_string();
        self.definitions.push(Definition {
            key: key(qname),
            name,
            kind: kind.to_string(),
            line: self.line(name_node),
            col: self.col(name_node),
            end_line: self.end_line(whole),
            declaration,
            signature,
        });
    }

    fn add_declaration_occurrence(&mut self, node: Node, qname: &str) {
        let mut occurrence = self.new_occurrence(node, "declaration");
        occurrence.key = Some(key(qname));
        self.occurrences.push(occurrence);
    }

    fn add_occurrence_local(&mut self, node: Node, line: u32) {
        let mut occurrence = self.new_occurrence(node, "local");
        occurrence.decl_line = Some(line);
        self.occurrences.push(occurrence);
    }

    #[allow(clippy::too_many_arguments)]
    fn push_occurrence(
        &mut self,
        node: Node,
        role: &str,
        call: bool,
        qualifier: Option<String>,
        receiver_type: Option<String>,
        decl_line: Option<u32>,
        candidates: Vec<String>,
    ) {
        let mut occurrence = self.new_occurrence(node, role);
        occurrence.call = call;
        occurrence.qualifier = qualifier;
        occurrence.receiver_type = receiver_type;
        occurrence.decl_line = decl_line;
        occurrence.candidates = candidates;
        self.occurrences.push(occurrence);
    }

    fn new_occurrence(&self, node: Node, role: &str) -> Occurrence {
        Occurrence {
            name: self.text_of(node).to_string(),
            line: self.line(node),
            col: self.col(node),
            len: self.utf16_len(node),
            role: role.to_string(),
            call: false,
            qualifier: None,
            receiver_type: None,
            decl_line: None,
            key: None,
            enclosing: self.enclosing_key(),
            candidates: Vec::new(),
            resolved: None,
        }
    }

    /// Resolve candidates against what this file defines.
    fn resolve(&mut self) {
        let mut defined: HashSet<String> = self.definitions.iter().map(|d| d.key.clone()).collect();
        defined.extend(self.context.defined.iter().map(|d| key(d)));
        for occurrence in &mut self.occurrences {
            occurrence.resolved = occurrence
                .candidates
                .iter()
                .find(|c| defined.contains(*c))
                .cloned();
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn run(text: &str, context: &Context) -> FileResult {
        let mut result = FileResult::default();
        analyze(text, &mut result, context).expect("analyze");
        result
    }

    fn occurrence<'r>(result: &'r FileResult, line: u32, name: &str) -> &'r Occurrence {
        result
            .occurrences
            .iter()
            .find(|o| o.line == line && o.name == name)
            .unwrap_or_else(|| panic!("no occurrence of {} on line {}", name, line))
    }

    const SAMPLE: &str = include_str!("../tests/fixtures/sample.cpp");

    #[test]
    fn blocks_are_scopes() {
        let text = "void f(int a) {\n\
                    \x20 if (a) {\n\
                    \x20   g();\n\
                    \x20 } else if (a > 1) {\n\
                    \x20   h();\n\
                    \x20 } else {\n\
                    \x20   for (int i = 0; i < a; i++) {\n\
                    \x20     switch (i) {\n\
                    \x20       case 1:\n\
                    \x20         g();\n\
                    \x20         break;\n\
                    \x20     }\n\
                    \x20   }\n\
                    \x20 }\n\
                    \x20 if (a) g();\n\
                    \x20 try {\n\
                    \x20   g();\n\
                    \x20 } catch (int e) {\n\
                    \x20   h();\n\
                    \x20 }\n\
                    }\n";
        let result = run(text, &Context::default());
        let mut blocks: Vec<(u32, u32)> = result
            .scopes
            .iter()
            .filter(|s| s.kind == "block")
            .map(|s| (s.line, s.end_line))
            .collect();
        blocks.sort();
        assert_eq!(
            blocks,
            vec![
                // "if (a) {" ends with its branch.
                (2, 4),
                // "} else if (a > 1) {": only its own branch.
                (4, 6),
                // "} else {"
                (6, 14),
                (7, 13),
                (8, 12),
                (9, 11),
                // "try {" ends with its body, before the "catch".
                (16, 18),
                (18, 20),
            ]
        );
    }

    #[test]
    fn out_of_line_methods_get_qualified_names() {
        let result = run(SAMPLE, &Context::default());
        let defs: Vec<&str> = result
            .definitions
            .iter()
            .filter(|d| !d.declaration && d.kind == "method")
            .map(|d| d.key.as_str())
            .collect();
        assert_eq!(defs, vec!["cpp:mozilla::dom::Foo::Bar", "cpp:mozilla::dom::Foo::Bar"]);
        // The class name in "void Foo::Bar(...)" is an occurrence too.
        assert_eq!(occurrence(&result, 18, "Foo").resolved.as_deref(), Some("cpp:mozilla::dom::Foo"));
    }

    #[test]
    fn locals_are_block_scoped_per_function() {
        let result = run(SAMPLE, &Context::default());
        assert_eq!(occurrence(&result, 19, "a").role, "local");
        assert_eq!(occurrence(&result, 26, "x").role, "local");
        // "a" in the other overload is not the first overload's local.
        assert_ne!(occurrence(&result, 32, "a").role, "local");
    }

    #[test]
    fn implicit_members_and_smart_pointer_receivers_resolve() {
        let result = run(SAMPLE, &Context::default());
        let count = occurrence(&result, 21, "mCount");
        assert_eq!(count.resolved.as_deref(), Some("cpp:mozilla::dom::Foo::mCount"));
        assert_eq!(count.enclosing.as_deref(), Some("cpp:mozilla::dom::Foo::Bar"));
        let set_attr = occurrence(&result, 23, "SetAttr");
        assert_eq!(set_attr.role, "member");
        assert_eq!(set_attr.receiver_type.as_deref(), Some("Element"));
        assert!(set_attr.candidates.contains(&"cpp:mozilla::dom::Element::SetAttr".to_string()));
    }

    #[test]
    fn qualified_names_follow_lookup_order() {
        let result = run(SAMPLE, &Context::default());
        let run_call = occurrence(&result, 27, "Run");
        assert!(run_call.call);
        // The class, its (unknown) base as written, then the namespaces
        // from inner to outer.
        assert_eq!(
            run_call.candidates[..5],
            [
                "cpp:mozilla::dom::Foo::dom::Helper::Run".to_string(),
                "cpp:nsISupports::dom::Helper::Run".to_string(),
                "cpp:mozilla::dom::dom::Helper::Run".to_string(),
                "cpp:mozilla::dom::Helper::Run".to_string(),
                "cpp:dom::Helper::Run".to_string(),
            ]
        );
    }

    #[test]
    fn inside_a_class_its_name_is_the_class() {
        let text = "namespace ns {\nclass Foo {\n  Foo();\n  static Foo* Make();\n};\n}\n";
        let result = run(text, &Context::default());
        assert_eq!(occurrence(&result, 4, "Foo").resolved.as_deref(), Some("cpp:ns::Foo"));
    }

    #[test]
    fn header_context_gives_field_types_and_bases() {
        let header = "namespace mozilla::dom {\nclass Base {\n public:\n  Document* GetDoc();\n};\n\
                      class Foo : public Base {\n  RefPtr<Element> mElement;\n};\n}\n";
        let source = "namespace mozilla::dom {\nvoid Foo::Run() {\n  mElement->Focus();\n  \
                      GetDoc()->Flush();\n}\n}\n";
        let mut context = Context::default();
        context.merge(collect_context(header).unwrap());
        let result = run(source, &context);
        let focus = occurrence(&result, 3, "Focus");
        assert_eq!(focus.receiver_type.as_deref(), Some("Element"));
        // GetDoc is inherited from Base, and its return type is known.
        let get_doc = occurrence(&result, 4, "GetDoc");
        assert!(get_doc.candidates.contains(&"cpp:mozilla::dom::Base::GetDoc".to_string()));
        assert_eq!(get_doc.resolved.as_deref(), Some("cpp:mozilla::dom::Base::GetDoc"));
        assert_eq!(occurrence(&result, 4, "Flush").receiver_type.as_deref(), Some("Document"));
    }

    #[test]
    fn using_namespace_places_out_of_line_definitions() {
        let header = "namespace js::jit {\nclass IonScript {\n  void Trace();\n};\n}\n";
        let source = "using namespace js;\nusing namespace js::jit;\nvoid IonScript::Trace() {}\n";
        let mut context = Context::default();
        context.merge(collect_context(header).unwrap());
        let result = run(source, &context);
        assert!(result.definitions.iter().any(|d| d.key == "cpp:js::jit::IonScript::Trace"));
    }

    #[test]
    fn file_scope_using_directives_come_before_global_names() {
        // dom/svg/SVGContentUtils.cpp: "Element" is mozilla::dom::Element,
        // not some global Element.
        let source = "using namespace mozilla;\n\
                      using namespace mozilla::dom;\n\
                      using namespace mozilla::gfx;\n\
                      namespace mozilla {\n\
                      using namespace detail;\n\
                      SVGSVGElement* SVGContentUtils::GetOuterSVGElement(SVGElement* aSVGElement) {\n\
                      \x20 Element* element = nullptr;\n\
                      \x20 return nullptr;\n\
                      }\n\
                      }\n";
        let result = run(source, &Context::default());
        let element = occurrence(&result, 7, "Element");
        assert_eq!(
            element.candidates,
            [
                "cpp:mozilla::SVGContentUtils::Element",
                // "detail" is nominated inside mozilla, but the written name
                // isn't resolved, so its level is the global namespace.
                "cpp:mozilla::Element",
                "cpp:mozilla::dom::Element",
                "cpp:mozilla::gfx::Element",
                "cpp:detail::Element",
                "cpp:Element",
            ]
        );
    }

    #[test]
    fn empty_default_arguments_have_no_occurrences() {
        // dom/svg/SVGContentUtils.h: "= {}" parses as a compound literal
        // whose type is missing.
        let source = "namespace mozilla {\n\
                      class SVGContentUtils {\n\
                      \x20 static void GetStrokeOptions(int aStrokeOptions,\n\
                      \x20                              StrokeOptionFlags aFlags = {});\n\
                      };\n\
                      }\n";
        let result = run(source, &Context::default());
        assert!(result.occurrences.iter().all(|o| o.len > 0 && !o.name.is_empty()));
        assert_eq!(occurrence(&result, 4, "StrokeOptionFlags").role, "type");
    }

    #[test]
    fn preparation_keeps_every_position() {
        let text = "#define A \"*/*\" /* c */\n\
                    NS_IMPL_CYCLE_COLLECTION_UNLINK_BEGIN(Foo)\n  NS_IMPL_CYCLE_COLLECTION_UNLINK(mBar)\n\
                    NS_IMPL_CYCLE_COLLECTION_UNLINK_END\n\
                    void f() {\n#ifdef X\n  if (a) {\n#else\n  if (b) {\n#endif\n    g(\"v\" MOZ_VERSION);\n  }\n  \
                    auto l = [x(y), z{w}]() {};\n}\n";
        let prepared = prepare_source(text);
        let before: Vec<&str> = text.split('\n').collect();
        let after: Vec<&str> = prepared.split('\n').collect();
        assert_eq!(before.len(), after.len());
        for (b, a) in before.iter().zip(after.iter()) {
            // Lines only lose content (blanked branches) or gain a suffix,
            // and identifiers keep their columns.
            assert!(a.is_empty() || a.len() >= b.len(), "{:?} -> {:?}", b, a);
        }
        let result = run(text, &Context::default());
        assert!(result.syntax_errors.is_empty(), "errors: {:?}", result.syntax_errors);
        let g = occurrence(&result, 11, "g");
        assert_eq!(g.enclosing.as_deref(), Some("cpp:f"));
    }

    #[test]
    fn deeply_nested_files_are_rejected() {
        let terms = vec!["a"; MAX_TREE_DEPTH + 10].join(" + ");
        let text = format!("int f() {{ return {}; }}\n", terms);
        let mut result = FileResult::default();
        let outcome = analyze(&text, &mut result, &Context::default());
        assert_eq!(outcome, Err("too deeply nested".to_string()));

        // Nesting real code has is fine.
        let terms = vec!["a"; 200].join(" + ");
        let text = format!("int f(int a) {{ return {}; }}\n", terms);
        let result = run(&text, &Context::default());
        assert_eq!(result.occurrences.iter().filter(|o| o.name == "a").count(), 201);
    }

    #[test]
    fn columns_are_utf16() {
        let text = "void f() {\n  auto s = \"\u{00e9}\u{1F600}\"; int x = 1; x++;\n}\n";
        let result = run(text, &Context::default());
        let x = result.occurrences.iter().rfind(|o| o.name == "x").unwrap();
        // "  auto s = \"<e-acute><emoji>\"; int x = 1; " is 30 UTF-16 code
        // units long.
        let line = "  auto s = \"\u{00e9}\u{1F600}\"; int x = 1; ";
        assert_eq!(x.col as usize, line.encode_utf16().count());
    }
}
