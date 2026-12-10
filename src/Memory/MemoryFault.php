<?php

declare(strict_types=1);

namespace WpasmPhp\Memory;

/** Guest access to unmapped memory or a protection violation (SIGSEGV). */
final class MemoryFault extends \RuntimeException
{
    public function __construct(public readonly int $addr, public readonly string $access)
    {
        parent::__construct(sprintf('segmentation fault: %s at 0x%x', $access, $addr));
    }
}
