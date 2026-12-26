#!/usr/bin/env python3
"""Rough complexity report for backend/app (no new dependencies).

    python scripts/complexity-report.py            # top 15 files
    python scripts/complexity-report.py --check    # fail over thresholds

Per file: lines, methods, and a branch-keyword count (if/elseif/for/
foreach/while/case/catch/&&/||/?:) as a cyclomatic-complexity proxy.
It is a triage signal for "where would a refactor pay off", not a
quality gate by itself -- a long file of simple methods scores low,
and a short file of nested branches scores high. Thresholds in
--check mode are set above today's worst file so CI only fails on a
new outlier, not on the existing shape.
"""

from __future__ import annotations

import argparse
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
APP = ROOT / "backend" / "app"
BRANCH = re.compile(r"\b(?:if|elseif|for|foreach|while|case|catch)\s*\(|&&|\|\||\?\s*[^:]+:")
METHOD = re.compile(r"\bfunction\s+\w+\s*\(")
MAX_LINES = 1400  # above today's largest file (SchoolMapController, ~1,290)
MAX_BRANCHES = 120


def measure(path: Path) -> dict:
    raw = path.read_text(encoding="utf-8", errors="ignore")
    # Strip strings/comments roughly so keywords inside them don't count.
    text = re.sub(r"'(?:\\.|[^'\\])*'|\"(?:\\.|[^\"\\])*\"", "''", raw)
    text = re.sub(r"//[^\n]*|/\*.*?\*/", "", text, flags=re.S)
    return {
        "file": path.relative_to(ROOT).as_posix(),
        "lines": raw.count("\n") + 1,
        "methods": len(METHOD.findall(text)),
        "branches": len(BRANCH.findall(text)),
    }


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--top", type=int, default=15)
    parser.add_argument("--check", action="store_true",
                        help=f"exit 1 if a file exceeds {MAX_LINES} lines or {MAX_BRANCHES} branches")
    args = parser.parse_args(argv)
    rows = sorted((measure(p) for p in APP.rglob("*.php")),
                  key=lambda r: r["branches"], reverse=True)
    print(f"{'branches':>8} {'lines':>6} {'methods':>7}  file")
    for row in rows[: args.top]:
        print(f"{row['branches']:>8} {row['lines']:>6} {row['methods']:>7}  {row['file']}")
    print(f"({len(rows)} PHP files under backend/app; branch count is a "
          "cyclomatic-complexity proxy, see script header)")
    if args.check:
        over = [r for r in rows if r["lines"] > MAX_LINES or r["branches"] > MAX_BRANCHES]
        for row in over:
            print(f"OVER THRESHOLD: {row['file']} ({row['lines']} lines, "
                  f"{row['branches']} branches)", file=sys.stderr)
        return 1 if over else 0
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
