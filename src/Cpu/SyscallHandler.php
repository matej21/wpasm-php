<?php

declare(strict_types=1);

namespace WpasmPhp\Cpu;

/** Receives SYSCALL instructions. Returns RAX; may set $cpu->halted to stop the run loop. */
interface SyscallHandler
{
    public function syscall(Cpu $cpu, int $nr, int $a1, int $a2, int $a3, int $a4, int $a5, int $a6): int;
}
