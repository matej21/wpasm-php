<?php

declare(strict_types=1);

// The public demo's read-only rule in worker-entry.php: blocked paths stay blocked however they
// are encoded (the guest routes on the rawurldecode()d path), and writes are refused.
// php wasm/tests/read-only-test.php (native or through wasm/tests/run-in-wasm.mjs)

$failures = 0;
$db = sys_get_temp_dir() . '/read-only-test.sqlite';
copy(__DIR__ . '/../../var/wasm/wordpress.seed.sqlite', $db);

function entry(string $method, string $uri): int
{
    global $db;
    $wasmRequestFile = sys_get_temp_dir() . '/read-only-test.json';
    file_put_contents($wasmRequestFile, json_encode([
        'method' => $method, 'uri' => $uri, 'headers' => [], 'body' => $method === 'POST' ? 'log=admin&pwd=adminpass' : '',
        'host' => 'localhost', 'https' => false, 'sqlite_path' => $db, 'read_only' => true,
    ]));
    ob_start();
    require __DIR__ . '/../worker-entry.php';
    $out = json_decode((string) ob_get_clean(), true, 8, JSON_THROW_ON_ERROR);
    return $out['status'];
}

$cases = [
    ['GET', '/wp-login.php', 403], ['GET', '/wp-login%2ephp', 403], ['GET', '/wp-login%2Ephp?action=logout', 403],
    ['GET', '/WP-LOGIN.PHP', 403], ['GET', '/wp-%61dmin/', 403], ['GET', '//wp-admin/edit.php', 403],
    ['GET', '/wp-admin', 403], ['GET', '/wp-admin%3F/', 403], ['GET', '/xmlrpc%2ephp', 403], ['GET', '/wp-comments-post.php', 403],
    ['GET', '/wp-trackback.php?p=1', 403], ['GET', '/wp-pass.php', 403], ['GET', '/wp-register.php', 403],
    ['POST', '/', 405], ['POST', '/wp-login.php', 405], ['PUT', '/index.php', 405],
    ['GET', '/wp-content/themes/default/style.css', 200], ['GET', '/wp-login.php.css', 403], // prefix match: over-blocking a non-existent path is the safe side
];
foreach ($cases as [$method, $uri, $want]) {
    $got = entry($method, $uri);
    $ok = $got === $want;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'ok' : 'FAIL') . " - $method $uri -> $got (want $want)\n";
}
unlink($db);
echo $failures === 0 ? "all read-only checks passed\n" : "$failures read-only checks failed\n";
exit($failures === 0 ? 0 : 1);
