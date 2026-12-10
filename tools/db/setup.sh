#!/usr/bin/env bash
# Start a local MariaDB 11.4 (same major as upstream's image) on 127.0.0.1:$DB_PORT and load the
# upstream WPASM seed exactly as upstream's Dockerfile + entrypoint do: seed.sql, empty
# siteurl/home, then the WP Shop demo. Data lives on tmpfs; `tools/db/setup.sh reset` reloads it.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
NAME="${DB_CONTAINER:-wpasm-php-mariadb}"
PORT="${DB_PORT:-33325}"
SRC="$ROOT/vendor-src/wpasm"
[[ -f "$SRC/deploy/seed.sql" ]] || { echo "run tools/build-wpasm.sh first (needs the pinned upstream checkout)" >&2; exit 1; }

if ! docker inspect "$NAME" >/dev/null 2>&1; then
    docker run -d --rm --name "$NAME" --network host --cpus 2 --cpuset-cpus 8-15 \
        --tmpfs /var/lib/mysql -e MARIADB_ROOT_PASSWORD=root \
        mariadb:11.4 --port="$PORT" --bind-address=127.0.0.1 --sql-mode="" \
        --skip-name-resolve --performance-schema=OFF --innodb-buffer-pool-size=32M >/dev/null
fi
for _ in $(seq 1 120); do
    docker exec "$NAME" mariadb-admin -uroot -proot -h127.0.0.1 -P"$PORT" ping --silent >/dev/null 2>&1 && break
    sleep 0.5
done
sql() { docker exec -i "$NAME" mariadb -uroot -proot -h127.0.0.1 -P"$PORT" "$@"; }
sql -e "
    DROP DATABASE IF EXISTS wordpress; CREATE DATABASE wordpress;
    CREATE USER IF NOT EXISTS 'wp'@'127.0.0.1' IDENTIFIED VIA mysql_native_password USING PASSWORD('wppass');
    CREATE USER IF NOT EXISTS 'wp'@'localhost' IDENTIFIED VIA mysql_native_password USING PASSWORD('wppass');
    GRANT ALL PRIVILEGES ON wordpress.* TO 'wp'@'127.0.0.1';
    GRANT ALL PRIVILEGES ON wordpress.* TO 'wp'@'localhost';
    FLUSH PRIVILEGES;"
sql --force wordpress < "$SRC/deploy/seed.sql"
sql wordpress -e "UPDATE wp_options SET option_value='' WHERE option_name IN ('siteurl','home');"
sql wordpress < "$SRC/deploy/shop/shop-demo.sql"
echo "MariaDB $NAME ready on 127.0.0.1:$PORT (db wordpress, user wp/wppass): $(sql -N wordpress -e 'SELECT COUNT(*) FROM wp_posts') posts"
