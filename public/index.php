<?php

declare(strict_types=1);

// Web entry point: every request is answered by the emulated WPASM binary
// (or, for static assets, read from the WPASM docroot as a web server would).

require dirname(__DIR__) . '/src/autoload.php';

use WpasmPhp\Wpasm\Config;
use WpasmPhp\Wpasm\Gateway;
use WpasmPhp\Wpasm\HttpRequest;

// The shared-hosting package defines WPASM_PHP_BASE (its app/ directory) before including this file.
$base = defined('WPASM_PHP_BASE') ? (string) constant('WPASM_PHP_BASE') : dirname(__DIR__);
$values = is_file($base . '/config.php') ? require $base . '/config.php' : [];
$config = Config::fromArray(is_array($values) ? $values : [], $base);
set_time_limit($config->timeLimit > 0 ? (int) ceil($config->timeLimit) + 5 : 0);

$fail = static function (int $status, string $message): void {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message, "\n";
};
// With post data reading on, PHP consumes multipart bodies and php://input stays empty.
$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_starts_with($contentType, 'multipart/form-data') && (bool) ini_get('enable_post_data_reading')) {
    error_log('wpasm-php: multipart/form-data needs enable_post_data_reading=Off (see DEPLOY.md)');
    $fail(500, 'Internal Server Error: the server is not configured for file uploads.');
    return;
}
$request = HttpRequest::fromGlobals($config->maxBodyBytes);
if ($request === null) {
    $fail(413, 'Request body too large.');
    return;
}
try {
    $result = (new Gateway($config))->handle($request);
} catch (\Throwable $e) {
    error_log('wpasm-php: ' . $e);
    $fail(500, 'Internal Server Error');
    return;
}

http_response_code($result->status);
foreach ($result->headers as [$name, $value]) {
    header("$name: $value", false);
}
if ($result->stats->emulated) {
    header(sprintf('X-WPASM-PHP: %d instructions; %.3f s', $result->stats->instructions, $result->stats->runSeconds));
}
if ($result->status >= 500 && $result->guestStderr !== '') {
    error_log("wpasm-php: guest failure\n" . $result->guestStderr);
}
echo $result->body;
