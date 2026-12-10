<?php

declare(strict_types=1);

// Differential check of whole responses: the same FastCGI request goes to native WPASM
// (a real FastCGI server, tools/native-ref.sh) and to the emulated guest.
// php bin/compare.php --native=127.0.0.1:19025 [--save=var/compare] /uri1 /uri2 ...

require __DIR__ . '/../src/autoload.php';

use WpasmPhp\FastCgi\Protocol;
use WpasmPhp\Wpasm\Config;
use WpasmPhp\Wpasm\Gateway;
use WpasmPhp\Wpasm\HttpRequest;

$opts = getopt('', ['native:', 'save:', 'config:', 'cookie:', 'data:'], $rest);
$uris = array_slice($argv, $rest);
$values = require (string) ($opts['config'] ?? __DIR__ . '/../config.php');
$config = Config::fromArray($values, dirname(__DIR__));
$gw = new Gateway($config);
[$nhost, $nport] = explode(':', (string) ($opts['native'] ?? '127.0.0.1:19025'));
$save = isset($opts['save']) ? (string) $opts['save'] : null;
if ($save !== null && !is_dir($save)) {
    mkdir($save, 0o777, true);
}

/** Masks values that legitimately differ between two runs (timings, request timestamps). */
function normalize(string $s): string
{
    $s = preg_replace('/\d+(\.\d+)? seconds/', 'N seconds', $s) ?? $s;
    $s = preg_replace('/\d+ queries/', 'N queries', $s) ?? $s;
    return $s;
}

/**
 * @param list<array{string, string}> $headers
 * @return list<array{string, string}>
 */
function normalizeHeaders(array $headers): array
{
    return array_map(static fn (array $h): array => strcasecmp($h[0], 'Last-Modified') === 0 ? [$h[0], 'N'] : $h, $headers);
}

$fail = 0;
foreach ($uris as $uri) {
    $headers = ['host' => 'localhost', 'user-agent' => 'wpasm-php-compare'];
    if (isset($opts['cookie'])) {
        $headers['cookie'] = (string) $opts['cookie'];
    }
    $data = isset($opts['data']) ? (string) $opts['data'] : '';
    if ($data !== '') {
        $headers['content-type'] = 'application/x-www-form-urlencoded';
    }
    $req = new HttpRequest($data !== '' ? 'POST' : 'GET', $uri, $headers, $data);
    $bytes = $gw->fastCgiRequest($req);
    if ($bytes === null) {
        echo "SKIP $uri (static file)\n";
        continue;
    }
    $sock = stream_socket_client("tcp://$nhost:$nport", $errno, $errstr, 10);
    if ($sock === false) {
        fwrite(STDERR, "cannot connect to native WPASM at $nhost:$nport: $errstr\n");
        exit(2);
    }
    $before = time();
    fwrite($sock, $bytes);
    $out = stream_get_contents($sock);
    fclose($sock);
    [$nStatus, $nHeaders, $nBody] = Protocol::decodeResponse((string) $out)->http();
    // The guest seeds its PRNG and prints dates from CLOCK_REALTIME seconds: replay the
    // native run's second when it did not straddle a second boundary.
    $config->fixedTime = time() === $before ? $before : null;
    $t = hrtime(true);
    $emu = $gw->handle($req);
    $secs = (hrtime(true) - $t) / 1e9;
    $same = $nStatus === $emu->status && normalizeHeaders($nHeaders) === normalizeHeaders($emu->headers) && normalize($nBody) === normalize($emu->body);
    $exact = $nBody === $emu->body;
    printf(
        "%s %-40s status %d/%d body %d/%d bytes%s  (%d instr, %.2f s)\n",
        $same ? 'SAME' : 'DIFF',
        $uri,
        $nStatus,
        $emu->status,
        strlen($nBody),
        strlen($emu->body),
        $same && !$exact ? ' (after normalizing timings)' : '',
        $emu->stats->instructions,
        $secs,
    );
    if ($save !== null) {
        $slug = trim(preg_replace('/[^A-Za-z0-9]+/', '_', $uri) ?? 'x', '_') ?: 'root';
        file_put_contents("$save/$slug.native.html", $nBody);
        file_put_contents("$save/$slug.emulated.html", $emu->body);
    }
    if (!$same) {
        $fail++;
        if (normalizeHeaders($nHeaders) !== normalizeHeaders($emu->headers)) {
            echo '  headers native:   ' . json_encode($nHeaders) . "\n  headers emulated: " . json_encode($emu->headers) . "\n";
        }
        if ($emu->guestStderr !== '') {
            echo '  guest stderr: ' . substr($emu->guestStderr, 0, 2000) . "\n";
        }
    }
}
exit($fail > 0 ? 1 : 0);
