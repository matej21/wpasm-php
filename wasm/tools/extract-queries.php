<?php

declare(strict_types=1);

// Extract the queries of the WPASM user (wp@) from a MariaDB general log, in order, as JSON lines.
// php wasm/tools/extract-queries.php general.log > queries.jsonl
$lines = file($argv[1], FILE_IGNORE_NEW_LINES) ?: [];
$entries = [];
foreach ($lines as $line) {
    if (preg_match('/^(?:\d{6} [\d:]+)?\t\s*(\d+) (Connect|Query|Init DB|Quit|Field List)\t(.*)$/', $line, $m)) {
        $entries[] = ['id' => (int) $m[1], 'cmd' => $m[2], 'arg' => $m[3]];
    } elseif ($entries !== [] && !str_starts_with($line, 'Time') && !str_contains($line, 'started with:')) {
        $entries[count($entries) - 1]['arg'] .= "\n" . $line;
    }
}
$wp = [];
foreach ($entries as $e) {
    if ($e['cmd'] === 'Connect') {
        $wp[$e['id']] = str_starts_with($e['arg'], 'wp@');
    } elseif (($wp[$e['id']] ?? false) && $e['cmd'] !== 'Quit') {
        echo json_encode(['conn' => $e['id'], 'cmd' => $e['cmd'], 'sql' => $e['arg']]), "\n";
    }
}
