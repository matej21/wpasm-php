<?php

declare(strict_types=1);

// Runs each generated family in the emulator and compares the state dumps with the native
// reference dumps (tests/diff/build/<family>.native). Exits 1 on any mismatch.
// Usage: php tests/diff/compare.php [family ...] [--max-report=N]

require __DIR__ . '/../../src/autoload.php';

use WpasmPhp\Cpu\CpuFault;
use WpasmPhp\Diag\Diagnostics;
use WpasmPhp\Elf\ElfImage;
use WpasmPhp\Linux\KernelConfig;
use WpasmPhp\Linux\Process;

const DUMP = 392;
const FLAG_BITS = 0xCD5; // CF PF AF ZF SF DF OF
const REG = ['rax', 'rcx', 'rdx', 'rbx', 'rsp', 'rbp', 'rsi', 'rdi', 'r8', 'r9', 'r10', 'r11', 'r12', 'r13', 'r14', 'r15'];

$dir = __DIR__ . '/build';
$maxReport = 5;
$families = [];
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--max-report=')) {
        $maxReport = (int) substr($a, 13);
    } else {
        $families[] = $a;
    }
}
if ($families === []) {
    foreach (glob("$dir/*.json") ?: [] as $f) {
        $families[] = basename($f, '.json');
    }
    sort($families);
}

function flagNames(int $f): string
{
    $n = [];
    foreach (['CF' => 0x1, 'PF' => 0x4, 'AF' => 0x10, 'ZF' => 0x40, 'SF' => 0x80, 'DF' => 0x400, 'OF' => 0x800] as $k => $b) {
        if ($f & $b) {
            $n[] = $k;
        }
    }
    return $n === [] ? '-' : implode(' ', $n);
}

$total = 0;
$failed = 0;
foreach ($families as $fam) {
    $manifest = json_decode((string) file_get_contents("$dir/$fam.json"), true);
    $native = (string) @file_get_contents("$dir/$fam.native");
    if (strlen($native) !== count($manifest) * DUMP) {
        fprintf(STDERR, "%s: native dump has %d bytes, expected %d (run tools/test-diff.sh)\n", $fam, strlen($native), count($manifest) * DUMP);
        exit(2);
    }
    $out = '';
    $config = new KernelConfig();
    $config->stdout = static function (string $s) use (&$out): void {
        $out .= $s;
    };
    $proc = new Process(ElfImage::fromFile("$dir/$fam"), [$fam], [], $config);
    $t = hrtime(true);
    $fault = null;
    try {
        $proc->cpu->run(200_000_000);
    } catch (CpuFault $e) {
        $fault = $e;
    }
    $secs = (hrtime(true) - $t) / 1e9;
    $famFail = 0;
    $reported = 0;
    foreach ($manifest as $k => $case) {
        $total++;
        $exp = substr($native, $k * DUMP, DUMP);
        $act = (string) substr($out, $k * DUMP, DUMP);
        if (strlen($act) !== DUMP) {
            $famFail++;
            if ($reported++ < $maxReport) {
                echo "[$fam #$k] no emulator output: {$case['insn']}\n";
                if ($fault !== null) {
                    echo Diagnostics::faultReport($fault, $proc);
                    $fault = null;
                }
            }
            continue;
        }
        $e = unpack('P49', $exp);
        $a = unpack('P49', $act);
        $mask = FLAG_BITS & ~$case['undef'];
        $diffs = [];
        for ($r = 0; $r < 16; $r++) {
            if ($e[$r + 1] !== $a[$r + 1]) {
                $diffs[] = sprintf('%s exp %016x act %016x', REG[$r], $e[$r + 1], $a[$r + 1]);
            }
        }
        if (($e[17] & $mask) !== ($a[17] & $mask)) {
            $diffs[] = sprintf('flags exp [%s] act [%s] (compared: %s)', flagNames($e[17] & $mask), flagNames($a[17] & $mask), flagNames($mask));
        }
        for ($x = 0; $x < 4; $x++) {
            if ($e[18 + 2 * $x] !== $a[18 + 2 * $x] || $e[19 + 2 * $x] !== $a[19 + 2 * $x]) {
                $diffs[] = sprintf('xmm%d exp %016x%016x act %016x%016x', $x, $e[19 + 2 * $x], $e[18 + 2 * $x], $a[19 + 2 * $x], $a[18 + 2 * $x]);
            }
        }
        for ($q = 0; $q < 24; $q++) {
            if ($e[26 + $q] !== $a[26 + $q]) {
                $where = $q < 16 ? sprintf('scratch_mid%+d', $q * 8 - 64) : sprintf('stack_top%+d', ($q - 16) * 8 - 48);
                $diffs[] = sprintf('mem %s exp %016x act %016x', $where, $e[26 + $q], $a[26 + $q]);
            }
        }
        if ($diffs !== []) {
            $famFail++;
            if ($reported++ < $maxReport) {
                echo "[$fam #$k] " . str_replace("\n", ' ; ', $case['insn']) . "\n";
                $in = [];
                foreach ($case['regs'] as $r => $v) {
                    if ($r !== 4 && preg_match('/\b(' . REG[$r] . '|' . ['eax', 'ecx', 'edx', 'ebx', 'esp', 'ebp', 'esi', 'edi'][$r % 8] . ')\b/', $case['insn'] . ' ' . REG[$r])) {
                        $in[] = REG[$r] . '=' . $v;
                    }
                }
                echo '    in:  ' . implode(' ', array_slice($in, 0, 6)) . ' flags=[' . flagNames($case['flags']) . "]\n";
                foreach ($diffs as $d) {
                    echo "    $d\n";
                }
            }
        }
    }
    printf("%-8s %5d cases  %5d failed  (%d instr, %.1f s)\n", $fam, count($manifest), $famFail, $proc->cpu->icount, $secs);
    $failed += $famFail;
}
printf("TOTAL    %5d cases  %5d passed  %5d failed\n", $total, $total - $failed, $failed);
exit($failed > 0 ? 1 : 0);
