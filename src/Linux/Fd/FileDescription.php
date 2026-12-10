<?php

declare(strict_types=1);

namespace WpasmPhp\Linux\Fd;

use WpasmPhp\Linux\Errno;

/** An open file description in the guest fd table. Errors are returned as negative errno. */
abstract class FileDescription
{
    /** Bytes read (possibly '' at EOF) or a negative errno. */
    public function read(int $len): string|int
    {
        return -Errno::EBADF;
    }

    /** Bytes written or a negative errno. */
    public function write(string $data): int
    {
        return -Errno::EBADF;
    }

    public function close(): void
    {
    }

    /** POLLIN readiness without blocking longer than $timeoutMs (-1 = forever). */
    public function pollIn(int $timeoutMs): bool
    {
        return true;
    }

    /** st_mode for fstat. */
    public function mode(): int
    {
        return 0o020666; // character device
    }

    public function size(): int
    {
        return 0;
    }

    public function seek(int $offset, int $whence): int
    {
        return -Errno::ESPIPE;
    }
}
