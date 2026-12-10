<?php

declare(strict_types=1);

namespace WpasmPhp\Linux\Fd;

use WpasmPhp\Linux\Errno;

/**
 * An AF_INET/AF_UNIX stream socket. A listening socket never touches the host network
 * (the FastCGI connection is virtual); a connected socket wraps a real PHP TCP stream.
 */
final class SocketFd extends FileDescription
{
    public const NEW = 0;
    public const BOUND = 1;
    public const LISTENING = 2;
    public const CONNECTED = 3;

    public int $state = self::NEW;
    /** @var resource|null */
    private $stream = null;
    private float $timeout = 30.0;
    /** Seconds spent blocked in reads on this socket. */
    public float $waitSeconds = 0.0;

    public function __construct(public readonly int $domain, public readonly int $type)
    {
    }

    /**
     * @param resource $stream
     * @param float $timeout seconds one blocking read, write or poll may wait
     */
    public function attach($stream, float $timeout): void
    {
        $this->stream = $stream;
        $this->timeout = $timeout;
        stream_set_timeout($stream, (int) $timeout, (int) (fmod($timeout, 1.0) * 1e6));
        $this->state = self::CONNECTED;
    }

    /** @param resource $stream */
    private static function timedOut($stream): bool
    {
        return (bool) (stream_get_meta_data($stream)['timed_out'] ?? false);
    }

    public function read(int $len): string|int
    {
        if ($this->stream === null) {
            return -Errno::ENOTCONN;
        }
        $t = hrtime(true);
        $data = fread($this->stream, $len);
        $this->waitSeconds += (hrtime(true) - $t) / 1e9;
        if ($data === false) {
            return -Errno::EIO;
        }
        if ($data === '' && self::timedOut($this->stream)) {
            return -Errno::ETIMEDOUT;
        }
        return $data;
    }

    public function write(string $data): int
    {
        if ($this->stream === null) {
            return -Errno::ENOTCONN;
        }
        $total = 0;
        $len = strlen($data);
        while ($total < $len) {
            $n = fwrite($this->stream, $total === 0 ? $data : substr($data, $total));
            if ($n === false || $n === 0) {
                if ($total > 0) {
                    return $total;
                }
                return self::timedOut($this->stream) ? -Errno::ETIMEDOUT : -Errno::EPIPE;
            }
            $total += $n;
        }
        return $total;
    }

    public function pollIn(int $timeoutMs): bool
    {
        if ($this->stream === null) {
            return false;
        }
        $r = [$this->stream];
        $w = null;
        $e = null;
        $maxMs = (int) ($this->timeout * 1000);
        if ($timeoutMs < 0 || $timeoutMs > $maxMs) {
            $timeoutMs = $maxMs; // an infinite poll() would block the host request
        }
        $sec = intdiv($timeoutMs, 1000);
        $usec = ($timeoutMs % 1000) * 1000;
        $t = hrtime(true);
        $n = @stream_select($r, $w, $e, $sec, $usec);
        $this->waitSeconds += (hrtime(true) - $t) / 1e9;
        return $n !== false && $n > 0;
    }

    public function mode(): int
    {
        return 0o140777;
    }

    public function close(): void
    {
        if ($this->stream !== null) {
            fclose($this->stream);
            $this->stream = null;
        }
    }
}
