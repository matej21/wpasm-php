#!/usr/bin/env bash
# Fetch the Playground MySQL-to-SQLite translator and MySQL wire-protocol session at the pinned
# commit, apply wasm/patches, install php-wasm, and build var/wasm/wordpress.sqlite from the seed.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIR="$ROOT/vendor-src/sqlite-database-integration"
COMMIT="$(cat "$ROOT/wasm/SQLITE_INTEGRATION_COMMIT")"
if [[ ! -d "$DIR/.git" ]]; then
    git clone -q https://github.com/WordPress/sqlite-database-integration.git "$DIR"
fi
git -C "$DIR" fetch -q origin "$COMMIT" 2>/dev/null || true
git -C "$DIR" checkout -q -f "$COMMIT"
for p in "$ROOT"/wasm/patches/*.patch; do
    git -C "$DIR" apply "$p"
done
(cd "$ROOT/wasm" && npm ci --no-audit --no-fund)
mkdir -p "$ROOT/var/wasm"
"$ROOT/tools/php" wasm/tools/make-sqlite.php var/wasm/wordpress.sqlite
cp "$ROOT/var/wasm/wordpress.sqlite" "$ROOT/var/wasm/wordpress.seed.sqlite"
