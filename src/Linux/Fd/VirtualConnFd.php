<?php

declare(strict_types=1);

namespace WpasmPhp\Linux\Fd;

/** The accepted (virtual) client connection: reads a prepared byte stream, captures writes. */
final class VirtualConnFd extends FileDescription
{
    public string $output = '';
    public bool $closed = false;
    private int $pos = 0;

    public function __construct(private readonly string $input)
    {
    }

    public function read(int $len): string|int
    {
        $out = (string) substr($this->input, $this->pos, $len);
        $this->pos += strlen($out);
        return $out;
    }

    public function write(string $data): int
    {
        $this->output .= $data;
        return strlen($data);
    }

    public function pollIn(int $timeoutMs): bool
    {
        return true; // data or EOF is always available
    }

    public function mode(): int
    {
        return 0o140777;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
