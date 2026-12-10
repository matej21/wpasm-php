<?php

declare(strict_types=1);

namespace WpasmPhp\Cpu;

/** A guest CPU exception (#UD, #DE, #GP, page fault); carries the CPU for diagnostics. */
final class CpuFault extends \RuntimeException
{
    public function __construct(string $message, public readonly Cpu $cpu, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
