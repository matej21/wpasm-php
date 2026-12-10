<?php

declare(strict_types=1);

namespace WpasmPhp\Linux\Fd;

use WpasmPhp\Linux\Errno;

/** A read-only regular file or directory from the virtual filesystem. */
final class FileFd extends FileDescription
{
    private int $pos = 0;
    /** @var list<string>|null */
    private ?array $entries = null;

    public function __construct(private readonly string $hostPath, private readonly bool $isDir)
    {
    }

    public function read(int $len): string|int
    {
        if ($this->isDir) {
            return -Errno::EISDIR;
        }
        $data = @file_get_contents($this->hostPath, false, null, $this->pos, $len);
        if ($data === false) {
            return -Errno::EIO;
        }
        $this->pos += strlen($data);
        return $data;
    }

    public function mode(): int
    {
        return $this->isDir ? 0o040755 : 0o100644;
    }

    public function size(): int
    {
        return $this->isDir ? 4096 : (int) filesize($this->hostPath);
    }

    public function seek(int $offset, int $whence): int
    {
        $base = match ($whence) {
            0 => 0,
            1 => $this->pos,
            2 => $this->size(),
            default => null,
        };
        if ($base === null || !is_int($base + $offset) || $base + $offset < 0) {
            return -Errno::EINVAL;
        }
        $this->pos = $base + $offset;
        return $this->pos;
    }

    public function hostPath(): string
    {
        return $this->hostPath;
    }

    /**
     * Remaining directory entries as [name, type] (type: 4 dir, 8 file); consumes them.
     *
     * @return list<array{string, int}>
     */
    public function takeDirEntries(int $max): array
    {
        if (!$this->isDir) {
            return [];
        }
        if ($this->entries === null) {
            $list = @scandir($this->hostPath);
            $this->entries = $list === false ? [] : array_values($list);
        }
        $out = [];
        while ($this->pos < count($this->entries) && count($out) < $max) {
            $name = $this->entries[$this->pos++];
            $out[] = [$name, is_dir($this->hostPath . '/' . $name) ? 4 : 8];
        }
        return $out;
    }

    public function unread(int $n): void
    {
        $this->pos -= $n;
    }
}
