<?php

declare(strict_types=1);

// CLI entry point: php bin/run.php --request=/ [--method=POST --data=... --header='Name: value'] [--include] [--stats] [--trace]

require __DIR__ . '/../src/autoload.php';

use WpasmPhp\Diag\Diagnostics;
use WpasmPhp\Wpasm\Config;
use WpasmPhp\Wpasm\Gateway;
use WpasmPhp\Wpasm\HttpRequest;

$opts = getopt('', ['request:', 'method:', 'data:', 'header:', 'include', 'stats', 'trace', 'debug', 'config:', 'fixed-time:', 'out:']);
$configFile = (string) ($opts['config'] ?? __DIR__ . '/../config.php');
$values = is_file($configFile) ? require $configFile : [];
$config = Config::fromArray(is_array($values) ? $values : [], dirname(__DIR__));
if (isset($opts['fixed-time'])) {
    $config->fixedTime = (int) $opts['fixed-time'];
}
$headers = ['host' => 'localhost', 'user-agent' => 'wpasm-php-cli'];
foreach ((array) ($opts['header'] ?? []) as $h) {
    [$name, $value] = array_map('trim', explode(':', (string) $h, 2)) + [1 => ''];
    $headers[strtolower($name)] = $value;
}
if (isset($opts['data']) && !isset($headers['content-type'])) {
    $headers['content-type'] = 'application/x-www-form-urlencoded';
}
$req = new HttpRequest(
    strtoupper((string) ($opts['method'] ?? (isset($opts['data']) ? 'POST' : 'GET'))),
    (string) ($opts['request'] ?? '/'),
    $headers,
    (string) ($opts['data'] ?? ''),
);
$gw = new Gateway($config);
$gw->debug = isset($opts['stats']) || isset($opts['debug']);
if (isset($opts['trace'])) {
    $gw->trace = static function (string $line): void {
        fwrite(STDERR, "[trace] $line\n");
    };
}
$res = $gw->handle($req);
$out = '';
if (isset($opts['include'])) {
    $out .= "HTTP/1.1 {$res->status}\r\n";
    foreach ($res->headers as [$n, $v]) {
        $out .= "$n: $v\r\n";
    }
    $out .= "\r\n";
}
$out .= $res->body;
if (isset($opts['out'])) {
    file_put_contents((string) $opts['out'], $out);
} else {
    fwrite(STDOUT, $out);
}
if ($res->guestStderr !== '') {
    fwrite(STDERR, $res->guestStderr);
}
if (isset($opts['stats'])) {
    fwrite(STDERR, "status: {$res->status}\n" . $res->stats->report());
    if ($gw->lastProcess !== null) {
        fwrite(STDERR, Diagnostics::statsReport($gw->lastProcess, $res->stats->runSeconds));
    }
}
exit($res->status >= 500 ? 1 : 0);
