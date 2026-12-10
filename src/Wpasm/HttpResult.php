<?php

declare(strict_types=1);

namespace WpasmPhp\Wpasm;

/** The HTTP response produced for a request, plus emulation statistics. */
final class HttpResult
{
    /** @param list<array{string, string}> $headers */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
        public readonly RunStats $stats,
        public readonly string $guestStderr = '',
    ) {
    }
}
