#!/usr/bin/env bash
# Run the native WPASM binary as a FastCGI server (reference for differential tests).
# Same env as the emulated guest; listens on 127.0.0.1:$NATIVE_PORT. Stop: docker stop wpasm-php-native
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PORT="${NATIVE_PORT:-19025}"
DB_PORT="${DB_PORT:-33325}"
docker rm -f wpasm-php-native >/dev/null 2>&1 || true
docker run -d --rm --name wpasm-php-native --network host --cpus 1 \
    -v "$ROOT/guest:/guest:ro" -e TZ=UTC \
    -e WP_HTTP_PORT=0 -e WP_FCGI_CHILDREN=1 -e WP_TURBO=0 \
    -e WP_DB_HOST=127.0.0.1 -e WP_DB_PORT="$DB_PORT" -e WP_DB_USER=wp -e WP_DB_PASS=wppass -e WP_DB_NAME=wordpress \
    -e WP_TABLE_PREFIX=wp_ -e WP_ABSPATH=/var/www/wordpress/ \
    -v "$ROOT/guest/static:/var/www/wordpress:ro" -w /var/www/wordpress \
    wpasm-php-devtools /guest/wp-fcgi "$PORT" >/dev/null
sleep 0.5
echo "native WPASM FastCGI on 127.0.0.1:$PORT"
