#!/usr/bin/env bash
# Clone (if needed) and build upstream WPASM at the pinned commit inside the devtools container.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PIN="$(cat "$ROOT/tools/WPASM_COMMIT")"
SRC="$ROOT/vendor-src/wpasm"
if [[ ! -d "$SRC/.git" ]]; then
    git clone https://github.com/cullenwebber/wpasm "$SRC"
fi
git -C "$SRC" fetch -q origin "$PIN" 2>/dev/null || true
git -C "$SRC" checkout -q "$PIN"
docker run --rm --cpus 2 --network none -u "$(id -u):$(id -g)" \
    -v "$SRC:/src" -w /src wpasm-php-devtools ./build.sh build
mkdir -p "$ROOT/guest"
cp "$SRC/build/wp-fcgi" "$ROOT/guest/wp-fcgi"
rm -rf "$ROOT/guest/static" && cp -r "$SRC/static" "$ROOT/guest/static"
echo "guest/wp-fcgi: $(sha256sum "$ROOT/guest/wp-fcgi" | cut -c1-16)"
