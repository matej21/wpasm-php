<?php

declare(strict_types=1);

// Native-PHP counterpart of wasm/run-node.mjs: php wasm/bench-native.php RUNS OUTDIR|- SQLITE|- URI...
// SQLITE is a database file for the in-process shim, or - for MariaDB from config.php.
$config = require __DIR__ . '/../config.php';
if (($argv[3] ?? '-') !== '-') {
    $config['sqlite_path'] = $argv[3];
}
$wasmArgsFile = tempnam(sys_get_temp_dir(), 'wasm-args');
file_put_contents($wasmArgsFile, json_encode([
    'uris' => array_slice($argv, 4) ?: ['/'],
    'runs' => (int) ($argv[1] ?? 1),
    'config' => $config,
    'outDir' => ($argv[2] ?? '-') === '-' ? null : $argv[2],
], JSON_THROW_ON_ERROR));
try {
    require __DIR__ . '/bench-entry.php';
} finally {
    unlink($wasmArgsFile);
}
