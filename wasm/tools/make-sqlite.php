<?php

declare(strict_types=1);

// Build the WPASM SQLite database from the upstream seed, like tools/db/setup.sh does for MariaDB.
// php wasm/tools/make-sqlite.php OUT.sqlite
require __DIR__ . '/../sqlite-seed.php';

$out = $argv[1];
foreach ([$out, "$out-wal", "$out-shm"] as $f) {
    @unlink($f);
}
$src = __DIR__ . '/../../vendor-src/wpasm/deploy';
$siteurl = tempnam(sys_get_temp_dir(), 'siteurl');
file_put_contents($siteurl, "UPDATE wp_options SET option_value='' WHERE option_name IN ('siteurl','home');\n");
$pdo = wasm_open_sqlite($out);
$failed = wasm_seed_sqlite($pdo, ["$src/seed.sql", $siteurl, "$src/shop/shop-demo.sql"]);
unlink($siteurl);
$pdo->get_sqlite_pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
foreach ($failed as $f) {
    fwrite(STDERR, "seed statement failed: $f\n");
}
$posts = $pdo->query('SELECT COUNT(*) FROM wp_posts')->fetchColumn();
echo "$out: $posts posts, " . count($failed) . " failed seed statements\n";
exit($failed === [] ? 0 : 1);
