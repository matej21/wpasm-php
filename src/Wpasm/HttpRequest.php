<?php

declare(strict_types=1);

namespace WpasmPhp\Wpasm;

/** A host HTTP request, independent of SAPI. */
final class HttpRequest
{
    /** @param array<string, string> $headers lower-case name => value */
    public function __construct(
        public readonly string $method,
        public readonly string $uri,
        public readonly array $headers = [],
        public readonly string $body = '',
        public readonly string $remoteAddr = '127.0.0.1',
        public readonly string $serverName = 'localhost',
        public readonly int $serverPort = 80,
        public readonly bool $https = false,
    ) {
    }

    /** The current SAPI request, or null when its body exceeds $maxBody bytes. */
    public static function fromGlobals(int $maxBody): ?self
    {
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $maxBody) {
            return null;
        }
        $body = (string) file_get_contents('php://input', false, null, 0, $maxBody + 1);
        if (strlen($body) > $maxBody) {
            return null;
        }
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with((string) $k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr((string) $k, 5)))] = (string) $v;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        return new self(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            (string) ($_SERVER['REQUEST_URI'] ?? '/'),
            $headers,
            $body,
            (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
            (string) ($_SERVER['SERVER_NAME'] ?? 'localhost'),
            (int) ($_SERVER['SERVER_PORT'] ?? 80),
            !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        );
    }
}
