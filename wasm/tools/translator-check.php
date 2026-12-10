<?php

declare(strict_types=1);

// Can the Playground MySQL-to-SQLite translator serve WPASM? Loads the upstream seed into SQLite
// through the translator, then replays WPASM's captured queries (extract-queries.php) in order.
// php wasm/tools/translator-check.php SQLITE_FILE QUERIES.jsonl SEED.sql...
require __DIR__ . '/../sqlite-seed.php';

[$self, $dbFile, $queryFile] = $argv;
@unlink($dbFile);
$pdo = wasm_open_sqlite($dbFile);
$seedFail = wasm_seed_sqlite($pdo, array_slice($argv, 3));
printf("seed: %d failed statements\n", count($seedFail));
foreach (array_slice($seedFail, 0, 20) as $f) {
    echo "  SEED FAIL: $f\n";
}

$ok = 0;
$failed = [];
$t = hrtime(true);
foreach (file($queryFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $q = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    $sql = $q['cmd'] === 'Init DB' ? 'USE `' . $q['sql'] . '`' : $q['sql'];
    try {
        $st = $pdo->query($sql);
        $st->fetchAll();
        $ok++;
    } catch (Throwable $e) {
        $key = preg_replace(['/\'[^\']*\'/', '/\d+/'], ['?', 'N'], $sql);
        $failed[$key] ??= ['n' => 0, 'sql' => $sql, 'err' => $e->getMessage()];
        $failed[$key]['n']++;
    }
}
$ms = (hrtime(true) - $t) / 1e6;
printf("replay: %d ok, %d failed (%d distinct shapes), %.0f ms, %.2f ms/query\n", $ok, array_sum(array_column($failed, 'n')), count($failed), $ms, $ms / max(1, $ok + count($failed)));
foreach ($failed as $f) {
    printf("  FAIL x%d: %s\n    => %s\n", $f['n'], substr(str_replace("\n", ' ', $f['sql']), 0, 300), substr($f['err'], 0, 300));
}
