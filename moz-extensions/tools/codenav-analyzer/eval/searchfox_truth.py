#!/usr/bin/env python3
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.

"""Extract ground truth from a Searchfox source page.

Searchfox's pages carry compiler-derived data: every function body is wrapped
in a "nesting container" naming its symbol, and identifier tokens name the
symbol they refer to. This turns a saved page into JSON:

    {"path": ..., "text": <the file as Searchfox indexed it>,
     "nesting": [{"sym": ..., "start": line, "end": line}, ...],
     "tokens": [{"line": n, "col": utf16 column, "text": ..., "syms": [...]}]}

Usage: searchfox_truth.py PAGE.html PATH > truth.json
"""

import html
import json
import sys
from html.parser import HTMLParser


def utf16_len(text):
    return len(text.encode("utf-16-le")) // 2


class Page(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        # Every open <div>, with the nesting symbol it opens, if any.
        self.div_stack = []
        self.open_nesting = []
        self.nesting = []
        self.lines = {}
        self.tokens = []
        self.line = None
        self.in_code = False
        self.code_text = []
        self.span_stack = []

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "div":
            sym = attrs.get("data-nesting-sym")
            classes = attrs.get("class") or ""
            if sym is not None and "nesting-container" in classes:
                entry = {"sym": sym, "start": None, "end": None}
                self.open_nesting.append(entry)
                self.div_stack.append(entry)
            else:
                self.div_stack.append(None)
            row_id = attrs.get("id") or ""
            if attrs.get("role") == "row" and row_id.startswith("line-"):
                self.line = int(row_id[len("line-"):])
                for entry in self.open_nesting:
                    if entry["start"] is None:
                        entry["start"] = self.line
                    entry["end"] = self.line
        elif tag == "code" and "source-line" in (attrs.get("class") or ""):
            self.in_code = True
            self.code_text = []
        elif tag == "span" and self.in_code:
            syms = attrs.get("data-symbols")
            if syms:
                col = utf16_len("".join(self.code_text))
                self.span_stack.append({"col": col, "syms": syms.split(","),
                                        "start": len(self.code_text)})
            else:
                self.span_stack.append(None)

    def handle_endtag(self, tag):
        if tag == "div":
            entry = self.div_stack.pop() if self.div_stack else None
            if entry is not None:
                self.open_nesting.remove(entry)
                if entry["start"] is not None:
                    self.nesting.append(entry)
        elif tag == "code" and self.in_code:
            self.in_code = False
            text = "".join(self.code_text)
            if text.endswith("\n"):
                text = text[:-1]
            self.lines[self.line] = text
        elif tag == "span" and self.in_code and self.span_stack:
            span = self.span_stack.pop()
            if span is not None:
                text = "".join(self.code_text[span["start"]:])
                self.tokens.append({"line": self.line, "col": span["col"],
                                    "text": text, "syms": span["syms"]})

    def handle_data(self, data):
        if self.in_code:
            self.code_text.append(data)


def main():
    page_path, source_path = sys.argv[1], sys.argv[2]
    with open(page_path, encoding="utf-8") as f:
        page = Page()
        page.feed(f.read())

    last = max(page.lines) if page.lines else 0
    text = "\n".join(page.lines.get(n, "") for n in range(1, last + 1)) + "\n"
    json.dump({
        "path": source_path,
        "text": text,
        "nesting": page.nesting,
        "tokens": page.tokens,
    }, sys.stdout)


if __name__ == "__main__":
    main()
