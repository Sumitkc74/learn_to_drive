#!/usr/bin/env python3
"""Fail if a file that could be committed looks like it holds a secret.

Stdlib only, so it runs the same in CI, in the pre-push hook
(.githooks/pre-push), and on Windows:

    python scripts/check-secrets.py            # tracked + untracked, not ignored
    python scripts/check-secrets.py --staged   # only staged files
    python scripts/check-secrets.py path ...   # explicit files/dirs

Findings print file:line and the rule name only -- never the matched
value. A line that is a deliberate fake can opt out with a trailing
``secret-scan:allow`` comment; keep that rare and obvious.

This is a safety net, not proof: it catches committed .env files,
key material, and well-known provider token shapes. Real values
belong in backend/.env (git-ignored) or the host's env settings.
"""

from __future__ import annotations

import argparse
import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent

# Filenames that must never be committed, whatever they contain.
FORBIDDEN_NAME = re.compile(
    r"(^|/)(\.env(\..*)?|auth\.json|key\.properties|google-services\.json"
    r"|GoogleService-Info\.plist|id_rsa.*|id_ed25519.*"
    r"|.*\.(pem|key|p12|pfx|jks|keystore|mobileprovision))$",
    re.IGNORECASE,
)
ALLOWED_NAME = re.compile(r"(^|/)\.env(\..*)?\.example$", re.IGNORECASE)

# High-confidence provider token shapes.
CONTENT_RULES = [
    # Anchored: code that builds a PEM header at runtime (WebPushSender)
    # is not a committed key; a pasted key block has the header alone.
    ("private-key", re.compile(r"^\s*-----BEGIN (?:RSA |EC |OPENSSH |PGP )?PRIVATE KEY-----\s*(\\n.*)?$")),
    ("aws-access-key", re.compile(r"\b(?:AKIA|ASIA)[0-9A-Z]{16}\b")),
    ("github-token", re.compile(r"\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{30,}\b|\bgithub_pat_[A-Za-z0-9_]{30,}\b")),
    ("google-api-key", re.compile(r"\bAIza[0-9A-Za-z_-]{30,}\b")),
    ("slack-token", re.compile(r"\bxox[baprs]-[A-Za-z0-9-]{10,}\b")),
    ("stripe-live-key", re.compile(r"\b[rs]k_live_[A-Za-z0-9]{16,}\b")),
    ("age-secret-key", re.compile(r"\bAGE-SECRET-KEY-1[0-9A-Z]{50,}\b")),
    ("jwt", re.compile(r"\beyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b")),
]

# NAME='value' where the name says secret and the value is a long,
# spaceless quoted literal. Unquoted values only count in env/YAML
# files, where NAME=value really is a literal; in code an unquoted
# right-hand side is an expression (variable, call), not a secret.
ASSIGNMENT = re.compile(
    r"""(?ix)
    ["']?\b(?P<name>[A-Z0-9_]*(?:API_KEY|SECRET|PASSWORD|PASSWD|TOKEN|PRIVATE_KEY)[A-Z0-9_]*)
    ["']?\s*(?:=>|=)\s*
    (?P<value>"[^"\s]{16,}"|'[^'\s]{16,}')
    """
)
ENV_ASSIGNMENT = re.compile(
    r"(?i)^\s*(?P<name>[A-Z0-9_]*(?:API_KEY|SECRET|PASSWORD|PASSWD|TOKEN|PRIVATE_KEY)[A-Z0-9_]*)"
    r"\s*[:=]\s*(?P<value>[^\s#]{8,})\s*$"
)
PLACEHOLDER = re.compile(
    r"(?i)example|placeholder|changeme|change-me|your[-_]|xxx|dummy|fake"
    r"|test|demo|sample|redacted|not[-_ ]?set|env\(|config\(|\$\{|<[^>]+>"
    r"|required|nullable|confirmed|\||\{\{"
)
SKIP_SUFFIXES = {".jpg", ".jpeg", ".png", ".gif", ".webp", ".ico", ".pdf",
                 ".zip", ".gz", ".woff", ".woff2", ".ttf", ".lock"}
# Third-party bundles shipped in public/ are not our code to scan.
SKIP_PARTS = {"node_modules", "vendor", ".git", "plugins"}


def candidate_files(staged: bool) -> list[Path]:
    if staged:
        cmd = ["git", "diff", "--cached", "--name-only", "--diff-filter=ACMR"]
    else:
        # What a push could carry: tracked plus untracked-but-not-ignored.
        cmd = ["git", "ls-files", "--cached", "--others", "--exclude-standard"]
    out = subprocess.run(cmd, cwd=ROOT, capture_output=True, text=True)
    if out.returncode != 0:
        print(f"check-secrets: git failed: {out.stderr.strip()}", file=sys.stderr)
        raise SystemExit(2)
    return [ROOT / line for line in out.stdout.splitlines() if line]


def expand(paths: list[str]) -> list[Path]:
    files: list[Path] = []
    for raw in paths:
        path = (ROOT / raw) if not Path(raw).is_absolute() else Path(raw)
        if path.is_dir():
            files += [p for p in sorted(path.rglob("*")) if p.is_file()]
        elif path.is_file():
            files.append(path)
        else:
            print(f"check-secrets: no such path: {raw}", file=sys.stderr)
            raise SystemExit(2)
    return files


def scan_file(path: Path) -> list[str]:
    try:
        rel = path.relative_to(ROOT).as_posix()
    except ValueError:
        rel = path.as_posix()
    if any(part in SKIP_PARTS for part in path.parts):
        return []
    findings: list[str] = []
    if FORBIDDEN_NAME.search(rel) and not ALLOWED_NAME.search(rel):
        findings.append(f"{rel}: forbidden filename (secret material must stay uncommitted)")
        return findings
    if path.suffix.lower() in SKIP_SUFFIXES or path.name.endswith(".min.js"):
        return findings
    try:
        text = path.read_text(encoding="utf-8", errors="strict")
    except (UnicodeDecodeError, OSError):
        return findings  # binary or unreadable; filename rule already applied
    is_example_env = bool(ALLOWED_NAME.search(rel))
    is_test_or_doc = ("/tests/" in f"/{rel}" or "/factories/" in f"/{rel}"
                      or ".test." in path.name
                      or rel.startswith("docs/") or rel.endswith(".md"))
    for lineno, line in enumerate(text.splitlines(), 1):
        if "secret-scan:allow" in line:
            continue
        for rule, pattern in CONTENT_RULES:
            if pattern.search(line):
                findings.append(f"{rel}:{lineno}: {rule}")
        match = ASSIGNMENT.search(line)
        if not match and (is_example_env or path.suffix.lower() in {".yml", ".yaml"}):
            match = ENV_ASSIGNMENT.search(line)
        if match:
            value = match.group("value").strip("\"'")
            # Example env files and real code must hold placeholders only;
            # tests/docs routinely use obvious fakes, so only flag values
            # there that do not read as fake at all.
            if not PLACEHOLDER.search(value) and not value.startswith(("http://", "https://")):
                if is_example_env or not is_test_or_doc:
                    findings.append(f"{rel}:{lineno}: secret-looking assignment "
                                    f"({match.group('name')})")
    return findings


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--staged", action="store_true", help="scan staged files only")
    parser.add_argument("paths", nargs="*", help="files/dirs to scan instead of the git candidate set")
    args = parser.parse_args(argv)
    files = expand(args.paths) if args.paths else candidate_files(args.staged)
    findings = [f for path in files for f in scan_file(path)]
    if findings:
        print("Possible secrets found (values not shown). Remove them, rotate "
              "anything real, and keep values in .env / host env settings:")
        for finding in findings:
            print(f"  {finding}")
        return 1
    print(f"check-secrets: clean ({len(files)} files scanned)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
