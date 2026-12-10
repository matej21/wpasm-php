<?php

declare(strict_types=1);

namespace WpasmPhp\Linux;

/**
 * The only TCP destination the guest may connect to. The guest is given $ip (an IPv4 literal);
 * the host connects to $connectHost: a hostname or IP (TCP to $port), or a unix:// socket URL.
 * With a $connector the connection stays in-process and $connectHost is unused.
 */
final class DatabaseEndpoint
{
    public function __construct(
        public readonly string $ip,
        public readonly int $port,
        public readonly string $connectHost,
        public readonly ?DatabaseConnector $connector = null,
    ) {
    }

    public function streamUrl(): string
    {
        return str_starts_with($this->connectHost, 'unix://') ? $this->connectHost : "tcp://{$this->connectHost}:{$this->port}";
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
