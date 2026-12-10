<?php

declare(strict_types=1);

namespace WpasmPhp\Linux;

/**
 * The only TCP destination the guest may connect to. The guest is given $ip (an IPv4 literal);
 * the host connects to $connectHost, which may be a hostname.
 */
final class DatabaseEndpoint
{
    public function __construct(
        public readonly string $ip,
        public readonly int $port,
        public readonly string $connectHost,
    ) {
    }

    public static function fromHost(string $host, int $port): self
    {
        $ip = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $host : gethostbyname($host);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new \InvalidArgumentException("cannot resolve database host $host to IPv4");
        }
        return new self($ip, $port, $host);
    }
}
