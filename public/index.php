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

$request = HttpRequest::fromGlobals($config->maxBodyBytes);
if ($request === null) {
    http_response_code(413);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Request body too large.\n";
    return;
}
$result = (new Gateway($config))->handle($request);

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
