#!/usr/bin/env bash
# Publish backend/config/test-metrics.json to master without the
# rebase race that failed Tests #104 (two overlapping runs both
# rebasing a commit that touched the same JSON file).
#
# How it works:
#   1. The generated metrics file is copied aside; no commit is made
#      on top of the (possibly stale) checkout.
#   2. The latest origin/master is fetched and the metrics already
#      published there are inspected. If they were measured on a
#      commit that is newer than (a descendant of) this run's tested
#      commit, this run is stale: it exits 0 without publishing, so
#      an older run finishing late can never overwrite newer figures.
#      The same applies when the published figures already are this
#      commit's, or when ancestry cannot prove this run is newer.
#   3. Otherwise the checkout is reset to the latest origin/master,
#      the generated file is copied in, committed, and pushed. If the
#      push is rejected because master moved again, the whole check
#      repeats against the new head (up to 3 attempts) instead of
#      rebasing, so there is never a merge conflict on the JSON file.
#
# The workflow also serialises this job with a concurrency group;
# this script is the second lock for pushes that land outside that
# group (manual pushes, a second workflow, a re-run).
#
# Env:
#   TESTED_SHA    Commit the metrics were measured on (github.sha).
#                 Defaults to the ci.commit_sha in the generated
#                 file, then to HEAD.
#   METRICS_PATH  Repo-relative metrics file
#                 (default backend/config/test-metrics.json).
#   BRANCH        Branch to publish to (default master).
#   REMOTE        Remote name (default origin).
#
# Requires full history for the ancestry check: the workflow checks
# out with fetch-depth: 0.
set -euo pipefail

metrics_path="${METRICS_PATH:-backend/config/test-metrics.json}"
branch="${BRANCH:-master}"
remote="${REMOTE:-origin}"

if [ ! -f "$metrics_path" ]; then
  echo "Metrics file not found: $metrics_path" >&2
  exit 1
fi

# Read a ci.commit_sha from a metrics JSON file on stdin; prints
# nothing when absent or not a full SHA. python3 is already used by
# the guards job, so it is present on the runner.
read_tested_sha() {
  python3 -c '
import json, re, sys
try:
    sha = json.load(sys.stdin).get("ci", {}).get("commit_sha")
except Exception:
    sha = None
print(sha if isinstance(sha, str) and re.fullmatch(r"[0-9a-f]{40}", sha) else "")
'
}

generated_copy="$(mktemp)"
trap 'rm -f "$generated_copy"' EXIT
cp "$metrics_path" "$generated_copy"

tested_sha="${TESTED_SHA:-}"
if [ -z "$tested_sha" ]; then
  tested_sha="$(read_tested_sha < "$generated_copy")"
fi
if [ -z "$tested_sha" ]; then
  tested_sha="$(git rev-parse HEAD)"
fi

git config user.name >/dev/null 2>&1 || git config user.name "github-actions[bot]"
git config user.email >/dev/null 2>&1 || \
  git config user.email "41898282+github-actions[bot]@users.noreply.github.com"

attempt=1
while [ "$attempt" -le 3 ]; do
  git fetch --quiet "$remote" "$branch"
  remote_head="$(git rev-parse FETCH_HEAD)"

  # Make sure the tested commit object exists locally for the
  # ancestry check (it does with fetch-depth: 0; fetch it if not).
  if ! git cat-file -e "${tested_sha}^{commit}" 2>/dev/null; then
    git fetch --quiet "$remote" "$tested_sha" || true
  fi

  published_sha=""
  if git cat-file -e "${remote_head}:${metrics_path}" 2>/dev/null; then
    published_sha="$(git show "${remote_head}:${metrics_path}" | read_tested_sha)"
  fi

  if [ -n "$published_sha" ]; then
    if [ "$published_sha" = "$tested_sha" ]; then
      echo "Metrics for tested commit ${tested_sha} are already published; nothing to do."
      exit 0
    fi
    # Publish only when this run's tested commit is strictly newer
    # than the commit the published figures were measured on.
    if ! git merge-base --is-ancestor "$published_sha" "$tested_sha" 2>/dev/null; then
      echo "Skipping stale metrics: ${remote}/${branch} already has figures" \
        "measured on ${published_sha}, which is not an ancestor of this" \
        "run's tested commit ${tested_sha}. A newer run has published."
      exit 0
    fi
  fi

  # Build the publish commit on the latest branch head, never by
  # rebasing a metrics commit made on a stale checkout.
  git reset --quiet --hard "$remote_head"
  mkdir -p "$(dirname "$metrics_path")"
  cp "$generated_copy" "$metrics_path"

  if git diff --quiet -- "$metrics_path"; then
    echo "Test metrics unchanged."
    exit 0
  fi

  git add "$metrics_path"
  git commit --quiet -m "Publish test metrics from CI [skip ci]"
  if git push --quiet "$remote" "HEAD:${branch}"; then
    echo "Published test metrics measured on ${tested_sha} to ${remote}/${branch}."
    exit 0
  fi

  echo "Push rejected (${branch} moved); re-checking against the new head (attempt ${attempt}/3)."
  attempt=$((attempt + 1))
done

echo "Could not publish test metrics after 3 attempts; ${branch} kept moving." >&2
exit 1
