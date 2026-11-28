#!/usr/bin/env bash
# Generate translations from a fresh distribution, preserving the old POT on failure.
set -euo pipefail

project_root=$(cd "$(dirname "$0")/.." && pwd)
command -v wp >/dev/null
staging=$(mktemp -d "${TMPDIR:-/tmp}/foldsnap-pot.XXXXXX")
trap 'rm -rf "$staging"' EXIT

php "$project_root/tools/deploy.php" "$staging"
wp i18n make-pot "$staging/foldsnap" "$staging/foldsnap.pot" \
    --slug=foldsnap --domain=foldsnap "$@"
mv "$staging/foldsnap.pot" "$project_root/languages/foldsnap.pot"
