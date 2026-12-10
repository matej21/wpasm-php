<?php

declare(strict_types=1);

// One HTTP request inside php-wasm (Worker or browser): reads $wasmRequestFile, a JSON
// {method, uri, headers, host, https, sqlite_path}, and prints a JSON response
// {status, headers, body (base64), stats}. The database is the SQLite file at sqlite_path.
require __DIR__ . '/bootstrap.php';

use WpasmPhp\Wasm\SqliteConnector;
use WpasmPhp\Wpasm\Config;
use WpasmPhp\Wpasm\Gateway;
use WpasmPhp\Wpasm\HttpRequest;

/** @var string $wasmRequestFile */
$in = json_decode((string) file_get_contents($wasmRequestFile), true, 8, JSON_THROW_ON_ERROR);
if (!is_array($in) || !is_string($in['method'] ?? null) || !is_string($in['uri'] ?? null) || !is_array($in['headers'] ?? null)
    || !is_string($in['host'] ?? null) || !is_bool($in['https'] ?? null) || !is_string($in['sqlite_path'] ?? null)
    || !is_string($in['body'] ?? null)) {
    throw new InvalidArgumentException('bad request description');
}
$headers = [];
foreach ($in['headers'] as $name => $value) {
    if (is_string($name) && is_string($value)) {
        $headers[strtolower($name)] = $value;
    }
}
$config = Config::fromArray(['db_host' => '127.0.0.1', 'db_port' => 3306, 'db_user' => 'wp', 'db_pass' => 'wppass', 'db_name' => 'wordpress'], dirname(__DIR__));
$config->timeLimit = 25.0;
$connector = new SqliteConnector($in['sqlite_path'], $config->dbUser, $config->dbPass);
$config->dbConnector = $connector;
memory_reset_peak_usage();
$t = hrtime(true);
$res = (new Gateway($config))->handle(new HttpRequest(
    $in['method'],
    $in['uri'],
    $headers,
    $in['body'],
    '127.0.0.1',
    $in['host'],
    $in['https'] ? 443 : 80,
    $in['https'],
));
echo json_encode([
    'status' => $res->status,
    'headers' => $res->headers,
    'body' => base64_encode($res->body),
    'stats' => [
        'emulated' => $res->stats->emulated,
        'instructions' => $res->stats->instructions,
        'seconds' => round((hrtime(true) - $t) / 1e9, 4),
        'sqliteQueries' => $connector->adapter->queries,
        'sqliteSeconds' => round($connector->adapter->querySeconds, 4),
        'shimErrors' => $connector->logger->messages,
        'phpPeakMiB' => round(memory_get_peak_usage(true) / 1048576, 1),
        'guestStderr' => substr($res->guestStderr, 0, 300),
    ],
], JSON_THROW_ON_ERROR);
