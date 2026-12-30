#!/usr/bin/env python3
"""Race simulation for scripts/publish-test-metrics.sh.

Builds a bare origin plus publisher clones in a temp directory and
checks the two orderings that raced in Tests #104:

  1. older run finishes after a newer run has published -> it must
     skip (exit 0) and leave the newer figures untouched;
  2. newer run finishes after an older run has published -> it must
     publish on top, with no conflict;
  3. an unrelated commit lands on master after the tested commit ->
     publishing still succeeds on the new head and keeps that commit.

Run: python3 scripts/publish-test-metrics.test.py
"""
import json
import os
import subprocess
import sys
import tempfile
from pathlib import Path

SCRIPT = Path(__file__).resolve().parent / "publish-test-metrics.sh"
METRICS = "backend/config/test-metrics.json"


def git(cwd, *args, check=True):
    result = subprocess.run(
        ["git", *args], cwd=cwd, capture_output=True, text=True
    )
    if check and result.returncode != 0:
        raise AssertionError(f"git {' '.join(args)} failed: {result.stderr}")
    return result


def metrics_json(tested_sha, total):
    return json.dumps({
        "generated_at": "2026-12-30",
        "source": "CI",
        "ci": {"status": "success", "commit_sha": tested_sha,
               "run_url": "https://github.com/example/example/actions/runs/1"},
        "tests": {"total": total, "passed": total, "failed": 0, "skipped": 0},
        "coverage": {"line_percent": 90.0, "lines_covered": 9, "lines_total": 10},
    }, indent=4) + "\n"


def commit_all(cwd, message):
    git(cwd, "add", "-A")
    git(cwd, "commit", "--quiet", "-m", message)
    return git(cwd, "rev-parse", "HEAD").stdout.strip()


def publish(clone, tested_sha, total):
    """Simulate a CI publish job: checkout the tested commit, write
    the generated metrics file, run the publish script."""
    git(clone, "fetch", "--quiet", "origin", "master")
    git(clone, "checkout", "--quiet", "-B", "work", tested_sha)
    path = Path(clone, METRICS)
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(metrics_json(tested_sha, total))
    env = {**os.environ, "TESTED_SHA": tested_sha}
    result = subprocess.run(
        ["bash", str(SCRIPT)], cwd=clone, env=env,
        capture_output=True, text=True,
    )
    assert result.returncode == 0, (
        f"publish failed for {tested_sha}: {result.stdout} {result.stderr}")
    return result.stdout


def origin_metrics(origin):
    shown = git(origin, "show", f"master:{METRICS}").stdout
    return json.loads(shown)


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
        (seed / "README.md").write_text("seed\n")
        base = commit_all(seed, "base")
        # Dated snapshot with no ci block, like the pre-CI file.
        path = seed / METRICS
        path.parent.mkdir(parents=True)
        path.write_text(json.dumps({
            "generated_at": "2026-12-26", "source": "dated snapshot",
            "tests": {"total": 1, "passed": None, "failed": None, "skipped": None},
            "coverage": {"line_percent": 50.0, "lines_covered": 1, "lines_total": 2},
        }) + "\n")
        commit_all(seed, "snapshot metrics")
        (seed / "code.txt").write_text("older\n")
        older = commit_all(seed, "older code")
        (seed / "code.txt").write_text("newer\n")
        newer = commit_all(seed, "newer code")
        git(seed, "push", "--quiet", "origin", "master")
        assert base != older != newer

        clones = {}
        for name in ("pub-a", "pub-b", "pub-c"):
            clone = tmp / name
            git(tmp, "clone", "--quiet", str(origin), str(clone))
            git(clone, "config", "user.name", "github-actions[bot]")
            git(clone, "config", "user.email", "bot@example.com")
            clones[name] = clone

        # 1. Newer run publishes first; the older run finishing late
        #    must skip and not overwrite the newer figures.
        out = publish(clones["pub-a"], newer, 200)
        assert "Published" in out, out
        assert origin_metrics(origin)["ci"]["commit_sha"] == newer
        head_before = git(origin, "rev-parse", "master").stdout.strip()
        out = publish(clones["pub-b"], older, 100)
        assert "Skipping stale metrics" in out, out
        assert git(origin, "rev-parse", "master").stdout.strip() == head_before
        published = origin_metrics(origin)
        assert published["ci"]["commit_sha"] == newer, published
        assert published["tests"]["total"] == 200, published
        print("ok: older run finishing after newer skips, figures kept")

        # Re-running the same commit is a no-op, not a new commit.
        out = publish(clones["pub-a"], newer, 200)
        assert "already published" in out, out
        assert git(origin, "rev-parse", "master").stdout.strip() == head_before
        print("ok: same-commit re-run is a no-op")

    # 2 + 3 in a fresh repo: older publishes, an unrelated commit
    # lands, then the newer run publishes on the moved head.
    with tempfile.TemporaryDirectory() as tmp:
        tmp = Path(tmp)
        origin = tmp / "origin.git"
        git(tmp, "init", "--quiet", "--bare", "-b", "master", str(origin))
        seed = tmp / "seed"
        git(tmp, "clone", "--quiet", str(origin), str(seed))
        git(seed, "config", "user.name", "Seed")
        git(seed, "config", "user.email", "seed@example.com")
        git(seed, "checkout", "--quiet", "-B", "master")
        path = seed / METRICS
        path.parent.mkdir(parents=True)
        path.write_text('{"source": "dated snapshot"}\n')
        commit_all(seed, "snapshot")
        (seed / "code.txt").write_text("older\n")
        older = commit_all(seed, "older code")
        (seed / "code.txt").write_text("newer\n")
        newer = commit_all(seed, "newer code")
        git(seed, "push", "--quiet", "origin", "master")

        clone = tmp / "pub"
        git(tmp, "clone", "--quiet", str(origin), str(clone))
        git(clone, "config", "user.name", "github-actions[bot]")
        git(clone, "config", "user.email", "bot@example.com")

        out = publish(clone, older, 100)
        assert "Published" in out, out
        assert origin_metrics(origin)["tests"]["total"] == 100
        print("ok: older run publishes when nothing newer exists")

        # Unrelated docs commit lands on master (metrics untouched).
        git(seed, "fetch", "--quiet", "origin", "master")
        git(seed, "checkout", "--quiet", "-B", "master", "origin/master")
        (seed / "docs.txt").write_text("docs\n")
        docs = commit_all(seed, "docs")
        git(seed, "push", "--quiet", "origin", "master")

        out = publish(clone, newer, 200)
        assert "Published" in out, out
        published = origin_metrics(origin)
        assert published["ci"]["commit_sha"] == newer, published
        assert published["tests"]["total"] == 200, published
        # The docs commit is still an ancestor of the publish commit.
        git(origin, "merge-base", "--is-ancestor", docs, "master")
        print("ok: newer run publishes on moved head, docs commit kept")

    print("publish-test-metrics: all race simulations passed")
    return 0


if __name__ == "__main__":
    sys.exit(main())
