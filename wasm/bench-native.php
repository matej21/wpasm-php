<?php

declare(strict_types=1);

// Native-PHP counterpart of wasm/run-node.mjs: [WASM_SQLITE=db.sqlite] php wasm/bench-native.php RUNS OUTDIR URI...
$wasmRuns = (int) ($argv[1] ?? 1);
$wasmOutDir = ($argv[2] ?? '-') === '-' ? null : $argv[2];
$wasmUris = array_slice($argv, 3) ?: ['/'];
$wasmConfig = require __DIR__ . '/../config.php';
if (($sqlite = getenv('WASM_SQLITE')) !== false && $sqlite !== '') {
    $wasmConfig['sqlite_path'] = $sqlite;
}
require __DIR__ . '/bench-entry.php';
