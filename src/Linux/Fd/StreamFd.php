<?php

declare(strict_types=1);

namespace WpasmPhp\Linux\Fd;

/** Standard input/output/error: reads from a fixed buffer, writes to a callback. */
final class StreamFd extends FileDescription
{
    /** @param \Closure(string): void $sink */
    public function __construct(private string $input, private readonly \Closure $sink)
    {
    }

    public function read(int $len): string|int
    {
        $out = substr($this->input, 0, $len);
        $this->input = (string) substr($this->input, strlen($out));
        return $out;
    }

    public function write(string $data): int
    {
        ($this->sink)($data);
        return strlen($data);
    }
}
