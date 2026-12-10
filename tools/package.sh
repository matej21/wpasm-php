#!/usr/bin/env bash
# Build the shared-hosting package: dist/wpasm-php/ and dist/wpasm-php.zip.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
SRC="$ROOT/vendor-src/wpasm"
OUT="$ROOT/dist/wpasm-php"
[[ -f "$ROOT/guest/wp-fcgi" ]] || "$ROOT/tools/build-wpasm.sh"
rm -rf "$ROOT/dist"
mkdir -p "$OUT/app/guest" "$OUT/app/sql" "$OUT/app/public"
cp "$ROOT/package/index.php" "$ROOT/package/DEPLOY.md" "$OUT/"
cp "$ROOT/package/htaccess-root" "$OUT/.htaccess"
cp "$ROOT/package/user.ini" "$OUT/.user.ini"
cp "$ROOT/package/htaccess-app" "$OUT/app/.htaccess"
cp "$ROOT/package/config.php" "$OUT/app/config.php"
cp -r "$ROOT/src" "$OUT/app/src"
cp "$ROOT/public/index.php" "$OUT/app/public/index.php"
cp "$ROOT/guest/wp-fcgi" "$OUT/app/guest/wp-fcgi"
cp -r "$ROOT/guest/static" "$OUT/app/guest/static"
cp "$SRC/LICENSE" "$OUT/app/guest/WPASM-LICENSE"
cp "$ROOT/tools/WPASM_COMMIT" "$OUT/app/guest/WPASM-COMMIT"
cp "$SRC/deploy/seed.sql" "$OUT/app/sql/seed.sql"
cp "$SRC/deploy/shop/shop-demo.sql" "$OUT/app/sql/shop-demo.sql"
(cd "$ROOT/dist" && python3 - <<'PY'
import os
import zipfile

with zipfile.ZipFile('wpasm-php.zip', 'w', zipfile.ZIP_DEFLATED) as z:
    for d, _, files in os.walk('wpasm-php'):
        for f in sorted(files):
            z.write(os.path.join(d, f))
PY
)
echo "dist/wpasm-php.zip: $(du -h "$ROOT/dist/wpasm-php.zip" | cut -f1), $(find "$OUT" -type f | wc -l) files"
