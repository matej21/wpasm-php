<?php

declare(strict_types=1);

// Differential test of the database path: the same request sequence (public routes, login, admin
// routes, a comment and an admin post, then pages showing them) through MariaDB and through the
// in-process SQLite shim. Both databases must start from the seed (tools/db/setup.sh, a fresh
// copy of var/wasm/wordpress.seed.sqlite). php wasm/tools/compare-sqlite.php SQLITE_FILE
require __DIR__ . '/../bootstrap.php';

use WpasmPhp\Wasm\SqliteConnector;
use WpasmPhp\Wpasm\Config;
use WpasmPhp\Wpasm\Gateway;
use WpasmPhp\Wpasm\HttpRequest;
use WpasmPhp\Wpasm\HttpResult;

$values = require __DIR__ . '/../../config.php';
$maria = Config::fromArray($values, dirname(__DIR__, 2));
$sqlite = Config::fromArray($values, dirname(__DIR__, 2));
$connector = new SqliteConnector($argv[1], $sqlite->dbUser, $sqlite->dbPass);
$sqlite->dbConnector = $connector;
$maria->fixedTime = $sqlite->fixedTime = 1765400000;

$public = ['/', '/?p=1', '/?p=6', '/?p=5', '/?p=4', '/?page_id=7', '/?cat=1', '/?s=needle', '/?feed=rss2', '/?feed=atom',
    '/?feed=rss', '/?feed=rdf', '/?m=200508', '/?paged=2', '/?author=1', '/wp-login.php', '/wp-admin/', '/xmlrpc.php',
    '/wp-register.php', '/?p=6&feed=rss2', '/wp-links-opml.php', '/?p=999'];
$admin = ['/wp-admin/', '/wp-admin/edit.php', '/wp-admin/post.php', '/wp-admin/edit-comments.php', '/wp-admin/categories.php',
    '/wp-admin/link-manager.php', '/wp-admin/users.php', '/wp-admin/options-general.php', '/wp-admin/options-reading.php',
    '/wp-admin/themes.php', '/wp-admin/plugins.php', '/wp-admin/post.php?action=edit&post=1', '/wp-admin/edit-pages.php',
    '/wp-admin/profile.php', '/wp-admin/moderation.php'];

function req(string $uri, string $data = '', string $cookie = ''): HttpRequest
{
    $h = ['host' => 'localhost', 'user-agent' => 'wpasm-php-compare'];
    if ($cookie !== '') {
        $h['cookie'] = $cookie;
        $h['referer'] = '/wp-admin/post.php';
    }
    if ($data !== '') {
        $h['content-type'] = 'application/x-www-form-urlencoded';
    }
    return new HttpRequest($data !== '' ? 'POST' : 'GET', $uri, $h, $data);
}

function norm(HttpResult $r): string
{
    $s = "{$r->status}\n";
    foreach ($r->headers as [$n, $v]) {
        $s .= strcasecmp($n, 'Last-Modified') === 0 ? "$n: N\n" : "$n: $v\n";
    }
    $s .= preg_replace(['/\d+(\.\d+)? seconds/', '/\d+ queries/'], ['N seconds', 'N queries'], $r->body);
    return $s;
}

$same = 0;
$diff = [];
$cookie = '';
$run = static function (HttpRequest $req, string $label) use ($maria, $sqlite, &$same, &$diff): HttpResult {
    $a = (new Gateway($maria))->handle($req);
    $b = (new Gateway($sqlite))->handle($req);
    if (norm($a) === norm($b)) {
        $same++;
        printf("SAME %-45s %d, %d bytes\n", $label, $a->status, strlen($a->body));
    } else {
        $diff[] = $label;
        $slug = trim(preg_replace('/[^A-Za-z0-9]+/', '_', $label) ?? 'x', '_');
        @mkdir(__DIR__ . '/../../var/wasm/compare', 0777, true);
        file_put_contents(__DIR__ . "/../../var/wasm/compare/$slug.maria", norm($a));
        file_put_contents(__DIR__ . "/../../var/wasm/compare/$slug.sqlite", norm($b));
        printf("DIFF %-45s %d/%d, %d/%d bytes\n", $label, $a->status, $b->status, strlen($a->body), strlen($b->body));
    }
    return $a;
};

foreach ($public as $u) {
    $run(req($u), $u);
}
$login = $run(req('/wp-login.php', 'log=admin&pwd=adminpass&redirect_to=wp-admin%2F'), 'POST /wp-login.php');
$cookies = [];
foreach ($login->headers as [$n, $v]) {
    if (strcasecmp($n, 'Set-Cookie') === 0) {
        $cookies[] = explode(';', $v, 2)[0];
    }
}
$cookie = implode('; ', $cookies);
foreach ($admin as $u) {
    $run(req($u, '', $cookie), $u);
}
$run(req('/wp-comments-post.php', 'author=Emulated+Visitor&email=visitor%40example.com&url=&comment=Comment+via+shim&comment_post_ID=1'), 'POST /wp-comments-post.php');
$run(req('/wp-admin/post.php', 'action=post&post_title=Admin+post+via+shim&content=Written+through+the+emulated+wp-admin.&publish=Publish', $cookie), 'POST /wp-admin/post.php');
foreach (['/', '/?p=1', '/wp-admin/edit-comments.php', '/wp-admin/edit.php'] as $u) {
    $run(req($u, '', str_starts_with($u, '/wp-admin') ? $cookie : ''), "after writes $u");
}
printf("%d same, %d different%s\nsqlite: %d queries, %.3f s in the translator\n", $same, count($diff), $diff === [] ? '' : ': ' . implode(', ', $diff), $connector->adapter->queries, $connector->adapter->querySeconds);
exit($diff === [] ? 0 : 1);
