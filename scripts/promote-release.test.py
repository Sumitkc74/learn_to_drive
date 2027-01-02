#!/usr/bin/env python3
"""Local simulation for scripts/promote-release.sh (no network).

Bare origin + clone: promote older, promote newer (stamp commit
diverges, force-with-lease), re-promote same (no-op), promote older
again (must skip, newer stamp kept). The stamp file must be the
only difference from the tested tree.

Run: python3 scripts/promote-release.test.py
"""
import os
import subprocess
import sys
import tempfile
from pathlib import Path

SCRIPT = Path(__file__).resolve().parent / "promote-release.sh"
STAMP = "backend/.deployed-commit"


def git(cwd, *args, check=True):
    result = subprocess.run(["git", *args], cwd=cwd, capture_output=True, text=True)
    if check and result.returncode != 0:
        raise AssertionError(f"git {' '.join(args)} failed: {result.stderr}")
    return result


def commit_all(cwd, message):
    git(cwd, "add", "-A")
    git(cwd, "commit", "--quiet", "-m", message)
    return git(cwd, "rev-parse", "HEAD").stdout.strip()


def promote(clone, sha):
    env = {**os.environ, "TESTED_SHA": sha}
    result = subprocess.run(["bash", str(SCRIPT)], cwd=clone, env=env,
                            capture_output=True, text=True)
    assert result.returncode == 0, f"promote {sha} failed: {result.stdout} {result.stderr}"
    return result.stdout


def main():
    with tempfile.TemporaryDirectory() as tmp:
        tmp = Path(tmp)
        origin = tmp / "origin.git"
        git(tmp, "init", "--quiet", "--bare", "-b", "master", str(origin))
        seed = tmp / "seed"
        git(tmp, "clone", "--quiet", str(origin), str(seed))
        git(seed, "config", "user.name", "Seed")
        git(seed, "config", "user.email", "seed@example.com")
        git(seed, "checkout", "--quiet", "-B", "master")
        (seed / "backend").mkdir()
        (seed / "backend" / ".gitignore").write_text("/.deployed-commit\n")
        (seed / "code.txt").write_text("older\n")
        older = commit_all(seed, "older")
        (seed / "code.txt").write_text("newer\n")
        newer = commit_all(seed, "newer")
        git(seed, "push", "--quiet", "origin", "master")
        assert not (seed / STAMP).exists(), "stamp must not exist on master"

        clone = tmp / "ci"
        git(tmp, "clone", "--quiet", str(origin), str(clone))
        git(clone, "config", "user.name", "github-actions[bot]")
        git(clone, "config", "user.email", "bot@example.com")

        out = promote(clone, older)
        assert "Promoted" in out, out
        stamp = git(origin, "show", f"release:{STAMP}").stdout.strip()
        assert stamp == older, stamp
        parent = git(origin, "rev-parse", "release^").stdout.strip()
        assert parent == older, "stamp commit sits directly on the tested commit"
        diff = git(origin, "diff", "--name-only", f"{older}..release").stdout.split()
        assert diff == [STAMP], diff
        print("ok: first promotion stamps the tested commit, stamp-only diff")

        out = promote(clone, newer)
        assert "Promoted" in out, out
        assert git(origin, "show", f"release:{STAMP}").stdout.strip() == newer
        assert git(origin, "rev-parse", "release^").stdout.strip() == newer
        head = git(origin, "rev-parse", "release").stdout.strip()
        print("ok: newer promotion replaces the stamp (force-with-lease)")

        out = promote(clone, newer)
        assert "already stamped" in out, out
        assert git(origin, "rev-parse", "release").stdout.strip() == head
        print("ok: re-promoting the same commit is a no-op")

        out = promote(clone, older)
        assert "already stamped with newer" in out, out
        assert git(origin, "rev-parse", "release").stdout.strip() == head
        assert git(origin, "show", f"release:{STAMP}").stdout.strip() == newer
        print("ok: older commit never overwrites a newer stamp")

        bad = subprocess.run(["bash", str(SCRIPT)], cwd=clone,
                             env={**os.environ, "TESTED_SHA": "master"},
                             capture_output=True, text=True)
        assert bad.returncode == 1, bad.stdout
        print("ok: a branch name is refused as TESTED_SHA")

    print("promote-release: all simulations passed")
    return 0


if __name__ == "__main__":
    sys.exit(main())
