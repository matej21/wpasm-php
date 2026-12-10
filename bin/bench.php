<?php

declare(strict_types=1);

// Benchmark emulated requests: php bin/bench.php [--runs=5] [--profile] /uri ...
// Each run is a fresh guest process (ELF load, startup, MySQL connect, request), like a web request.
// --profile adds per-handler counts (debug mode, slower) for the last run.

require __DIR__ . '/../src/autoload.php';

use WpasmPhp\Cpu\Op;
use WpasmPhp\Wpasm\Config;
use WpasmPhp\Wpasm\Gateway;
use WpasmPhp\Wpasm\HttpRequest;

$opts = getopt('', ['runs:', 'profile', 'config:'], $rest);
$uris = array_slice($argv, $rest) ?: ['/'];
$runs = max(1, (int) ($opts['runs'] ?? 5));
$values = require (string) ($opts['config'] ?? __DIR__ . '/../config.php');
$config = Config::fromArray($values, dirname(__DIR__));
$jit = function_exists('opcache_get_status') && (opcache_get_status(false)['jit']['on'] ?? false);
printf("PHP %s, JIT %s, %d runs per URI\n", PHP_VERSION, $jit ? 'on' : 'off', $runs);
printf("%-22s %10s %9s %9s %9s %8s %8s %9s\n", 'uri', 'instr', 'min s', 'median s', 'Minstr/s', 'db s', 'load s', 'peak MiB');
foreach ($uris as $uri) {
    $times = [];
    $last = null;
    for ($k = 0; $k < $runs; $k++) {
        $gw = new Gateway($config);
        $res = $gw->handle(new HttpRequest('GET', $uri, ['host' => 'localhost']));
        if ($res->status >= 500) {
            fwrite(STDERR, "request failed: {$res->status}\n{$res->guestStderr}\n");
            exit(1);
        }
        $times[] = $res->stats->runSeconds + $res->stats->loadSeconds;
        $last = $res->stats;
    }
    sort($times);
    $median = $times[intdiv(count($times), 2)];
    printf(
        "%-22s %10d %9.3f %9.3f %9.2f %8.3f %8.3f %9.1f\n",
        $uri,
        $last->instructions,
        $times[0],
        $median,
        $last->instructions / $times[0] / 1e6,
        $last->dbWaitSeconds,
        $last->loadSeconds,
        memory_get_peak_usage() / 1048576,
    );
    if (isset($opts['profile'])) {
        $gw = new Gateway($config);
        $gw->debug = true;
        $gw->handle(new HttpRequest('GET', $uri, ['host' => 'localhost']));
        $stats = $gw->lastProcess?->cpu->opStats ?? [];
        $time = $gw->lastProcess?->cpu->opTime ?? [];
        arsort($time);
        $total = array_sum($stats);
        $totalTime = array_sum($time);
        printf("    %-14s %10s %6s %8s %6s  (debug-mode timing, includes hook overhead)\n", 'handler', 'count', 'count%', 'ns/op', 'time%');
        foreach (array_slice($time, 0, 25, true) as $op => $ns) {
            $n = $stats[$op] ?? 1;
            printf("    %-14s %10d %5.1f%% %8.0f %5.1f%%\n", Op::NAMES[$op] ?? (string) $op, $n, 100 * $n / max(1, $total), $ns / $n, 100 * $ns / max(1, $totalTime));
        }
    }
}
