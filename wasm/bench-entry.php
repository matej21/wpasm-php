<?php

declare(strict_types=1);

// Benchmark entry shared by php-wasm (wasm/run-node.mjs) and native PHP: one JSON line per run.
// Inputs come from globals set by the caller: $wasmUris, $wasmRuns, $wasmConfig, $wasmOutDir.
// $wasmConfig['sqlite_path'] switches the database to the in-process SQLite shim.

require __DIR__ . '/bootstrap.php';

use WpasmPhp\Wasm\SqliteConnector;
use WpasmPhp\Wpasm\Config;
use WpasmPhp\Wpasm\Gateway;
use WpasmPhp\Wpasm\HttpRequest;

/** @var list<string> $wasmUris */
/** @var int $wasmRuns */
/** @var array<string, mixed> $wasmConfig */
/** @var string|null $wasmOutDir */
$config = Config::fromArray($wasmConfig, dirname(__DIR__));
$connector = null;
if (isset($wasmConfig['sqlite_path'])) {
    $connector = new SqliteConnector((string) $wasmConfig['sqlite_path'], $config->dbUser, $config->dbPass);
    $config->dbConnector = $connector;
}
foreach ($wasmUris as $uri) {
    for ($k = 0; $k < $wasmRuns; $k++) {
        $t = hrtime(true);
        $gw = new Gateway($config);
        $res = $gw->handle(new HttpRequest('GET', $uri, ['host' => 'localhost']));
        $wall = (hrtime(true) - $t) / 1e9;
        if ($wasmOutDir !== null && $k === 0) {
            file_put_contents($wasmOutDir . '/' . (preg_replace('/[^A-Za-z0-9]+/', '_', $uri) ?: 'root') . '.html', $res->body);
        }
        echo json_encode([
            'uri' => $uri,
            'run' => $k,
            'status' => $res->status,
            'bytes' => strlen($res->body),
            'md5' => md5($res->body),
            'instructions' => $res->stats->instructions,
            'loadSeconds' => round($res->stats->loadSeconds, 4),
            'runSeconds' => round($res->stats->runSeconds, 4),
            'dbWaitSeconds' => round($res->stats->dbWaitSeconds, 4),
            'wallSeconds' => round($wall, 4),
            'sqliteQueries' => $connector?->adapter->queries,
            'sqliteSeconds' => $connector !== null ? round($connector->adapter->querySeconds, 4) : null,
            'peakMiB' => round(memory_get_peak_usage() / 1048576, 1),
            'peakRealMiB' => round(memory_get_peak_usage(true) / 1048576, 1),
            'stderr' => substr($res->guestStderr, 0, 300),
        ]), "\n";
    }
}
