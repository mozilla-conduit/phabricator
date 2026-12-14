# codenav-analyzer

Extracts definitions, scopes and identifier occurrences from source files for
Phabricator's code navigation (see `moz-extensions/src/codenav/`). It runs in
the daemon that analyzes a diff when it is uploaded, never in a web request.

Only C and C++ are supported so far, with Mozilla's tree-sitter grammar that
understands Gecko's macros (`tree-sitter-mozcpp` from
[rust-code-analysis](https://github.com/mozilla/rust-code-analysis)).

## Building

    ./fetch-grammars.sh    # once: fetches the grammar, pinned to a commit
    cargo build --release

The grammar's crates.io release is from 2023, and a Cargo git dependency
would also fetch rust-code-analysis's large submodules, so
`fetch-grammars.sh` fetches only the grammar's directory into `vendor/`. The
Dockerfile builds the analyzer the same way, in its own stage.

## Usage

    codenav-analyzer --version
    codenav-analyzer analyze < request.json > response.json

A request lists files. Files marked `"context": true`, such as the header of a
`.cpp` file, are only read for what they tell about classes (fields and their
types, methods and their return types, base classes):

    {"files": [
      {"id": "ctx", "path": "dom/base/Foo.h", "language": "cpp",
       "text": "...", "context": true},
      {"id": "1234:new", "path": "dom/base/Foo.cpp", "language": "cpp",
       "text": "...", "complete": true}
    ]}

The response's format is defined in `src/model.rs`. Lines are 1-based;
columns are 0-based UTF-16 code units, like offsets in a browser's text.

For debugging:

    codenav-analyzer analyze-file cpp PATH   # one file, pretty-printed
    codenav-analyzer prepare PATH            # the text as the parser sees it
    codenav-analyzer dump cpp PATH           # the syntax tree

## How it works

The parser doesn't run the preprocessor, so `src/cpp.rs` first rewrites a few
patterns that would otherwise make it lose whole functions or namespaces:
statement-like macros without a semicolon, `..._BEGIN`/`..._END` macro pairs,
`#if` branches that don't balance their braces, macros concatenated with
string literals, comments inside `#define`s and lambda captures like `[x(y)]`.
Every rewrite keeps the position of every remaining character.

One walk over the syntax tree then tracks scopes and records, for each
identifier, its role and the qualified names it may refer to in C++'s lookup
order. Which of those exists is decided later, against the stack's own
definitions and Searchfox.

## Accuracy

`eval/` measures the analyzer against Searchfox's compiler-derived data:

    # For each file: save its Searchfox page, then extract the ground truth.
    curl -o page.html https://searchfox.org/firefox-main/source/dom/base/Attr.cpp
    python3 -I eval/searchfox_truth.py page.html dom/base/Attr.cpp > truth/Attr.json

    cargo build --release
    python3 -I eval/evaluate.py target/release/codenav-analyzer truth/*.json \
        --context-root ~/gecko [--failures 20]

`--context-root` passes each `.cpp` file's header from a Gecko checkout as
context, as the upload worker does. On 45 recently changed Gecko files
(123k identifiers), with headers:

| Measure | Result |
| --- | --- |
| Enclosing function correct | 97.8% |
| Locals recognized | 95.8% |
| References whose first existing candidate is the right symbol | 81.9% |
| ... types / enumerators / fields / functions | 95.2% / 94.5% / 79.1% / 70.1% |
| Declarations named correctly | 97.9% |

Most remaining misses are member calls on objects whose type is declared in
another header. Run the evaluation before changing the lookup rules.

## Tests

    cargo test
