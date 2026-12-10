<?php

declare(strict_types=1);

// Benchmark entry shared by php-wasm (wasm/run-node.mjs, wasm/web) and native PHP
// (wasm/bench-native.php): one JSON line per run. Its input is a JSON file whose path is in
// $wasmArgsFile: {"uris": [...], "runs": n, "config": {...}, "outDir": string|null}.
// config.sqlite_path switches the database to the in-process SQLite shim.

require __DIR__ . '/bootstrap.php';

use WpasmPhp\Wasm\SqliteConnector;
use WpasmPhp\Wpasm\Config;
use WpasmPhp\Wpasm\Gateway;
use WpasmPhp\Wpasm\HttpRequest;

/** @var string $wasmArgsFile */
$args = json_decode((string) file_get_contents($wasmArgsFile), true, 8, JSON_THROW_ON_ERROR);
if (!is_array($args) || !is_array($args['uris'] ?? null) || !is_int($args['runs'] ?? null) || !is_array($args['config'] ?? null)
    || !(is_string($args['outDir'] ?? null) || ($args['outDir'] ?? null) === null)) {
    throw new InvalidArgumentException('bad benchmark arguments');
}
$uris = array_map('strval', $args['uris']);
$runs = max(1, $args['runs']);
$outDir = $args['outDir'];
$config = Config::fromArray($args['config'], dirname(__DIR__));
$connector = null;
if (isset($args['config']['sqlite_path'])) {
    $connector = new SqliteConnector((string) $args['config']['sqlite_path'], $config->dbUser, $config->dbPass);
    $config->dbConnector = $connector;
}
foreach ($uris as $uri) {
    for ($k = 0; $k < $runs; $k++) {
        memory_reset_peak_usage();
        $q0 = $connector?->adapter->queries ?? 0;
        $s0 = $connector?->adapter->querySeconds ?? 0.0;
        $e0 = $connector !== null ? count($connector->logger->messages) : 0;
        $t = hrtime(true);
        $gw = new Gateway($config);
        $res = $gw->handle(new HttpRequest('GET', $uri, ['host' => 'localhost']));
        $wall = (hrtime(true) - $t) / 1e9;
        if ($outDir !== null && $k === 0) {
            file_put_contents($outDir . '/' . (preg_replace('/[^A-Za-z0-9]+/', '_', $uri) ?: 'root') . '.html', $res->body);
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
            'sqliteQueries' => $connector !== null ? $connector->adapter->queries - $q0 : null,
            'sqliteSeconds' => $connector !== null ? round($connector->adapter->querySeconds - $s0, 4) : null,
            'shimErrors' => $connector !== null ? array_slice($connector->logger->messages, $e0) : null,
            'peakMiB' => round(memory_get_peak_usage() / 1048576, 1),
            'peakRealMiB' => round(memory_get_peak_usage(true) / 1048576, 1),
            'stderr' => substr($res->guestStderr, 0, 300),
        ]), "\n";
    }
}
