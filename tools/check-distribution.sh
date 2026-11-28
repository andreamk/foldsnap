#!/usr/bin/env bash
set -euo pipefail
project_root=$(cd "$(dirname "$0")/.." && pwd)
staging=$(mktemp -d "${TMPDIR:-/tmp}/foldsnap-distribution.XXXXXX")
trap 'rm -rf "$staging"' EXIT
php "$project_root/tools/deploy.php" "$staging" --skip-build
unzip -tq "$staging"/foldsnap-*.zip
