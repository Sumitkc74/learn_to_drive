#!/usr/bin/env python3
"""Extract the PDF page of every official DoTM 2082-83 question.

Downloads (or reads local copies of) the two official English PDFs
published on giwmscdnone.gov.np and writes
backend/database/seeders/data/official-source-pages.json, which
RealContentSeeder uses to fill questions.source_page.

Page basis: PHYSICAL PDF page (1-indexed, what a PDF viewer shows),
matching how PDF-imported questions record source_page. The printed
footer number is physical - 3 in both documents (physical 4 is
printed page 1, physical 58 is printed page 55); the offset is
recorded in the output metadata, not applied.

Method / no guessing: `pdftotext -layout` (poppler) per page; a
question number is a line-start token (<= 6 spaces indent, the Q.No.
column) on physical pages 4-58. Cover/statement/contents (1-3) and
the instructions page (59) are excluded, as are the numbered
section-heading lines ("2. Knowledge of ..."). The run FAILS unless
every number 1-500 occurs exactly once per document, pages are
non-decreasing with question number, Q1 is on physical page 4, Q500
on physical page 58, and the section-start questions
(131/221/301/331/391) start on the physical pages the contents page
implies (printed section page + 3). Nothing is interpolated: a
number that cannot be located exactly once aborts the extraction.

Usage:
  python3 scripts/extract-official-source-pages.py            # download + write
  python3 scripts/extract-official-source-pages.py --check    # verify committed data
  python3 scripts/extract-official-source-pages.py --ak AK.pdf --b B.pdf
"""

import argparse
import hashlib
import json
import re
import subprocess
import sys
import tempfile
import urllib.request
from pathlib import Path

SOURCES = {
    "A/K": "https://giwmscdnone.gov.np/media/files/"
           "Category%20AK%202082-83%20English%20(1)_jfsw4vq.pdf",
    "B": "https://giwmscdnone.gov.np/media/files/"
         "Category%20B%202082-83%20English%20(1)_4bgzjog.pdf",
}
# Printed contents-page start page of sections 2-6 in each PDF;
# section-start questions are 131, 221, 301, 331, 391 (pool sizes
# 130/90/80/30/60/110). Physical page = printed + 3.
SECTION_PRINTED_STARTS = {
    "A/K": [17, 27, 35, 38, 44],
    "B": [15, 24, 32, 35, 42],
}
SECTION_START_QUESTIONS = [131, 221, 301, 331, 391]
PRINTED_OFFSET = 3
EXPECTED_PDF_PAGES = 59
FIRST_QUESTION_PAGE = 4   # physical; printed page 1
LAST_QUESTION_PAGE = 58   # physical; printed page 55

# Numbered section headings ("1. Knowledge regarding vehicle
# operation", "3. Technical and mechanical knowledge of vehicles",
# "4. Conceptual knowledge regarding environmental pollution", ...).
HEADING = re.compile(
    r"^\s*[1-7]\.\s+(Knowledge|Technical|Conceptual|Instructions)")
NUMBER_LINE = re.compile(r"^ {0,6}(\d{1,3})\.?(?:\s+.*)?$")


def pdf_pages_text(pdf_path: Path) -> list[str]:
    out = subprocess.run(
        ["pdftotext", "-layout", str(pdf_path), "-"],
        capture_output=True, text=True, check=True,
    ).stdout
    pages = out.split("\f")
    if pages and pages[-1].strip() == "":
        pages.pop()
    return pages


def extract(category: str, pdf_path: Path) -> list[int]:
    pages = pdf_pages_text(pdf_path)
    if len(pages) != EXPECTED_PDF_PAGES:
        raise SystemExit(
            f"{category}: expected {EXPECTED_PDF_PAGES} PDF pages, "
            f"got {len(pages)} — refusing to extract from a changed document")
    found: dict[int, list[int]] = {}
    for physical, page in enumerate(pages, start=1):
        if not FIRST_QUESTION_PAGE <= physical <= LAST_QUESTION_PAGE:
            continue
        for line in page.splitlines():
            if HEADING.match(line):
                continue
            match = NUMBER_LINE.match(line)
            if match and 1 <= int(match.group(1)) <= 500:
                found.setdefault(int(match.group(1)), []).append(physical)
    problems = {n: found.get(n, []) for n in range(1, 501)
                if len(found.get(n, [])) != 1}
    if problems:
        raise SystemExit(
            f"{category}: question numbers not located exactly once "
            f"(number -> pages): {problems} — not guessing")
    result = [found[n][0] for n in range(1, 501)]
    if any(a > b for a, b in zip(result, result[1:])):
        raise SystemExit(f"{category}: pages decrease as question number rises")
    if result[0] != FIRST_QUESTION_PAGE or result[-1] != LAST_QUESTION_PAGE:
        raise SystemExit(
            f"{category}: Q1 on physical {result[0]}, Q500 on physical "
            f"{result[-1]}; expected {FIRST_QUESTION_PAGE}/{LAST_QUESTION_PAGE}")
    for question, printed in zip(SECTION_START_QUESTIONS,
                                 SECTION_PRINTED_STARTS[category]):
        physical = result[question - 1]
        if physical != printed + PRINTED_OFFSET:
            raise SystemExit(
                f"{category}: section-start Q{question} on physical "
                f"{physical}, contents page implies {printed + PRINTED_OFFSET}")
    return result


def build(local: dict[str, str | None]) -> dict:
    data = {
        "description": "Physical PDF page (1-indexed) of each official "
                       "DoTM 2082-83 question, by licence category; "
                       "array index 0 is question 1. Printed footer "
                       "page = physical - printed_offset.",
        "page_basis": "physical_pdf_page",
        "printed_offset": PRINTED_OFFSET,
        "generated_by": "scripts/extract-official-source-pages.py",
        "sources": {},
        "pages": {},
    }
    with tempfile.TemporaryDirectory() as tmp:
        for category, url in SOURCES.items():
            if local[category]:
                pdf_path = Path(local[category])
            else:
                pdf_path = Path(tmp) / (category.replace("/", "") + ".pdf")
                with urllib.request.urlopen(url, timeout=120) as response:
                    pdf_path.write_bytes(response.read())
            data["sources"][category] = {
                "url": url,
                "sha256": hashlib.sha256(pdf_path.read_bytes()).hexdigest(),
                "pdf_pages": EXPECTED_PDF_PAGES,
            }
            data["pages"][category] = extract(category, pdf_path)
    return data


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--ak", help="local Category A/K PDF instead of downloading")
    parser.add_argument("--b", help="local Category B PDF instead of downloading")
    parser.add_argument("--check", action="store_true",
                        help="fail if the committed JSON differs from a fresh extraction")
    parser.add_argument("--output", default=str(
        Path(__file__).resolve().parent.parent
        / "backend/database/seeders/data/official-source-pages.json"))
    args = parser.parse_args()

    data = build({"A/K": args.ak, "B": args.b})
    rendered = json.dumps(data, indent=2) + "\n"
    output = Path(args.output)
    if args.check:
        if not output.is_file() or output.read_text() != rendered:
            print(f"MISMATCH: {output} differs from a fresh extraction",
                  file=sys.stderr)
            return 1
        print(f"OK: {output} matches a fresh extraction "
              f"(500 A/K + 500 B, physical pages "
              f"{FIRST_QUESTION_PAGE}-{LAST_QUESTION_PAGE})")
        return 0
    output.write_text(rendered)
    for category, pages in data["pages"].items():
        print(f"{category}: 500 questions, physical pages "
              f"{pages[0]}-{pages[-1]}, sha256 "
              f"{data['sources'][category]['sha256'][:12]}…")
    print(f"wrote {output}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
