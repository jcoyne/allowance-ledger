#!/usr/bin/env bash
# Deploys the committed code (HEAD) to https://justincoyne.com/allowance/.
# config.php and data/ on the server are never sent, changed or deleted.
# Usage: ./deploy.sh [-n]   (-n shows what would change without changing it)
set -euo pipefail

REMOTE=digger250@iad1-shared-b7-03.dreamhost.com
REMOTE_DIR=justincoyne.com/allowance
URL=https://justincoyne.com/allowance/

cd "$(dirname "$0")"
if [[ -n "$(git status --porcelain)" ]]; then
  echo "Commit or stash your changes first; this deploys HEAD." >&2
  exit 1
fi

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
git archive --prefix=allowance/ HEAD | tar -x -C "$tmp"

rsync -rlptvz --delete "$@" \
  --exclude=/config.php --exclude=/data/ \
  --exclude=/deploy.sh --exclude=/claude-artifact.html \
  "$tmp/allowance/" "$REMOTE:$REMOTE_DIR/"

[[ " $* " == *" -n "* ]] && exit 0
echo "Deployed $(git rev-parse --short HEAD). Checking $URL"
curl -fsS -o /dev/null -w '%{http_code}\n' "$URL"
