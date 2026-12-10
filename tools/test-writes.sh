#!/usr/bin/env bash
# Write paths through the emulated guest only (each run mutates the DB, so no native twin):
# 1. a direct DB edit of a post title shows up in the emulated homepage,
# 2. a visitor comment posted to wp-comments-post.php lands in wp_comments,
# 3. a post published through wp-admin/post.php lands in wp_posts and on the homepage,
# and after each step the homepage still matches native WPASM. Reloads the seed first.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
export PHP_NET=host
SQL() { docker exec -i wpasm-php-mariadb mariadb -N -uwp -pwppass -h127.0.0.1 -P"${DB_PORT:-33325}" wordpress "$@"; }
fail() { echo "FAIL: $*" >&2; exit 1; }
tools/db/setup.sh >/dev/null
STAMP="T$(date +%s)"

SQL -e "UPDATE wp_posts SET post_title='DB edit $STAMP' WHERE ID=1"
tools/php bin/run.php --request=/ --out=/app/var/t-home1.html
grep -q "DB edit $STAMP" var/t-home1.html || fail "edited title missing from emulated homepage"
echo "ok 1 - DB edit of post 1 visible in emulated homepage"
tools/php bin/compare.php / || fail "homepage differs from native after DB edit"

tools/php bin/run.php --request=/wp-comments-post.php \
    --data="author=Emulated+Visitor&email=visitor%40example.com&url=&comment=Comment+$STAMP&comment_post_ID=1" >/dev/null
[[ "$(SQL -e "SELECT COUNT(*) FROM wp_comments WHERE comment_content='Comment $STAMP'")" == 1 ]] || fail "comment not stored"
echo "ok 2 - comment posted through the emulator stored in wp_comments"

COOKIE=$(tools/php bin/run.php --request=/wp-login.php --data='log=admin&pwd=adminpass&redirect_to=wp-admin%2F' --include 2>/dev/null \
    | grep -i '^set-cookie' | sed 's/;.*//; s/^[Ss]et-[Cc]ookie: //' | paste -sd';' | sed 's/;/; /g')
tools/php bin/run.php --request=/wp-admin/post.php --header="Cookie: $COOKIE" --header='Referer: /wp-admin/post.php' \
    --data="action=post&post_title=Admin+post+$STAMP&content=Written+through+the+emulated+wp-admin.&publish=Publish" >/dev/null
[[ "$(SQL -e "SELECT post_status FROM wp_posts WHERE post_title='Admin post $STAMP'")" == publish ]] || fail "admin post not published"
tools/php bin/run.php --request=/ --out=/app/var/t-home2.html
grep -q "Admin post $STAMP" var/t-home2.html || fail "admin post missing from emulated homepage"
echo "ok 3 - post published via emulated wp-admin is stored and rendered"
tools/php bin/compare.php / || fail "homepage differs from native after admin post"

tools/db/setup.sh >/dev/null
echo "all write-path checks passed (seed reloaded)"
