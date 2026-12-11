#!/usr/bin/env python3
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.

"""Measure the analyzer against Searchfox's compiler-derived data.

For each file (as produced by searchfox_truth.py), run the analyzer on the
exact text Searchfox indexed and compare, token by token:

- enclosing function: the analyzer's innermost function around a token vs.
  Searchfox's innermost function "nesting container";
- locals: tokens Searchfox resolves to a local ("V_...") vs. role "local";
- resolution: for tokens Searchfox resolves to a function, type, field or
  enumerator, whether the right qualified name is the analyzer's first
  candidate, among its candidates, or the first candidate that exists.
  "Exists" is approximated by every qualified name seen in the corpus, which
  is what checking candidates against Searchfox or the stack would do.

Usage: evaluate.py ANALYZER TRUTH.json... [--failures N]
"""

import collections
import json
import os
import re
import subprocess
import sys


def strip_templates(text):
    out, depth = [], 0
    for ch in text:
        if ch == "<":
            depth += 1
        elif ch == ">" and depth:
            depth -= 1
        elif depth == 0 and not ch.isspace():
            out.append(ch)
    return "".join(out)


def strip_params(demangled):
    """'a::B::C(int) const' -> 'a::B::C', minding templates and operators."""
    depth = 0
    for i, ch in enumerate(demangled):
        if ch == "<":
            depth += 1
        elif ch == ">" and depth:
            depth -= 1
        elif ch == "(" and depth == 0 and not demangled[:i].endswith("operator"):
            return demangled[:i]
    return demangled


def normalize(name):
    name = name.replace("(anonymous namespace)::", "")
    name = re.sub(r"\[abi:\w+\]", "", name)
    name = re.sub(r"^std::(__1|__ndk1|__cxx11)::", "std::", name)
    name = strip_templates(name)
    return name.lstrip(":")


def demangle_all(symbols):
    mangled = sorted({s for s in symbols if s.startswith("_Z")})
    if not mangled:
        return {}
    out = subprocess.run(["c++filt"], input="\n".join(mangled), capture_output=True,
                         text=True, check=True).stdout.splitlines()
    return dict(zip(mangled, out))


def truth_names(sym, demangled):
    """Qualified names a Searchfox symbol may correspond to, or None."""
    if sym.startswith("_Z"):
        d = demangled.get(sym, sym).replace("(anonymous namespace)::", "")
        if d == sym or "{lambda" in d or "::$_" in d or "'lambda" in d:
            return None
        return {normalize(strip_params(d))}
    if sym.startswith("T_"):
        return {normalize(sym[2:])}
    m = re.match(r"^F_<T_(.*)>_(\w+)$", sym)
    if m:
        return {normalize(m.group(1) + "::" + m.group(2))}
    m = re.match(r"^E_<T_(.*)>_(\w+)$", sym)
    if m:
        enum = normalize(m.group(1))
        if re.fullmatch(r"[0-9a-f]{16}", enum):
            return {"*::" + m.group(2)}
        names = {enum + "::" + m.group(2)}
        if "::" in enum:
            names.add(enum.rsplit("::", 1)[0] + "::" + m.group(2))
        else:
            names.add(m.group(2))
        return names
    return None


def kind_of(sym):
    if sym.startswith("V_"):
        return "local"
    if sym.startswith("_Z"):
        return "function"
    if sym.startswith("T_"):
        return "type"
    if sym.startswith("F_"):
        return "field"
    if sym.startswith("E_"):
        return "enumerator"
    if sym.startswith("M_"):
        return "macro"
    if sym.startswith("NS_"):
        return "namespace"
    return "other"


def matches(candidate, names):
    if candidate in names:
        return True
    for name in names:
        if name.startswith("*::") and (candidate == name[3:] or
                                       candidate.endswith("::" + name[3:])):
            return True
    return False


def unkey(key):
    return key.split(":", 1)[1] if key and ":" in key else key


def main():
    args = sys.argv[1:]
    show = 0
    context_root = None
    if "--context-root" in args:
        i = args.index("--context-root")
        context_root = args[i + 1]
        del args[i:i + 2]
    if "--failures" in args:
        i = args.index("--failures")
        show = int(args[i + 1])
        del args[i:i + 2]
    analyzer, paths = args[0], args[1:]

    truths = [json.load(open(p)) for p in paths]
    all_syms = set()
    for t in truths:
        for tok in t["tokens"]:
            all_syms.update(tok["syms"])
        for n in t["nesting"]:
            all_syms.add(n["sym"])
    demangled = demangle_all(all_syms)

    # One request per file, like one diff, with the file's header as context
    # when asked, which is what the upload worker can provide.
    results = []
    for i, t in enumerate(truths):
        files = []
        if context_root and t["path"].endswith((".cpp", ".cc", ".mm")):
            header = os.path.join(context_root, os.path.splitext(t["path"])[0] + ".h")
            if os.path.exists(header):
                with open(header, encoding="utf-8", errors="replace") as f:
                    files.append({"id": "ctx", "path": header, "language": "cpp",
                                  "text": f.read(), "context": True})
        files.append({"id": str(i), "path": t["path"], "language": "cpp", "text": t["text"]})
        proc = subprocess.run([analyzer, "analyze"], input=json.dumps({"files": files}),
                              capture_output=True, text=True)
        if proc.returncode:
            sys.exit(proc.stderr)
        results.extend(json.loads(proc.stdout)["files"])

    universe = set()
    for sym in all_syms:
        names = truth_names(sym, demangled)
        if names:
            universe |= names
    for r in results:
        universe |= {unkey(d["key"]) for d in r["definitions"]}

    stats = collections.Counter()
    by_kind = collections.defaultdict(collections.Counter)
    failures = collections.defaultdict(list)

    for t, r in zip(truths, results):
        occ = {(o["line"], o["col"]): o for o in r["occurrences"]}
        # Lines of #define bodies, which are raw text to the parser.
        macro_lines = set()
        in_macro = False
        for number, line in enumerate(t["text"].split("\n"), 1):
            if in_macro or re.match(r"\s*#\s*define\b", line):
                macro_lines.add(number)
                in_macro = line.rstrip().endswith("\\")
            else:
                in_macro = False

        # Innermost function container per line, skipping lambdas.
        functions = []
        for n in t["nesting"]:
            names = truth_names(n["sym"], demangled) if n["sym"].startswith("_Z") else None
            if names:
                functions.append((n["start"], n["end"], next(iter(names))))

        source_lines = t["text"].split("\n")

        def truth_enclosing(line):
            best = None
            for start, end, name in functions:
                if start <= line <= end and (best is None or start >= best[0]):
                    best = (start, end, name)
            if best is None:
                return None
            # Functions a macro generates, e.g. NS_IMPL_CYCLE_COLLECTION_...
            # A reader sees the macro, and so does the analyzer.
            if re.match(r"\s*[A-Z][A-Z0-9_]{3,}\s*(\(|$)", source_lines[best[0] - 1]):
                return "<macro>"
            return best[2]

        for tok in t["tokens"]:
            if not re.match(r"^[A-Za-z_]\w*$", tok["text"]):
                continue
            o = occ.get((tok["line"], tok["col"]))
            stats["tokens"] += 1
            if o is None:
                if tok["line"] in macro_lines:
                    stats["missing_in_macro"] += 1
                else:
                    stats["missing"] += 1
                    failures["missing"].append((t["path"], tok))
                continue

            enclosing = truth_enclosing(tok["line"])
            if enclosing == "<macro>":
                stats["enclosing_macro"] += 1
            elif enclosing is not None and o.get("role") != "declaration":
                stats["enclosing_total"] += 1
                ours = unkey(o.get("enclosing"))
                if ours is not None and normalize(ours) == enclosing:
                    stats["enclosing_ok"] += 1
                else:
                    failures["enclosing"].append((t["path"], tok, ours, enclosing))

            kinds = {kind_of(s) for s in tok["syms"]}
            # A local's declaration often also carries its constructor.
            if "local" in kinds:
                stats["local_total"] += 1
                if o["role"] == "local":
                    stats["local_ok"] += 1
                else:
                    failures["local_missed"].append((t["path"], tok, o["role"]))
                continue

            names = set()
            for s in tok["syms"]:
                names |= truth_names(s, demangled) or set()
            # Searchfox also attaches implicit calls (constructors,
            # conversions) to tokens; keep the names the token spells.
            names = {n for n in names if n.rsplit("::", 1)[-1] == tok["text"]}
            if not names:
                continue
            kind = next(iter(kinds - {"local"}), "other")
            counter = by_kind[kind]
            counter["total"] += 1
            if o["role"] == "local":
                counter["wrongly_local"] += 1
                failures["wrongly_local"].append((t["path"], tok))
                continue
            if o["role"] == "declaration":
                counter["declaration"] += 1
                if matches(normalize(unkey(o.get("key") or "")), names):
                    counter["declaration_ok"] += 1
                else:
                    failures["declaration"].append((t["path"], tok, o.get("key"), names))
                continue
            cands = [normalize(unkey(c)) for c in o.get("candidates", [])]
            if cands and matches(cands[0], names):
                counter["top1"] += 1
            if any(matches(c, names) for c in cands):
                counter["hit"] += 1
            existing = next((c for c in cands if c in universe or
                             any(n.startswith("*::") for n in names) and matches(c, names)), None)
            if existing is not None and matches(existing, names):
                counter["lookup"] += 1
            elif not cands:
                counter["no_candidates"] += 1
                failures["no_candidates_" + kind].append((t["path"], tok, o["role"], names))
            else:
                failures["lookup_" + kind].append((t["path"], tok, existing, names))

    def pct(a, b):
        return f"{100.0 * a / b:5.1f}% ({a}/{b})" if b else "   n/a"

    print(f"files: {len(truths)}, identifier tokens: {stats['tokens']}, "
          f"not found by analyzer: {stats['missing']} "
          f"(plus {stats['missing_in_macro']} inside #define bodies)")
    print(f"enclosing function correct: {pct(stats['enclosing_ok'], stats['enclosing_total'])}"
          f"  (plus {stats['enclosing_macro']} tokens in functions generated by macros)")
    print(f"locals recognized:          {pct(stats['local_ok'], stats['local_total'])}")
    total = collections.Counter()
    for c in by_kind.values():
        total.update(c)
    print("resolution of non-local references (excluding declarations):")
    print(f"  {'kind':<11} {'refs':>6}  {'lookup ok':>18}  {'in candidates':>18}  "
          f"{'first candidate':>18}  {'no candidates':>8}  {'taken as local':>8}")
    for kind, c in sorted(by_kind.items()) + [("ALL", total)]:
        refs = c["total"] - c["declaration"]
        print(f"  {kind:<11} {refs:>6}  {pct(c['lookup'], refs):>18}  "
              f"{pct(c['hit'], refs):>18}  {pct(c['top1'], refs):>18}  "
              f"{c['no_candidates']:>8}  {c['wrongly_local']:>8}")
    print(f"declarations named correctly: {pct(total['declaration_ok'], total['declaration'])}")

    if show:
        for category, items in sorted(failures.items()):
            print(f"\n== {category}: {len(items)}")
            for item in items[:show]:
                print("  ", item)


if __name__ == "__main__":
    main()
