#!/usr/bin/env bash
# Writes changelog/released.json: the commit time that first added each changelog entry.
set -euo pipefail
cd "$(dirname "$0")/.."

separator=""
body=""
for file in changelog/*.md; do
    [ "$(basename "$file")" = "README.md" ] && continue
    released=$(git log --first-parent --diff-filter=A --format=%cI --reverse -- "$file" | head -1)
    [ -z "$released" ] && continue
    body+=$(printf '%s"%s": "%s"' "$separator" "$(basename "$file" .md)" "$released")
    separator=", "
done
printf '{%s}\n' "$body" > changelog/released.json
