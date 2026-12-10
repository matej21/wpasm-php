<?php

declare(strict_types=1);

namespace WpasmPhp\Diag;

use WpasmPhp\Cpu\Cpu;
use WpasmPhp\Cpu\CpuFault;
use WpasmPhp\Cpu\Op;
use WpasmPhp\Linux\Process;
use WpasmPhp\Linux\Syscalls;
use WpasmPhp\Memory\MemoryFault;

/** Human-readable fault and statistics reports. Only used off the hot path. */
final class Diagnostics
{
    public const REG_NAMES = ['rax', 'rcx', 'rdx', 'rbx', 'rsp', 'rbp', 'rsi', 'rdi', 'r8', 'r9', 'r10', 'r11', 'r12', 'r13', 'r14', 'r15'];

    /** @var array<int, string>|null sorted address => symbol */
    private static ?array $symIndex = null;

    public static function symbolize(Process $p, int $addr): string
    {
        if (self::$symIndex === null) {
            $idx = array_flip($p->elf->symbols);
            ksort($idx);
            self::$symIndex = $idx;
        }
        $best = null;
        foreach (self::$symIndex as $a => $name) {
            if ($a > $addr) {
                break;
            }
            $best = [$a, $name];
        }
        if ($best === null) {
            return sprintf('0x%x', $addr);
        }
        return sprintf('0x%x <%s+0x%x>', $addr, $best[1], $addr - $best[0]);
    }

    public static function registers(Cpu $cpu): string
    {
        $out = '';
        foreach (self::REG_NAMES as $n => $name) {
            $out .= sprintf('%4s=%016x%s', $name, $cpu->r[$n], $n % 4 === 3 ? "\n" : '  ');
        }
        $f = $cpu->rflags();
        $out .= sprintf(" rip=%016x  rflags=%08x [%s]\n", $cpu->rip, $f, implode(' ', array_keys(array_filter([
            'CF' => $f & 1, 'PF' => $f & 4, 'AF' => $f & 16, 'ZF' => $f & 64, 'SF' => $f & 128, 'DF' => $f & 1024, 'OF' => $f & 2048,
        ]))));
        return $out;
    }

    public static function faultReport(CpuFault $e, Process $p): string
    {
        $cpu = $p->cpu;
        $out = "\n=== guest fault: " . $e->getMessage() . " ===\n";
        $out .= 'at ' . self::symbolize($p, $cpu->rip) . "\n";
        try {
            $bytes = $p->mem->readBytes($cpu->rip, 15);
            $out .= 'bytes: ' . implode(' ', str_split(bin2hex($bytes), 2)) . "\n";
        } catch (MemoryFault) {
            $out .= "bytes: <unmapped>\n";
        }
        $i = $cpu->icache[$cpu->rip] ?? null;
        if ($i !== null) {
            $out .= 'decoded: ' . (Op::NAMES[$i[Op::I_OP]] ?? '?') . ' ' . json_encode($i) . "\n";
        }
        $prev = $e->getPrevious();
        if ($prev instanceof MemoryFault) {
            $out .= sprintf("memory: %s 0x%x\n", $prev->access, $prev->addr);
        }
        $out .= self::registers($cpu);
        $out .= "stack:\n";
        for ($k = 0; $k < 8; $k++) {
            $a = $cpu->r[4] + $k * 8;
            try {
                $v = $p->mem->read64($a);
                $out .= sprintf("  %016x: %016x  %s\n", $a, $v, $p->mem->isMapped($v) && ($p->mem->prot[$v >> 12] & 4) ? self::symbolize($p, $v) : '');
            } catch (MemoryFault) {
                break;
            }
        }
        if ($cpu->history !== []) {
            $out .= "recent instructions (oldest first):\n";
            foreach (array_slice($cpu->history, -24) as $a) {
                $out .= '  ' . self::symbolize($p, $a) . "\n";
            }
        } else {
            $out .= "(run with --debug for instruction history)\n";
        }
        $out .= sprintf("executed %d instructions\n", $cpu->icount);
        return $out;
    }

    public static function statsReport(Process $p, float $seconds): string
    {
        $cpu = $p->cpu;
        $out = sprintf("instructions: %d in %.3f s (%.0f instr/s)\n", $cpu->icount, $seconds, $seconds > 0 ? $cpu->icount / $seconds : 0);
        $out .= sprintf("decoded instructions cached: %d\n", count($cpu->icache));
        $out .= sprintf("guest memory resident: %.1f MiB, PHP peak memory: %.1f MiB\n", $p->mem->residentBytes() / 1048576, memory_get_peak_usage() / 1048576);
        $out .= sprintf("database wait: %.3f s\n", $p->kernel->dbWaitSeconds());
        if ($cpu->opStats !== []) {
            arsort($cpu->opStats);
            $out .= "top handlers:\n";
            foreach (array_slice($cpu->opStats, 0, 20, true) as $op => $n) {
                $out .= sprintf("  %-14s %10d  %5.1f%%\n", Op::NAMES[$op] ?? $op, $n, 100 * $n / max(1, $cpu->icount));
            }
        }
        if ($p->kernel->syscallStats !== []) {
            arsort($p->kernel->syscallStats);
            $out .= 'syscalls: ' . implode(', ', array_map(
                static fn (int $nr, int $n): string => Syscalls::name($nr) . "=$n",
                array_keys($p->kernel->syscallStats),
                $p->kernel->syscallStats,
            )) . "\n";
        }
        return $out;
    }
}
