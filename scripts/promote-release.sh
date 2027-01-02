#!/usr/bin/env bash
# Promote a tested master commit to the `release` branch, stamping
# backend/.deployed-commit with that commit's SHA in a single
# stamp-only commit on top of it.
#
# Why: Northflank builds the release branch but injects no commit
# SHA into the container, so the demo page said "Deployed commit:
# not recorded" forever. The stamp file travels with the exact tree
# Northflank builds: config/quality.php and docker/entrypoint.sh
# read it when no APP_DEPLOYED_COMMIT / build-arg stamp exists.
# The stamped value is the tested master commit that was promoted
# (the release head itself is that commit plus this one stamp file,
# nothing else). It is never derived from test metrics.
#
# The stamp file is gitignored on master (a committed copy there
# would go stale), so it is force-added here; it exists only on the
# release branch. Each promotion therefore diverges from the
# previous release head by its stamp commit, so the push uses
# --force-with-lease against the head observed at the start: a
# concurrent promotion wins and this run fails instead of silently
# overwriting it. An older tested commit never replaces a newer
# stamped one (ancestry check on the stamped SHA).
#
# Env:
#   TESTED_SHA     Commit to promote (required, full SHA preferred).
#   RELEASE_BRANCH Branch to update (default release).
#   STAMP_PATH     Repo-relative stamp file
#                  (default backend/.deployed-commit).
#   REMOTE         Remote name (default origin).
# Requires full history (workflow checks out with fetch-depth: 0).
set -euo pipefail

tested_sha="${TESTED_SHA:-}"
release_branch="${RELEASE_BRANCH:-release}"
stamp_path="${STAMP_PATH:-backend/.deployed-commit}"
remote="${REMOTE:-origin}"

if ! printf '%s' "$tested_sha" | grep -Eq '^[0-9a-fA-F]{7,40}$'; then
  echo "TESTED_SHA must be a git commit SHA, got: ${tested_sha:-<empty>}" >&2
  exit 1
fi
tested_sha="$(git rev-parse --verify "${tested_sha}^{commit}")"

git config user.name >/dev/null 2>&1 || git config user.name "github-actions[bot]"
git config user.email >/dev/null 2>&1 || \
  git config user.email "41898282+github-actions[bot]@users.noreply.github.com"

current_head=""
stamped_sha=""
if git fetch --quiet "$remote" "$release_branch" 2>/dev/null; then
  current_head="$(git rev-parse FETCH_HEAD)"
  if git cat-file -e "${current_head}:${stamp_path}" 2>/dev/null; then
    stamped_sha="$(git show "${current_head}:${stamp_path}" | tr -d ' \t\r\n' | tr 'A-F' 'a-f')"
    printf '%s' "$stamped_sha" | grep -Eq '^[0-9a-f]{7,40}$' || stamped_sha=""
  fi
fi

if [ -n "$stamped_sha" ]; then
  stamped_commit="$(git rev-parse --verify --quiet "${stamped_sha}^{commit}" || true)"
  if [ "$stamped_commit" = "$tested_sha" ]; then
    echo "release already stamped with tested commit ${tested_sha}; nothing to do."
    exit 0
  fi
  if [ -n "$stamped_commit" ] && \
     git merge-base --is-ancestor "$tested_sha" "$stamped_commit" 2>/dev/null; then
    echo "Not promoting ${tested_sha}: release is already stamped with newer commit ${stamped_commit}."
    exit 0
  fi
elif [ -n "$current_head" ] && [ "$current_head" != "$tested_sha" ] && \
     git merge-base --is-ancestor "$tested_sha" "$current_head" 2>/dev/null; then
  # Unstamped release head (pre-automation promotion) already ahead.
  echo "Not promoting ${tested_sha}: release head ${current_head} is already newer."
  exit 0
fi

# Build the stamp commit on the exact tested tree.
git reset --quiet --hard "$tested_sha"
mkdir -p "$(dirname "$stamp_path")"
printf '%s\n' "$tested_sha" > "$stamp_path"
git add -f "$stamp_path"
git commit --quiet -m "chore: stamp deployed commit ${tested_sha} [skip ci]"

if [ -n "$current_head" ]; then
  git push --quiet --force-with-lease="refs/heads/${release_branch}:${current_head}" \
    "$remote" "HEAD:refs/heads/${release_branch}"
else
  git push --quiet "$remote" "HEAD:refs/heads/${release_branch}"
fi
echo "Promoted tested commit ${tested_sha} to ${remote}/${release_branch} with ${stamp_path} stamp."
