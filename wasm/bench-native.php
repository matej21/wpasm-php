<?php

declare(strict_types=1);

// Native-PHP counterpart of wasm/run-node.mjs: php wasm/bench-native.php RUNS OUTDIR URI...
$wasmRuns = (int) ($argv[1] ?? 1);
$wasmOutDir = ($argv[2] ?? '-') === '-' ? null : $argv[2];
$wasmUris = array_slice($argv, 3) ?: ['/'];
$wasmConfig = require __DIR__ . '/../config.php';
require __DIR__ . '/bench-entry.php';
