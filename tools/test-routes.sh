#!/usr/bin/env bash
# Whole-response differential test: public and admin routes, native WPASM vs emulated.
# Needs tools/db/setup.sh and tools/native-ref.sh running. Exit status != 0 on any difference.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
export PHP_NET=host
PUBLIC=(/ '/?p=1' '/?p=6' '/?p=5' '/?p=4' '/?page_id=7' '/?cat=1' '/?s=needle' '/?feed=rss2' '/?feed=atom'
    '/?feed=rss' '/?feed=rdf' '/?m=200508' '/?paged=2' '/?author=1' '/wp-login.php' '/wp-admin/' '/xmlrpc.php'
    '/wp-register.php' '/?p=6&feed=rss2' '/wp-links-opml.php' '/?p=999')
ADMIN=(/wp-admin/ /wp-admin/edit.php /wp-admin/post.php /wp-admin/edit-comments.php /wp-admin/categories.php
    /wp-admin/link-manager.php /wp-admin/users.php /wp-admin/options-general.php /wp-admin/options-reading.php
    /wp-admin/themes.php /wp-admin/plugins.php '/wp-admin/post.php?action=edit&post=1' /wp-admin/edit-pages.php
    /wp-admin/profile.php /wp-admin/moderation.php)
status=0
tools/php bin/compare.php "$@" "${PUBLIC[@]}" || status=1
tools/php bin/compare.php --data='log=admin&pwd=adminpass&redirect_to=wp-admin%2F' /wp-login.php || status=1
COOKIE=$(tools/php bin/run.php --request=/wp-login.php --data='log=admin&pwd=adminpass&redirect_to=wp-admin%2F' --include 2>/dev/null \
    | grep -i '^set-cookie' | sed 's/;.*//; s/^[Ss]et-[Cc]ookie: //' | paste -sd';' | sed 's/;/; /g')
[[ -n "$COOKIE" ]] || { echo "login did not return cookies" >&2; exit 1; }
tools/php bin/compare.php "$@" --cookie="$COOKIE" "${ADMIN[@]}" || status=1
exit $status
