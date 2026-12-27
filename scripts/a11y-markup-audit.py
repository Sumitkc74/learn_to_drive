#!/usr/bin/env python3
"""Screen-reader markup audit over Blade views (substitute, not AT).

No screen reader is run. This checks what a screen reader would be
given: image alt, accessible names for links/buttons, labels for
form controls, positive tabindex, and in-file heading-level skips.
Blade echoes count as text when they contain a quoted string
(e.g. {{ __('Save') }}); a bare {{ $variable }} also counts, since
its rendered value is the name. Exit 1 when findings remain.

Usage: python3 scripts/a11y-markup-audit.py [--json]
"""
import collections
import json
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
VIEWS = ROOT / "backend" / "resources" / "views"


def tag_end(text, start):
    """Index just past the '>' closing the tag at start, skipping
    Blade echoes {{ ... }} / {!! ... !!} whose '->' contains '>'."""
    i = start
    while i < len(text):
        if text.startswith("{{", i) or text.startswith("{!!", i):
            close = "}}" if text.startswith("{{", i) else "!!}"
            j = text.find(close, i)
            i = len(text) if j < 0 else j + len(close)
        elif text[i] == ">":
            return i + 1
        else:
            i += 1
    return len(text)


def tags(text, name):
    for m in re.finditer(r"<%s\b" % name, text, re.I):
        end = tag_end(text, m.start())
        yield m.start(), text[m.start():end]


def inner_text(text, start, name):
    m = re.search(r"</%s\s*>" % name, text[start:], re.I)
    if not m:
        return ""
    raw = text[start:start + m.start()]
    raw = re.sub(r"<[^>]*>", " ", raw)
    # Blade echo with a quoted string or a variable renders text.
    raw = re.sub(r"\{\{.*?\}\}|\{!!.*?!!\}", " text ", raw, flags=re.S)
    raw = re.sub(r"@\w+(\([^)]*\))?", " ", raw)
    return raw.strip()


def audit():
    findings = collections.defaultdict(list)
    files = sorted(VIEWS.rglob("*.blade.php"))
    for f in files:
        rel = str(f.relative_to(ROOT))
        t = f.read_text(errors="ignore")
        for _, tag in tags(t, "img"):
            if "alt=" not in tag:
                findings["img_no_alt"].append([rel, tag[:120]])
        for _, tag in tags(t, "video"):
            if "aria-label" not in tag and "aria-labelledby" not in tag:
                findings["video_no_label"].append([rel, tag[:120]])
        for name in ("button", "a"):
            for pos, tag in tags(t, name):
                if "aria-label" in tag or "aria-labelledby" in tag or "title=" in tag:
                    continue
                if inner_text(t, pos + len(tag), name):
                    continue
                if name == "a" and "<img" in t[pos:pos + 400].split("</a>")[0]:
                    continue  # img alt is the link name (checked above)
                findings[f"{name}_no_name"].append([rel, tag[:120]])
        fors = set(re.findall(r'<label[^>]+for=["\']([^"\']+)', t))
        for name in ("input", "select", "textarea"):
            for pos, tag in tags(t, name):
                if re.search(r'type=["\'](hidden|submit|button|checkbox|radio)', tag):
                    continue
                if "aria-label" in tag or "aria-labelledby" in tag:
                    continue
                idm = re.search(r'id=["\']([^"\']+)', tag)
                if idm and idm.group(1) in fors:
                    continue
                pre = t[max(0, pos - 400):pos]
                if "<label" in pre and "</label>" not in pre.split("<label")[-1]:
                    continue
                findings[f"{name}_no_label"].append([rel, tag[:120]])
        for m in re.finditer(r'tabindex=["\']([1-9]\d*)', t):
            findings["positive_tabindex"].append([rel, m.group(0)])
        headings = [int(x) for x in re.findall(r"<h([1-6])\b", t)]
        for a, b in zip(headings, headings[1:]):
            if b > a + 1:
                findings["heading_skip_in_file"].append([rel, f"h{a}->h{b}"])
    return len(files), findings


def main():
    count, findings = audit()
    total = sum(len(v) for v in findings.values())
    if "--json" in sys.argv:
        print(json.dumps({"files": count, "total": total,
                          "findings": dict(findings)}, indent=2))
    else:
        print(f"a11y-markup-audit: {count} blade files, {total} findings")
        for kind, items in sorted(findings.items()):
            print(f"  {kind}: {len(items)}")
            for rel, snippet in items[:10]:
                print(f"    {rel}: {snippet}")
    return 1 if total else 0


if __name__ == "__main__":
    sys.exit(main())
