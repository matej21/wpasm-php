<?php

declare(strict_types=1);

// MysqlShimFd against Playground's MySQL_Session, as a MySQL client sees it: handshake with
// mysql_native_password, a query on SQLite, two pipelined queries in one write, a query split
// across writes, and an internal adapter error, which must become ERR 1105 (not kill PHP).
// Runs under native PHP and php-wasm: php wasm/tests/shim-test.php
require __DIR__ . '/../bootstrap.php';

use WP_MySQL_Proxy\Adapter\Adapter;
use WP_MySQL_Proxy\MySQL_Authentication;
use WP_MySQL_Proxy\MySQL_Protocol;
use WP_MySQL_Proxy\MySQL_Result;
use WP_MySQL_Proxy\MySQL_Session;
use WpasmPhp\Wasm\MysqlShimFd;
use WpasmPhp\Wasm\ShimLogger;
use WpasmPhp\Wasm\SqliteAdapter;

final class FailingAdapter implements Adapter
{
    public function __construct(private readonly Adapter $inner)
    {
    }

    public function handle_query(string $query): MySQL_Result
    {
        if ($query === 'FAIL') {
            throw new RuntimeException('internal failure at /secret/path.php');
        }
        return $this->inner->handle_query($query);
    }
}

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    echo ($ok ? 'ok' : 'FAIL') . " - $what\n";
    $failures += $ok ? 0 : 1;
}

function packet(int $seq, string $payload): string
{
    return substr(pack('V', strlen($payload)), 0, 3) . chr($seq) . $payload;
}

/** @return list<string> payloads of all complete packets in $bytes */
function payloads(string $bytes): array
{
    $out = [];
    for ($o = 0; $o + 4 <= strlen($bytes);) {
        $len = unpack('V', substr($bytes, $o, 3) . "\0")[1];
        $out[] = substr($bytes, $o + 4, $len);
        $o += 4 + $len;
    }
    return $out;
}

function drain(MysqlShimFd $fd): string
{
    $all = '';
    while ($fd->pollIn(0)) {
        $chunk = $fd->read(7); // small reads, like a guest with a short buffer
        if (!is_string($chunk) || $chunk === '') {
            break;
        }
        $all .= $chunk;
    }
    return $all;
}

$pdo = wasm_open_sqlite(':memory:');
$pdo->query('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(20) NOT NULL)');
$pdo->query("INSERT INTO t VALUES (1, 'one'), (2, 'two')");
$logger = new ShimLogger();
$session = new MySQL_Session(new FailingAdapter(new SqliteAdapter($pdo)), 1, new MySQL_Authentication('wp', 'wppass', MySQL_Protocol::AUTH_PLUGIN_MYSQL_NATIVE_PASSWORD), $logger);
$fd = new MysqlShimFd($session);

// Handshake v10: version\0, thread id, salt part 1, filler, caps, charset, status, caps, salt len, 10 reserved, salt part 2.
$hello = payloads(drain($fd))[0];
$p = strpos($hello, "\0", 1) + 1 + 4;
$salt = substr($hello, $p, 8);
$p += 8 + 1 + 2 + 1 + 2 + 2 + 1 + 10;
$salt .= substr($hello, $p, 12);
$hash = sha1('wppass', true);
$scramble = $hash ^ sha1($salt . sha1($hash, true), true);
$caps = 0x200 | 0x8000 | 0x80000 | 0x8; // PROTOCOL_41, SECURE_CONNECTION, PLUGIN_AUTH, CONNECT_WITH_DB
$login = pack('VVC', $caps, 1 << 24, 8) . str_repeat("\0", 23) . "wp\0" . chr(20) . $scramble . "wordpress\0mysql_native_password\0";
$fd->write(packet(1, $login));
$r = payloads(drain($fd));
check(($r[0][0] ?? '') === "\x00", 'login with mysql_native_password is accepted');
check($session->is_authenticated(), 'session is authenticated');

$fd->write(packet(0, "\x03SELECT name FROM t WHERE id = 2"));
$r = payloads(drain($fd));
check(count($r) >= 3 && str_contains(implode('', $r), 'two'), 'query result set reaches the client');

$fd->write(packet(0, "\x03SELECT 1") . packet(0, "\x03SELECT 2"));
$r = drain($fd);
check(substr_count($r, "\x01" . '1') >= 1 && substr_count($r, "\x01" . '2') >= 1, 'two pipelined queries in one write both get answers');

$q = packet(0, "\x03SELECT name FROM t WHERE id = 1");
$fd->write(substr($q, 0, 5));
check(!$fd->pollIn(0), 'half a packet: nothing to read yet');
$fd->write(substr($q, 5));
check(str_contains(drain($fd), 'one'), 'packet split across writes is answered once complete');

$fd->write(packet(0, "\x03FAIL"));
$r = payloads(drain($fd));
check(($r[0][0] ?? '') === "\xFF" && unpack('v', substr($r[0], 1, 2))[1] === 1105, 'internal adapter error becomes ERR 1105');
check(!str_contains($r[0] ?? '', '/secret/'), 'internal error details do not reach the client');
check(count($logger->messages) === 1 && str_contains($logger->messages[0], 'internal failure'), 'internal error is logged by ShimLogger');

$fd->write(packet(0, "\x01")); // COM_QUIT
check($fd->read(16) === '', 'after COM_QUIT the connection reads EOF');

echo $failures === 0 ? "all shim checks passed\n" : "$failures shim checks failed\n";
exit($failures === 0 ? 0 : 1);
