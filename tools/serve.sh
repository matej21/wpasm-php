#!/usr/bin/env bash
# Serve the web entry point with PHP's built-in server in Docker on 127.0.0.1:$PORT.
# PHP_JIT=1 enables OPcache + tracing JIT. Stop: docker stop wpasm-php-web
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PORT="${PORT:-18025}"
OPTS=(-d memory_limit=1G -d enable_post_data_reading=0 -d opcache.enable_cli=0)
if [[ "${PHP_JIT:-0}" == "1" ]]; then
    OPTS=(-d memory_limit=1G -d enable_post_data_reading=0 -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M)
fi
docker rm -f wpasm-php-web >/dev/null 2>&1 || true
docker run -d --rm --name wpasm-php-web --network host --cpus "${PHP_CPUS:-1}" -u "$(id -u):$(id -g)" \
    -v "$ROOT:/app" -w /app php:8.3-cli php "${OPTS[@]}" -S "127.0.0.1:$PORT" -t public public/router.php >/dev/null
sleep 0.5
echo "WPASM-PHP on http://127.0.0.1:$PORT/"
