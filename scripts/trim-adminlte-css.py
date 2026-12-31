#!/usr/bin/env python3
"""Trim AdminLTE CSS to the classes the admin UI can actually use.

Admin pages load dist/css/adminlte.min.css (1.4 MB, Bootstrap 4 +
AdminLTE components) but the admin layout is custom (ltd-* classes in
admin-theme.css); only Bootstrap components (buttons, cards, tables,
forms, modals, badges, grid, utilities) are used. This script writes
dist/css/adminlte.trim.min.css keeping:

- every rule with no class selector (elements, :root, universal),
- @media/@supports blocks, recursed into,
- @keyframes/@font-face verbatim,
- a rule when every class in a selector is either found in the admin
  Blade views / admin JS, or matches the dynamic safelist below
  (classes Bootstrap JS adds at runtime, Laravel pagination markup,
  and prefixes views build by concatenation, e.g. badge-{{ $status }}).

Re-run after adding admin markup that uses new Bootstrap/AdminLTE
classes:  python3 scripts/trim-adminlte-css.py
The full adminlte.min.css stays in the repo as the source of truth.
"""
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
SOURCE = ROOT / "backend/public/dist/css/adminlte.min.css"
OUTPUT = ROOT / "backend/public/dist/css/adminlte.trim.min.css"

# Classes added at runtime by Bootstrap JS / Laravel / validation,
# never present verbatim in a Blade class attribute.
DYNAMIC = {
    # Base component classes whose variants are used even when the
    # base itself only appears in the shared layouts/app views.
    "btn", "card", "col", "collapse", "container", "container-fluid",
    "dropdown", "form-control", "navbar", "row", "table",
    "active", "collapsed", "collapsing", "disabled", "fade", "invisible",
    "is-invalid", "is-valid", "modal-backdrop", "modal-open", "modal-static",
    "open", "page-item", "page-link", "pagination", "show", "sr-only-focusable",
    "stretched-link", "text-hide", "visible", "was-validated",
}
# Prefixes views concatenate (badge-{{...}}, p-{{...}}) or that form a
# component family whose variants are chosen in PHP.
PREFIXES = (
    "alert-", "align-", "badge-", "bg-", "border", "btn-", "card-",
    "col-", "custom-", "d-", "dropdown-", "flex-", "float-", "form-",
    "h-", "input-group-", "justify-content-", "list-group-", "modal-",
    "mw-", "mh-", "nav-", "navbar-", "offset-", "order-", "overflow-",
    "page-", "position-", "progress-", "rounded", "row-", "shadow",
    "table-", "text-", "w-",
)
SPACING = re.compile(r"^[mp][trblxy]?(-(sm|md|lg|xl))?-(0|1|2|3|4|5|auto|n[1-5])$")


def used_classes() -> set:
    used = set()
    sources = list((ROOT / "backend/resources/views/admin").rglob("*.blade.php"))
    # layouts/app (home, password reset) loads the same AdminLTE build.
    sources += [
        ROOT / "backend/resources/views/layouts/app.blade.php",
        ROOT / "backend/resources/views/home.blade.php",
        ROOT / "backend/resources/views/auth/passwords/reset.blade.php",
    ]
    sources += list((ROOT / "backend/public/js").glob("admin*.js"))
    for path in sources:
        text = path.read_text(errors="ignore")
        for attr in re.findall(r'class="([^"]*)"', text):
            attr = re.sub(r"\{\{.*?\}\}", " ", attr, flags=re.S)
            used.update(attr.split())
        for literal in re.findall(r"['\"]([a-z][a-z0-9\- ]{2,80})['\"]", text):
            used.update(
                w for w in literal.split() if re.fullmatch(r"[a-z][a-z0-9\-]+", w)
            )
    return used


def allowed(cls: str, used: set) -> bool:
    return (
        cls in used
        or cls in DYNAMIC
        or cls.startswith(PREFIXES)
        or bool(SPACING.match(cls))
    )


def selector_kept(selector: str, used: set) -> bool:
    # Classes inside :not(...) must not require the rule to be dropped.
    stripped = re.sub(r":not\([^)]*\)", "", selector)
    classes = re.findall(r"\.(-?[_a-zA-Z][_a-zA-Z0-9-]*)", stripped)
    return all(allowed(c, used) for c in classes)


def split_top(text: str, sep: str):
    parts, depth, start = [], 0, 0
    for i, ch in enumerate(text):
        if ch in "([":
            depth += 1
        elif ch in ")]":
            depth -= 1
        elif ch == sep and depth == 0:
            parts.append(text[start:i])
            start = i + 1
    parts.append(text[start:])
    return parts


def trim(css: str, used: set) -> str:
    out, i, n = [], 0, len(css)
    while i < n:
        brace = css.find("{", i)
        if brace == -1:
            out.append(css[i:])
            break
        prelude = css[i:brace]
        # Find matching close brace.
        depth, j = 1, brace + 1
        while j < n and depth:
            if css[j] == "{":
                depth += 1
            elif css[j] == "}":
                depth -= 1
            j += 1
        body = css[brace + 1 : j - 1]
        head = prelude.strip()
        if head.startswith(("@media", "@supports", "@layer")):
            inner = trim(body, used)
            if inner.strip():
                out.append(f"{prelude}{{{inner}}}")
        elif head.startswith("@"):
            out.append(css[i:j])  # keyframes, font-face, page, charset...
        else:
            kept = [s for s in split_top(prelude, ",") if selector_kept(s, used)]
            if kept:
                out.append(",".join(kept) + "{" + body + "}")
        i = j
    return "".join(out)


def main() -> int:
    css = SOURCE.read_text()
    header = ""
    match = re.match(r"(/\*!.*?\*/\s*)+", css, flags=re.S)
    if match:
        header, css = match.group(0), css[match.end():]
    css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
    result = header + trim(css, used_classes())
    OUTPUT.write_text(result)
    print(f"{SOURCE.name}: {SOURCE.stat().st_size} bytes")
    print(f"{OUTPUT.name}: {len(result.encode())} bytes")
    return 0


if __name__ == "__main__":
    sys.exit(main())
