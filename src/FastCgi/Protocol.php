<?php

declare(strict_types=1);

namespace WpasmPhp\FastCgi;

/** FastCGI 1.0 record encoding and decoding (host side). */
final class Protocol
{
    public const BEGIN_REQUEST = 1;
    public const ABORT_REQUEST = 2;
    public const END_REQUEST = 3;
    public const PARAMS = 4;
    public const STDIN = 5;
    public const STDOUT = 6;
    public const STDERR = 7;
    public const RESPONDER = 1;

    public static function record(int $type, int $requestId, string $content): string
    {
        $out = '';
        // Content is limited to 65535 bytes per record; split longer streams.
        foreach ($content === '' ? [''] : str_split($content, 65535) as $chunk) {
            $len = strlen($chunk);
            $pad = (8 - ($len % 8)) % 8;
            $out .= pack('CCnnCC', 1, $type, $requestId, $len, $pad, 0) . $chunk . str_repeat("\0", $pad);
        }
        return $out;
    }

    private static function length(int $n): string
    {
        return $n < 128 ? chr($n) : pack('N', $n | 0x80000000);
    }

    /** @param array<string, string> $params */
    public static function encodeParams(array $params): string
    {
        $out = '';
        foreach ($params as $k => $v) {
            $k = (string) $k;
            $out .= self::length(strlen($k)) . self::length(strlen($v)) . $k . $v;
        }
        return $out;
    }

    /**
     * One complete request (BEGIN_REQUEST, PARAMS, STDIN) without keep-alive.
     *
     * @param array<string, string> $params
     */
    public static function encodeRequest(array $params, string $body, int $requestId = 1): string
    {
        return self::record(self::BEGIN_REQUEST, $requestId, pack('nCx5', self::RESPONDER, 0))
            . self::record(self::PARAMS, $requestId, self::encodeParams($params))
            . self::record(self::PARAMS, $requestId, '')
            . ($body !== '' ? self::record(self::STDIN, $requestId, $body) : '')
            . self::record(self::STDIN, $requestId, '');
    }

    /** Parses the records a FastCGI application wrote. */
    public static function decodeResponse(string $bytes): Response
    {
        $res = new Response();
        $pos = 0;
        $len = strlen($bytes);
        while ($pos + 8 <= $len) {
            $h = unpack('Cversion/Ctype/nid/nlen/Cpad', $bytes, $pos);
            $pos += 8;
            $content = (string) substr($bytes, $pos, $h['len']);
            $pos += $h['len'] + $h['pad'];
            if ($h['type'] === self::STDOUT) {
                $res->stdout .= $content;
            } elseif ($h['type'] === self::STDERR) {
                $res->stderr .= $content;
            } elseif ($h['type'] === self::END_REQUEST && strlen($content) >= 5) {
                $e = unpack('NappStatus/CprotocolStatus', $content);
                $res->ended = true;
                $res->appStatus = $e['appStatus'];
                $res->protocolStatus = $e['protocolStatus'];
            }
        }
        $res->trailingBytes = $len - min($pos, $len);
        return $res;
    }
}
