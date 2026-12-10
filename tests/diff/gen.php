<?php

declare(strict_types=1);

// Differential test generator: writes one NASM program (+ JSON manifest) per instruction family
// into tests/diff/build/. Each case loads a full CPU state from a record, executes the
// instruction(s) under test and writes a 392-byte state dump to stdout:
//   0..127 GPRs, 128 RFLAGS, 136..199 xmm0-3, 200..327 scratch (page boundary at 264),
//   328..391 stack window around stack_top.
// Usage: php tests/diff/gen.php [seed]

const DUMP_SIZE = 392;
const CF = 0x1;
const PF = 0x4;
const AF = 0x10;
const ZF = 0x40;
const SF = 0x80;
const DF = 0x400;
const OF = 0x800;
const ARITH = CF | PF | AF | ZF | SF | OF;

const R64 = ['rax', 'rcx', 'rdx', 'rbx', 'rsp', 'rbp', 'rsi', 'rdi', 'r8', 'r9', 'r10', 'r11', 'r12', 'r13', 'r14', 'r15'];
const R32 = ['eax', 'ecx', 'edx', 'ebx', 'esp', 'ebp', 'esi', 'edi', 'r8d', 'r9d', 'r10d', 'r11d', 'r12d', 'r13d', 'r14d', 'r15d'];
const R16 = ['ax', 'cx', 'dx', 'bx', 'sp', 'bp', 'si', 'di', 'r8w', 'r9w', 'r10w', 'r11w', 'r12w', 'r13w', 'r14w', 'r15w'];
const R8 = ['al', 'cl', 'dl', 'bl', 'spl', 'bpl', 'sil', 'dil', 'r8b', 'r9b', 'r10b', 'r11b', 'r12b', 'r13b', 'r14b', 'r15b', 'ah', 'ch', 'dh', 'bh'];
const SIZEKW = [1 => 'byte', 2 => 'word', 4 => 'dword', 8 => 'qword'];
const CC = ['o', 'no', 'b', 'ae', 'e', 'ne', 'be', 'a', 's', 'ns', 'p', 'np', 'l', 'ge', 'le', 'g'];
const ALU = ['add', 'or', 'adc', 'sbb', 'and', 'sub', 'xor', 'cmp'];
// Registers reserved for addressing in memory-form cases.
const ADDR_REGS = [3, 5, 9, 12, 13];
const DATA_REGS = [0, 1, 2, 6, 7, 8, 10, 11, 14, 15];

final class Gen
{
    /** @var list<array<string, mixed>> */
    public array $cases = [];
    private string $family = '';
    private int $label = 0;

    public function __construct(int $seed)
    {
        mt_srand($seed);
    }

    public function rnd64(): int
    {
        return (mt_rand(0, 0xFFFFFFFF) << 32) | mt_rand(0, 0xFFFFFFFF);
    }

    public static function mask(int $size): int
    {
        return $size === 8 ? -1 : (1 << ($size * 8)) - 1;
    }

    /** Edge values for an operand width (unsigned representation, 64-bit signed for size 8). */
    public function edges(int $size): array
    {
        $m = self::mask($size);
        $sign = $size === 8 ? PHP_INT_MIN : 1 << ($size * 8 - 1);
        $v = [0, 1, 2, 3, 7, 8, 15, 31, 32, 63, 64, 0x7F, 0x80, 0xFF, 0x7FFF, 0x8000, 0xFFFF, 0x7FFFFFFF, 0x80000000, 0xFFFFFFFF, 1 << 32, $m, $m - 1, $sign, $sign - 1, $sign + 1, PHP_INT_MAX, PHP_INT_MIN];
        $out = [];
        foreach ($v as $x) {
            $out[] = $x & $m;
        }
        return array_values(array_unique($out));
    }

    /** An operand value: an edge or a random value, sometimes with junk above the operand width. */
    public function val(int $size): int
    {
        $m = self::mask($size);
        $x = mt_rand(0, 2) === 0 ? $this->rnd64() & $m : $this->edges($size)[mt_rand(0, count($this->edges($size)) - 1)];
        return $x;
    }

    /** Full register value whose low $size bytes are $v. */
    public function regWith(int $v, int $size): int
    {
        if ($size === 8) {
            return $v;
        }
        $m = self::mask($size);
        $hi = mt_rand(0, 1) === 0 ? 0 : $this->rnd64();
        return ($hi & ~$m) | ($v & $m);
    }

    public function flags(): int
    {
        $r = mt_rand(0, 3);
        return match ($r) {
            0 => 0,
            1 => ARITH,
            default => mt_rand(0, 0xFFF) & ARITH,
        };
    }

    public function family(string $name): void
    {
        $this->family = $name;
    }

    public function label(): string
    {
        return 'L' . $this->label++;
    }

    /** @return array{regs: list<int>, flags: int, xmm: list<int>, scratch: list<int>} */
    public function state(): array
    {
        $regs = [];
        for ($i = 0; $i < 16; $i++) {
            $regs[] = $this->rnd64();
        }
        $regs[4] = 0;
        $xmm = [];
        for ($i = 0; $i < 8; $i++) {
            $xmm[] = $this->rnd64();
        }
        $scratch = [];
        for ($i = 0; $i < 16; $i++) {
            $scratch[] = $this->rnd64();
        }
        return ['regs' => $regs, 'flags' => $this->flags(), 'xmm' => $xmm, 'scratch' => $scratch];
    }

    /** @param array<string, mixed> $st */
    public function add(string $insn, array $st, int $undef = 0): void
    {
        $this->cases[] = ['family' => $this->family, 'insn' => $insn, 'undef' => $undef] + $st;
    }

    public function regName(int $n, int $size): string
    {
        return match ($size) {
            8 => R64[$n],
            4 => R32[$n],
            2 => R16[$n],
            default => R8[$n],
        };
    }

    /** Random register index (not rsp); byte regs may be 16..19 (ah..bh). */
    public function pickReg(int $size, array $exclude = [], bool $allowHigh = true): int
    {
        while (true) {
            $n = $size === 1 && $allowHigh ? mt_rand(0, 19) : mt_rand(0, 15);
            if ($n === 4 || in_array($n, $exclude, true)) {
                continue;
            }
            return $n;
        }
    }

    /** Two byte registers that can be encoded together. */
    public function pickBytePair(array $exclude = []): array
    {
        while (true) {
            $a = $this->pickReg(1, $exclude);
            $b = $this->pickReg(1, $exclude);
            $hi = $a >= 16 || $b >= 16;
            $rex = ($a >= 4 && $a <= 15) || ($b >= 4 && $b <= 15);
            if ($hi && $rex) {
                continue;
            }
            return [$a, $b];
        }
    }

    /** Sets the low $size bytes of register $n (handles ah..bh). */
    public static function setRegVal(array &$regs, int $n, int $size, int $v, Gen $g): void
    {
        if ($n >= 16) {
            $b = $n - 16;
            $regs[$b] = ($regs[$b] & ~0xFF00) | (($v & 0xFF) << 8);
            return;
        }
        $regs[$n] = $g->regWith($v, $size);
    }

    /**
     * Memory operand inside scratch (mid = page boundary). Sets the address registers in $st.
     *
     * @return array{string, int} [operand text without size keyword, byte offset from mid]
     */
    public function mem(array &$st, int $size): array
    {
        $mid = 'scratch_mid';
        // Offsets favour unaligned and page-crossing positions.
        $choices = [-64, -32, -16, -8, -4, -3, -2, -1, 0, 1, 3, 5, 8, 16, 24, 40, 64 - $size];
        do {
            $off = $choices[mt_rand(0, count($choices) - 1)];
        } while ($off < -64 || $off + $size > 64);
        $form = mt_rand(0, 6);
        foreach ([3, 5, 12, 13] as $b) {
            $st['regs'][$b] = 'mid';
        }
        $sd = static fn (int $d): string => $d < 0 ? ' - ' . (-$d) : ' + ' . $d;
        switch ($form) {
            case 0:
                return ['[rbx' . $sd($off) . ']', $off];
            case 1:
                return ['[rbp' . $sd($off) . ']', $off];
            case 2:
                return ['[r12' . $sd($off) . ']', $off];
            case 3:
                return ['[r13' . $sd($off) . ']', $off];
            case 4:
                $scale = [1, 2, 4, 8][mt_rand(0, 3)];
                $k = mt_rand(-3, 3);
                $st['regs'][9] = $k;
                return ['[rbx + r9*' . $scale . $sd($off - $k * $scale) . ']', $off];
            case 5:
                return ["[rel $mid" . $sd($off) . ']', $off];
            default:
                $scale = [1, 2, 4, 8][mt_rand(0, 3)];
                $k = mt_rand(0, 3);
                $st['regs'][9] = $k;
                return ["[r9*$scale + $mid" . $sd($off - $k * $scale) . ']', $off];
        }
    }

    public function hex(int $v): string
    {
        return sprintf('0x%x', $v);
    }

    /** Immediate text for an operand size (NASM accepts the unsigned form). */
    public function immText(int $v): string
    {
        return $v < 0 ? (string) $v : sprintf('0x%x', $v);
    }
}

$seed = (int) ($argv[1] ?? 20261210);
$g = new Gen($seed);
$sizes = [1, 2, 4, 8];

// ---------------------------------------------------------------- mov family
$g->family('mov');
foreach ($sizes as $size) {
    for ($k = 0; $k < 30; $k++) {
        $st = $g->state();
        if ($size === 1) {
            [$d, $s] = $g->pickBytePair();
        } else {
            $d = $g->pickReg($size);
            $s = $g->pickReg($size);
        }
        Gen::setRegVal($st['regs'], $s, $size, $g->val($size), $g);
        $g->add('mov ' . $g->regName($d, $size) . ', ' . $g->regName($s, $size), $st);
        // register <- immediate
        $st = $g->state();
        $d = $g->pickReg($size);
        $imm = $g->val($size);
        $g->add('mov ' . $g->regName($d, $size) . ', ' . $g->immText($size === 8 ? $g->rnd64() : $imm), $st);
        // load / store
        $st = $g->state();
        [$m, $off] = $g->mem($st, $size);
        $d = $g->pickReg($size, ADDR_REGS, false);
        $g->add('mov ' . $g->regName($d, $size) . ', ' . SIZEKW[$size] . ' ' . $m, $st);
        $st = $g->state();
        [$m, $off] = $g->mem($st, $size);
        $s = $g->pickReg($size, ADDR_REGS, false);
        $g->add('mov ' . SIZEKW[$size] . ' ' . $m . ', ' . $g->regName($s, $size), $st);
        $st = $g->state();
        [$m, $off] = $g->mem($st, $size);
        $imm = $size === 8 ? ((mt_rand(0, 1) ? -1 : 1) * mt_rand(0, 0x7FFFFFFF)) : $g->val(min($size, 4));
        $g->add('mov ' . SIZEKW[$size] . ' ' . $m . ', ' . $g->immText($imm), $st);
    }
}
// High-byte and REX byte registers explicitly.
foreach (['ah', 'ch', 'dh', 'bh'] as $h) {
    foreach (['al', 'cl', 'dl', 'bl', 'ah', 'ch', 'dh', 'bh'] as $o) {
        $st = $g->state();
        $g->add("mov $h, $o", $st);
        $g->add("mov $o, $h", $g->state());
    }
    $g->add("mov $h, 0x" . dechex(mt_rand(0, 255)), $g->state());
}
foreach (['spl', 'bpl', 'sil', 'dil', 'r8b', 'r15b'] as $o) {
    $g->add("mov $o, al", $g->state());
    $g->add("mov al, $o", $g->state());
}
// movabs with 64-bit immediates
for ($k = 0; $k < 10; $k++) {
    $g->add('mov ' . R64[$g->pickReg(8)] . ', ' . $g->immText($g->rnd64()), $g->state());
}
// movzx / movsx / movsxd
foreach ([[1, 2], [1, 4], [1, 8], [2, 4], [2, 8]] as [$src, $dst]) {
    foreach (['movzx', 'movsx'] as $op) {
        for ($k = 0; $k < 12; $k++) {
            $st = $g->state();
            if ($k % 2 === 0) {
                if ($src === 1) {
                    [$d, $s] = $g->pickBytePair();
                    if ($d >= 16) {
                        $d -= 16; // destination is never a high-byte register
                        if ($s >= 4 && $s <= 15) {
                            continue;
                        }
                    }
                    if ($s >= 16 && ($dst === 8 || $d >= 8)) {
                        continue; // AH..BH cannot be encoded with a REX prefix
                    }
                } else {
                    $d = $g->pickReg($dst);
                    $s = $g->pickReg($src);
                }
                Gen::setRegVal($st['regs'], $s, $src, $g->val($src), $g);
                $g->add("$op " . $g->regName($d, $dst) . ', ' . $g->regName($s, $src), $st);
            } else {
                [$m] = $g->mem($st, $src);
                $d = $g->pickReg($dst, ADDR_REGS, false);
                $g->add("$op " . $g->regName($d, $dst) . ', ' . SIZEKW[$src] . ' ' . $m, $st);
            }
        }
    }
}
for ($k = 0; $k < 16; $k++) {
    $st = $g->state();
    if ($k % 2) {
        $s = $g->pickReg(4);
        $st['regs'][$s] = $g->regWith($g->val(4), 4);
        $g->add('movsxd ' . R64[$g->pickReg(8)] . ', ' . R32[$s], $st);
    } else {
        [$m] = $g->mem($st, 4);
        $g->add('movsxd ' . R64[$g->pickReg(8, ADDR_REGS)] . ', dword ' . $m, $st);
    }
}
// lea (64-bit, 32-bit, 16-bit destinations; all addressing forms, wrapping values)
for ($k = 0; $k < 60; $k++) {
    $st = $g->state();
    $size = [8, 8, 8, 4, 4, 2][mt_rand(0, 5)];
    $b = $g->pickReg(8);
    $i = $g->pickReg(8);
    $scale = [1, 2, 4, 8][mt_rand(0, 3)];
    $disp = [0, 1, -1, 8, -8, 0x7F, -0x80, 0x12345, -0x7FFFFFFF][mt_rand(0, 8)];
    $st['regs'][$b] = $g->val(8);
    $st['regs'][$i] = $g->val(8);
    $form = mt_rand(0, 3);
    $addr = match ($form) {
        0 => R64[$b] . " + $disp",
        1 => R64[$b] . ' + ' . R64[$i] . "*$scale + $disp",
        2 => R64[$i] . "*$scale + $disp",
        default => 'rel scratch_mid + ' . $disp,
    };
    $g->add('lea ' . $g->regName($g->pickReg($size), $size) . ", [$addr]", $st);
}

// ---------------------------------------------------------------- push / pop
$g->family('stack');
for ($k = 0; $k < 20; $k++) {
    $g->add('push ' . R64[$g->pickReg(8)], $g->state());
    $g->add('pop ' . R64[$g->pickReg(8)], $g->state());
    $g->add('push ' . R64[$g->pickReg(8)] . "\n    pop " . R64[$g->pickReg(8)], $g->state());
    $g->add('push ' . (mt_rand(0, 1) ? mt_rand(-128, 127) : mt_rand(-0x7FFFFFFF, 0x7FFFFFFF)), $g->state());
    $st = $g->state();
    [$m] = $g->mem($st, 8);
    $g->add('push qword ' . $m, $st);
    $st = $g->state();
    [$m] = $g->mem($st, 8);
    $g->add('pop qword ' . $m, $st);
}
$g->add("push ax\n    pop cx", $g->state());
$g->add("pushfq\n    pop rax", $g->state());
$st = $g->state();
$st['regs'][1] = (mt_rand(0, 0xFFF) & (ARITH | DF)) | 0x202; // never set TF/AC natively
$g->add("push rcx\n    popfq", $st);
$g->add("mov rbp, rsp\n    sub rsp, 24\n    leave", $g->state());

// ---------------------------------------------------------------- xchg / cmpxchg / xadd / misc
$g->family('xchg');
foreach ($sizes as $size) {
    for ($k = 0; $k < 12; $k++) {
        $st = $g->state();
        if ($size === 1) {
            [$a, $b] = $g->pickBytePair();
        } else {
            $a = $g->pickReg($size);
            $b = $g->pickReg($size);
        }
        $g->add('xchg ' . $g->regName($a, $size) . ', ' . $g->regName($b, $size), $st);
        $st = $g->state();
        [$m] = $g->mem($st, $size);
        $g->add('xchg ' . $g->regName($g->pickReg($size, ADDR_REGS, false), $size) . ', ' . SIZEKW[$size] . ' ' . $m, $st);
        foreach (['cmpxchg', 'xadd'] as $op) {
            // register and memory destinations, equal and different accumulator
            $st = $g->state();
            $src = $g->pickReg($size, [0, ...ADDR_REGS], false);
            if (mt_rand(0, 1)) {
                [$m, $off] = $g->mem($st, $size);
                if ($op === 'cmpxchg' && mt_rand(0, 1)) {
                    $st['eqoff'] = [$off, $size]; // make accumulator equal to memory
                }
                $g->add(($op === 'cmpxchg' && mt_rand(0, 1) ? 'lock ' : '') . "$op " . SIZEKW[$size] . " $m, " . $g->regName($src, $size), $st);
            } else {
                $dst = $g->pickReg($size, [0, 16], false);
                if (mt_rand(0, 1)) {
                    $st['regs'][0] = $st['regs'][$dst >= 16 ? $dst - 16 : $dst];
                }
                $g->add("$op " . $g->regName($dst, $size) . ', ' . $g->regName($src, $size), $st);
            }
        }
    }
}
$g->family('misc');
for ($k = 0; $k < 12; $k++) {
    $st = $g->state();
    $g->add('bswap ' . R64[$g->pickReg(8)], $st);
    $g->add('bswap ' . R32[$g->pickReg(4)], $g->state());
}
foreach (['cbw', 'cwde', 'cdqe', 'cwd', 'cdq', 'cqo'] as $op) {
    foreach ([0, 0x7F, 0x80, 0xFF, 0x7FFF, 0x8000, 0x7FFFFFFF, 0x80000000, -1, PHP_INT_MIN] as $v) {
        $st = $g->state();
        $st['regs'][0] = $g->regWith($v, 8);
        $g->add($op, $st);
    }
}
foreach (['clc', 'stc', 'cmc', 'cld', 'std', 'nop', 'pause', 'lfence', 'sfence', 'mfence'] as $op) {
    $g->add($op, $g->state());
    $g->add($op, $g->state());
}
$g->add("cld\n    nop dword [rax + rax*1 + 0]", $g->state());

// ---------------------------------------------------------------- ALU
$g->family('alu');
foreach (ALU as $op) {
    foreach ($sizes as $size) {
        for ($k = 0; $k < 14; $k++) {
            $undef = in_array($op, ['and', 'or', 'xor'], true) ? AF : 0;
            // r, r
            $st = $g->state();
            if ($size === 1) {
                [$a, $b] = $g->pickBytePair();
            } else {
                $a = $g->pickReg($size);
                $b = $g->pickReg($size);
            }
            Gen::setRegVal($st['regs'], $a, $size, $g->val($size), $g);
            Gen::setRegVal($st['regs'], $b, $size, $g->val($size), $g);
            $g->add("$op " . $g->regName($a, $size) . ', ' . $g->regName($b, $size), $st, $undef);
            // r, imm (imm8 and full)
            $st = $g->state();
            $a = $g->pickReg($size);
            Gen::setRegVal($st['regs'], $a, $size, $g->val($size), $g);
            $imm = $size === 1 ? mt_rand(0, 255) : (mt_rand(0, 1) ? mt_rand(-128, 127) : ($size === 2 ? mt_rand(0, 0xFFFF) : mt_rand(-0x80000000, 0x7FFFFFFF)));
            $g->add("$op " . $g->regName($a, $size) . ', ' . $imm, $st, $undef);
            // accumulator short form
            $st = $g->state();
            $st['regs'][0] = $g->regWith($g->val($size), $size);
            // Immediates outside the imm8 range make NASM pick the short accumulator encoding.
            $g->add("$op " . $g->regName(0, $size) . ', ' . ($size === 1 ? mt_rand(0, 255) : (mt_rand(0, 1) ? mt_rand(200, 30000) : mt_rand(-30000, -200))), $st, $undef);
            // r, m and m, r and m, imm
            $st = $g->state();
            [$m] = $g->mem($st, $size);
            $r = $g->pickReg($size, ADDR_REGS, false);
            Gen::setRegVal($st['regs'], $r, $size, $g->val($size), $g);
            $g->add("$op " . $g->regName($r, $size) . ', ' . SIZEKW[$size] . " $m", $st, $undef);
            $st = $g->state();
            [$m] = $g->mem($st, $size);
            $r = $g->pickReg($size, ADDR_REGS, false);
            Gen::setRegVal($st['regs'], $r, $size, $g->val($size), $g);
            $g->add("$op " . SIZEKW[$size] . " $m, " . $g->regName($r, $size), $st, $undef);
            $st = $g->state();
            [$m] = $g->mem($st, $size);
            $g->add("$op " . SIZEKW[$size] . " $m, " . (mt_rand(0, 1) ? mt_rand(-128, 127) : ($size === 1 ? mt_rand(0, 255) : mt_rand(-0x8000, 0x7FFF))), $st, $undef);
        }
    }
}
foreach ($sizes as $size) {
    for ($k = 0; $k < 16; $k++) {
        $st = $g->state();
        if ($size === 1) {
            [$a, $b] = $g->pickBytePair();
        } else {
            $a = $g->pickReg($size);
            $b = $g->pickReg($size);
        }
        Gen::setRegVal($st['regs'], $a, $size, $g->val($size), $g);
        Gen::setRegVal($st['regs'], $b, $size, $g->val($size), $g);
        $g->add('test ' . $g->regName($a, $size) . ', ' . $g->regName($b, $size), $st, AF);
        $st = $g->state();
        $a = $g->pickReg($size);
        Gen::setRegVal($st['regs'], $a, $size, $g->val($size), $g);
        $g->add('test ' . $g->regName($a, $size) . ', ' . $g->immText($g->val(min($size, 4)) & 0x7FFFFFFF), $st, AF);
        $st = $g->state();
        [$m] = $g->mem($st, $size);
        $g->add('test ' . SIZEKW[$size] . " $m, " . $g->regName($g->pickReg($size, ADDR_REGS, false), $size), $st, AF);
        $st = $g->state();
        [$m] = $g->mem($st, $size);
        $g->add('test ' . SIZEKW[$size] . " $m, " . mt_rand(0, $size === 1 ? 255 : 0x7FFF), $st, AF);
    }
}

// ---------------------------------------------------------------- unary
$g->family('unary');
foreach (['inc', 'dec', 'neg', 'not'] as $op) {
    foreach ($sizes as $size) {
        foreach ($g->edges($size) as $v) {
            $st = $g->state();
            $a = $g->pickReg($size);
            Gen::setRegVal($st['regs'], $a, $size, $v, $g);
            $g->add("$op " . $g->regName($a, $size), $st);
        }
        for ($k = 0; $k < 6; $k++) {
            $st = $g->state();
            [$m] = $g->mem($st, $size);
            $g->add("$op " . SIZEKW[$size] . " $m", $st);
        }
    }
}

// ---------------------------------------------------------------- mul / div
$g->family('muldiv');
foreach ($sizes as $size) {
    $bits = $size * 8;
    foreach (['mul', 'imul'] as $op) {
        for ($k = 0; $k < 30; $k++) {
            $st = $g->state();
            $st['regs'][0] = $g->regWith($g->val($size), $size);
            if ($k % 3 === 2) {
                [$m] = $g->mem($st, $size);
                $g->add("$op " . SIZEKW[$size] . " $m", $st, SF | ZF | AF | PF);
            } else {
                $r = $g->pickReg($size, [], false);
                Gen::setRegVal($st['regs'], $r, $size, $g->val($size), $g);
                $g->add("$op " . $g->regName($r, $size), $st, SF | ZF | AF | PF);
            }
        }
    }
    foreach (['div', 'idiv'] as $op) {
        for ($k = 0; $k < 40; $k++) {
            $st = $g->state();
            // Divisor: non-zero; dividend chosen so the quotient fits (no #DE).
            do {
                $d = $g->val($size);
            } while ($d === 0);
            $m = Gen::mask($size);
            $dsigned = $size === 8 ? $d : (($d << (64 - $bits)) >> (64 - $bits));
            $lo = $g->val($size);
            if ($op === 'div') {
                // high part < divisor (unsigned)
                $hiMax = $d;
                if ($size === 8) {
                    $hi = mt_rand(0, 3) === 0 ? 0 : (($g->rnd64() & PHP_INT_MAX) % ($d === PHP_INT_MIN || $d < 0 ? PHP_INT_MAX : $d));
                } else {
                    $hi = mt_rand(0, 3) === 0 ? 0 : mt_rand(0, max(0, min($hiMax - 1, 0x7FFFFFFF)));
                }
            } else {
                $loS = $size === 8 ? $lo : (($lo << (64 - $bits)) >> (64 - $bits));
                if (mt_rand(0, 2) > 0 || abs($dsigned) < 4) {
                    $hi = $loS < 0 ? $m : 0; // sign extension of the low half
                    if ($dsigned === -1 && $loS === ($size === 8 ? PHP_INT_MIN : -(1 << ($bits - 1)))) {
                        $dsigned = 1;
                        $d = 1;
                    }
                } else {
                    $absd = $dsigned === PHP_INT_MIN ? PHP_INT_MAX : abs($dsigned);
                    $lim = max(1, intdiv($absd, 2) - 1);
                    $h = mt_rand(0, min($lim, 0x7FFFFFFF) - 1);
                    $hi = mt_rand(0, 1) ? $h : ((-$h - 1) & $m);
                    if ($size !== 8 && $hi !== 0 && $hi !== $m) {
                        // keep the dividend within range for narrow widths: fall back to sign extension
                        $hi = $loS < 0 ? $m : 0;
                    }
                }
            }
            if ($size === 1) {
                $st['regs'][0] = $g->regWith((($hi & 0xFF) << 8) | ($lo & 0xFF), 2);
            } else {
                $st['regs'][0] = $g->regWith($lo, $size);
                $st['regs'][2] = $g->regWith($hi & $m, $size);
            }
            if ($k % 4 === 3) {
                [$mm, $off] = $g->mem($st, $size);
                $st['memval'] = [$off, $size, $d];
                $g->add("$op " . SIZEKW[$size] . " $mm", $st, ARITH);
            } else {
                $r = $g->pickReg($size, [0, 2], false);
                Gen::setRegVal($st['regs'], $r, $size, $d, $g);
                $g->add("$op " . $g->regName($r, $size), $st, ARITH);
            }
        }
    }
    if ($size >= 2) {
        for ($k = 0; $k < 25; $k++) {
            $st = $g->state();
            $a = $g->pickReg($size);
            $b = $g->pickReg($size);
            Gen::setRegVal($st['regs'], $a, $size, $g->val($size), $g);
            Gen::setRegVal($st['regs'], $b, $size, $g->val($size), $g);
            $g->add('imul ' . $g->regName($a, $size) . ', ' . $g->regName($b, $size), $st, SF | ZF | AF | PF);
            $st = $g->state();
            $b = $g->pickReg($size);
            Gen::setRegVal($st['regs'], $b, $size, $g->val($size), $g);
            $imm = mt_rand(0, 1) ? mt_rand(-128, 127) : ($size === 2 ? mt_rand(-0x8000, 0x7FFF) : mt_rand(-0x80000000, 0x7FFFFFFF));
            $g->add('imul ' . $g->regName($g->pickReg($size), $size) . ', ' . $g->regName($b, $size) . ", $imm", $st, SF | ZF | AF | PF);
            $st = $g->state();
            [$m] = $g->mem($st, $size);
            $g->add('imul ' . $g->regName($g->pickReg($size, ADDR_REGS, false), $size) . ', ' . SIZEKW[$size] . " $m", $st, SF | ZF | AF | PF);
            $st = $g->state();
            [$m] = $g->mem($st, $size);
            $g->add('imul ' . $g->regName($g->pickReg($size, ADDR_REGS, false), $size) . ', ' . SIZEKW[$size] . " $m, " . mt_rand(-200, 200), $st, SF | ZF | AF | PF);
        }
    }
}

// ---------------------------------------------------------------- shifts / rotates
$g->family('shift');
foreach (['shl', 'shr', 'sar', 'rol', 'ror', 'rcl', 'rcr'] as $op) {
    foreach ($sizes as $size) {
        $bits = $size * 8;
        $counts = [0, 1, 2, 3, 7, 8, 9, 15, 16, 17, 31, 32, 33, 63, 64, 65, 255];
        foreach ($counts as $ci => $count) {
            $masked = $count & ($size === 8 ? 63 : 31);
            $undef = 0;
            if ($masked !== 0) {
                if (in_array($op, ['shl', 'shr', 'sar'], true)) {
                    $undef = AF | ($masked !== 1 ? OF : 0) | ($masked >= $bits ? CF : 0);
                } else {
                    $undef = $masked !== 1 ? OF : 0;
                }
            }
            foreach (['imm', 'cl', 'one'] as $form) {
                if ($form === 'one' && $count !== 1) {
                    continue;
                }
                $st = $g->state();
                $mform = mt_rand(0, 3) === 0;
                if ($mform) {
                    [$m] = $g->mem($st, $size);
                    $dst = SIZEKW[$size] . " $m";
                } else {
                    $r = $g->pickReg($size, [1, 17]);
                    Gen::setRegVal($st['regs'], $r, $size, $g->val($size), $g);
                    $dst = $g->regName($r, $size);
                }
                if ($form === 'cl') {
                    $st['regs'][1] = ($st['regs'][1] & ~0xFF) | ($count & 0xFF);
                    $g->add("$op $dst, cl", $st, $undef);
                } elseif ($form === 'one') {
                    $g->add("$op $dst, 1", $st, $undef);
                } else {
                    $g->add("$op $dst, " . ($count & 0xFF), $st, $undef);
                }
            }
        }
    }
}
foreach (['shld', 'shrd'] as $op) {
    foreach ([2, 4, 8] as $size) {
        foreach ([0, 1, 2, 5, 8, 15, 16, 31, 32, 63] as $count) {
            $masked = $count & ($size === 8 ? 63 : 31);
            if ($masked > $size * 8) {
                continue;
            }
            $undef = $masked === 0 ? 0 : (AF | ($masked !== 1 ? OF : 0));
            $st = $g->state();
            $a = $g->pickReg($size, [1]);
            $b = $g->pickReg($size, [1]);
            $g->add("$op " . $g->regName($a, $size) . ', ' . $g->regName($b, $size) . ", $count", $st, $undef);
            $st = $g->state();
            $st['regs'][1] = ($st['regs'][1] & ~0xFF) | $count;
            $g->add("$op " . $g->regName($a, $size) . ', ' . $g->regName($b, $size) . ', cl', $st, $undef);
        }
    }
}

// ---------------------------------------------------------------- bit operations
$g->family('bit');
foreach (['bt', 'bts', 'btr', 'btc'] as $op) {
    foreach ([2, 4, 8] as $size) {
        $bits = $size * 8;
        for ($k = 0; $k < 16; $k++) {
            $undef = OF | SF | AF | PF;
            $st = $g->state();
            $r = $g->pickReg($size);
            $g->add("$op " . $g->regName($r, $size) . ', ' . mt_rand(0, 255), $st, $undef);
            $st = $g->state();
            $r = $g->pickReg($size);
            $o = $g->pickReg($size);
            Gen::setRegVal($st['regs'], $o, $size, mt_rand(0, 300), $g);
            $g->add("$op " . $g->regName($r, $size) . ', ' . $g->regName($o, $size), $st, $undef);
            $st = $g->state();
            [$m] = $g->mem($st, $size);
            $g->add("$op " . SIZEKW[$size] . " $m, " . mt_rand(0, 255), $st, $undef);
            // Register bit offset on memory: may address outside the operand (stays inside scratch).
            $st = $g->state();
            foreach ([3, 5, 12, 13] as $b) {
                $st['regs'][$b] = 'mid';
            }
            $o = $g->pickReg($size, ADDR_REGS, false);
            $off = mt_rand(-200, 200) & ~0; // bit offset; byte offset within +-25
            Gen::setRegVal($st['regs'], $o, $size, $off & Gen::mask($size), $g);
            $base = ['rbx', 'rbp', 'r12', 'r13'][mt_rand(0, 3)];
            $g->add("$op " . SIZEKW[$size] . " [$base - 8], " . $g->regName($o, $size), $st, $undef);
        }
    }
}
foreach (['bsf', 'bsr', 'tzcnt', 'lzcnt'] as $op) {
    foreach ([2, 4, 8] as $size) {
        $vals = array_merge([0, 1, 2, 0x80, 0x8000, Gen::mask($size)], array_map(fn () => $g->val($size), range(1, 10)));
        foreach ($vals as $k => $v) {
            $undef = in_array($op, ['bsf', 'bsr'], true) ? CF | OF | SF | AF | PF : OF | SF | AF | PF;
            $st = $g->state();
            if ($k % 4 === 3) {
                [$m, $off] = $g->mem($st, $size);
                $st['memval'] = [$off, $size, $v];
                $g->add("$op " . $g->regName($g->pickReg($size, ADDR_REGS, false), $size) . ', ' . SIZEKW[$size] . " $m", $st, $undef);
            } else {
                $s = $g->pickReg($size);
                Gen::setRegVal($st['regs'], $s, $size, $v, $g);
                $g->add("$op " . $g->regName($g->pickReg($size), $size) . ', ' . $g->regName($s, $size), $st, $undef);
            }
        }
    }
}

// ---------------------------------------------------------------- condition codes
$g->family('cond');
$pre = ['cmp', 'test', 'add', 'sub', 'and', 'inc', 'dec', 'popf'];
foreach (CC as $cc) {
    foreach ($pre as $p) {
        foreach ([1, 4, 8] as $size) {
            for ($k = 0; $k < 4; $k++) {
                $st = $g->state();
                $a = $g->pickReg($size, [15, 14, 16, 17, 18, 19, 30], false);
                $b = $g->pickReg($size, [15, 14, 16, 17, 18, 19], false);
                $edges = $g->edges($size);
                $va = $edges[mt_rand(0, count($edges) - 1)];
                $vb = mt_rand(0, 3) === 0 ? $va : $edges[mt_rand(0, count($edges) - 1)];
                Gen::setRegVal($st['regs'], $a, $size, $va, $g);
                Gen::setRegVal($st['regs'], $b, $size, $vb, $g);
                $ra = $g->regName($a, $size);
                $rb = $g->regName($b, $size);
                $first = match ($p) {
                    'inc', 'dec' => "$p $ra",
                    'popf' => 'nop',
                    default => "$p $ra, $rb",
                };
                $undef = $p === 'test' || $p === 'and' ? AF : 0;
                $form = $k % 4;
                if ($form === 0 || $form === 3) {
                    $t = $g->label();
                    $d = $g->label();
                    $near = $form === 3 ? 'near ' : 'short ';
                    $g->add("$first\n    j$cc $near$t\n    mov r15, 0x1111\n    jmp $d\n$t:\n    mov r15, 0x2222\n$d:", $st, $undef);
                } elseif ($form === 1) {
                    $g->add("$first\n    set$cc r14b\n    set$cc byte [rel scratch_mid + 3]", $st, $undef);
                } else {
                    $sz = [2, 4, 8][mt_rand(0, 2)];
                    $g->add("$first\n    cmov$cc " . $g->regName(15, $sz) . ', ' . $g->regName(14, $sz) . "\n    cmov$cc " . $g->regName(13, $sz) . ', ' . SIZEKW[$sz] . ' [rel scratch_mid - 4]', $st, $undef);
                }
            }
        }
    }
}

// ---------------------------------------------------------------- string operations
$g->family('string');
$strOps = [['movsb', 1], ['movsw', 2], ['movsd', 4], ['movsq', 8], ['stosb', 1], ['stosd', 4], ['stosq', 8], ['lodsb', 1], ['lodsq', 8], ['scasb', 1], ['cmpsb', 1], ['cmpsq', 8]];
foreach ($strOps as [$op, $size]) {
    foreach (['', 'rep ', 'repne '] as $rep) {
        if ($rep === 'repne ' && !in_array(substr($op, 0, 4), ['scas', 'cmps'], true)) {
            continue;
        }
        if ($rep === 'rep ' && in_array(substr($op, 0, 4), ['scas', 'cmps'], true)) {
            $rep = 'repe ';
        }
        foreach ([false, true] as $df) {
            for ($k = 0; $k < 8; $k++) {
                $st = $g->state();
                $count = $rep === '' ? 0 : [0, 1, 2, 3, 5, 8, 13][mt_rand(0, 6)];
                $span = max(1, $count) * $size;
                // rsi/rdi inside scratch; allow overlap for movs.
                $srcOff = mt_rand(-64, 64 - $span);
                $dstOff = mt_rand(0, 2) === 0 ? $srcOff + mt_rand(-8, 8) : mt_rand(-64, 64 - $span);
                $dstOff = max(-64, min(64 - $span, $dstOff));
                if ($df) {
                    $srcOff += $span - $size;
                    $dstOff += $span - $size;
                }
                $st['regs'][6] = ['mid', $srcOff];
                $st['regs'][7] = ['mid', $dstOff];
                $st['regs'][1] = $count;
                if (in_array($op, ['scasb', 'cmpsb'], true)) {
                    // make matches likely
                    $st['regs'][0] = ($st['regs'][0] & ~0xFF) | ($st['scratch'][mt_rand(0, 15)] & 0xFF);
                    if (mt_rand(0, 1)) {
                        $st['scratchfill'] = $st['regs'][0] & 0xFF;
                    }
                }
                $st['flags'] = ($st['flags'] & ~DF) | ($df ? DF : 0);
                $g->add($rep . $op, $st);
            }
        }
    }
}

// ---------------------------------------------------------------- SSE2
$g->family('sse');
$doubles = [0.0, -0.0, 1.0, -1.0, 1.5, 2.5, -2.5, 3.7, 1e300, -1e-300, 5e-324, INF, -INF, NAN, 9.2233720368547758E18, -9.2233720368547758E18, 2147483647.0, 2147483648.0, -2147483648.5, 0.1, 123456.789, -0.5, 0.49999999999999994];
$dbits = static fn (float $f): int => unpack('q', pack('e', $f))[1];
$pickD = static fn () => $dbits($doubles[mt_rand(0, count($doubles) - 1)]);
$x = static fn (int $n): string => "xmm$n";
for ($k = 0; $k < 12; $k++) {
    foreach (['movdqu', 'movdqa', 'movups', 'movaps'] as $op) {
        $st = $g->state();
        $g->add("$op xmm" . mt_rand(0, 3) . ', xmm' . mt_rand(0, 3), $st);
        $st = $g->state();
        [$m, $off] = $g->mem($st, 16);
        $aligned = str_contains($op, 'a');
        if ($aligned) {
            $m = '[rbx - ' . (16 * mt_rand(0, 4)) . ']';
            foreach ([3] as $b) {
                $st['regs'][$b] = 'mid';
            }
        }
        $g->add("$op xmm" . mt_rand(0, 3) . ", $m", $st);
        $st = $g->state();
        [$m] = $g->mem($st, 16);
        if ($aligned) {
            $m = '[rbx - ' . (16 * mt_rand(0, 4)) . ']';
            $st['regs'][3] = 'mid';
        }
        $g->add("$op $m, xmm" . mt_rand(0, 3), $st);
    }
    $st = $g->state();
    [$m] = $g->mem($st, 8);
    $g->add('movq xmm' . mt_rand(0, 3) . ", $m", $st);
    $st = $g->state();
    [$m] = $g->mem($st, 8);
    $g->add("movq $m, xmm" . mt_rand(0, 3), $st);
    $g->add('movq xmm' . mt_rand(0, 3) . ', xmm' . mt_rand(0, 3), $g->state());
    $g->add('movq xmm' . mt_rand(0, 3) . ', ' . R64[$g->pickReg(8)], $g->state());
    $g->add('movq ' . R64[$g->pickReg(8)] . ', xmm' . mt_rand(0, 3), $g->state());
    $g->add('movd xmm' . mt_rand(0, 3) . ', ' . R32[$g->pickReg(4)], $g->state());
    $g->add('movd ' . R32[$g->pickReg(4)] . ', xmm' . mt_rand(0, 3), $g->state());
    $st = $g->state();
    [$m] = $g->mem($st, 4);
    $g->add('movd xmm' . mt_rand(0, 3) . ", $m", $st);
    $st = $g->state();
    [$m] = $g->mem($st, 4);
    $g->add("movd $m, xmm" . mt_rand(0, 3), $st);
    foreach (['pxor', 'pand', 'por', 'pandn', 'pcmpeqb', 'pcmpeqd', 'pcmpgtb', 'punpcklbw', 'punpcklwd', 'punpcklqdq', 'psubb', 'paddb', 'pminub', 'xorpd', 'xorps'] as $op) {
        $st = $g->state();
        if ($op === 'pcmpeqb' || $op === 'pcmpeqd') {
            // force some equal lanes
            $st['xmm'][2] = $st['xmm'][0] ^ (mt_rand(0, 1) ? 0 : 0xFF00FF);
        }
        $g->add("$op xmm" . mt_rand(0, 1) . ', xmm' . mt_rand(0, 3), $st);
        $st = $g->state();
        $st['regs'][3] = 'mid';
        $g->add("$op xmm" . mt_rand(0, 3) . ', [rbx - ' . (16 * mt_rand(0, 4)) . ']', $st);
    }
    $st = $g->state();
    $g->add('pmovmskb ' . R32[$g->pickReg(4)] . ', xmm' . mt_rand(0, 3), $st);
    $g->add('pshufd xmm' . mt_rand(0, 3) . ', xmm' . mt_rand(0, 3) . ', ' . mt_rand(0, 255), $g->state());
    foreach (['addsd', 'subsd', 'mulsd', 'divsd', 'sqrtsd', 'ucomisd', 'comisd'] as $op) {
        $st = $g->state();
        for ($n = 0; $n < 4; $n++) {
            $st['xmm'][$n * 2] = $pickD();
        }
        $g->add("$op xmm" . mt_rand(0, 3) . ', xmm' . mt_rand(0, 3), $st);
        $st = $g->state();
        for ($n = 0; $n < 4; $n++) {
            $st['xmm'][$n * 2] = $pickD();
        }
        [$m, $off] = $g->mem($st, 8);
        $st['memval'] = [$off, 8, $pickD()];
        $g->add("$op xmm" . mt_rand(0, 3) . ", qword $m", $st);
    }
    $st = $g->state();
    $g->add('movsd xmm' . mt_rand(0, 3) . ', xmm' . mt_rand(0, 3), $st);
    $st = $g->state();
    [$m] = $g->mem($st, 8);
    $g->add('movsd xmm' . mt_rand(0, 3) . ", qword $m", $st);
    $st = $g->state();
    [$m] = $g->mem($st, 8);
    $g->add("movsd qword $m, xmm" . mt_rand(0, 3), $st);
    foreach ([4, 8] as $size) {
        $st = $g->state();
        $r = $g->pickReg($size);
        Gen::setRegVal($st['regs'], $r, $size, $g->val($size), $g);
        $g->add('cvtsi2sd xmm' . mt_rand(0, 3) . ', ' . $g->regName($r, $size), $st);
        foreach (['cvttsd2si', 'cvtsd2si'] as $op) {
            $st = $g->state();
            for ($n = 0; $n < 4; $n++) {
                $st['xmm'][$n * 2] = $pickD();
            }
            $g->add("$op " . $g->regName($g->pickReg($size), $size) . ', xmm' . mt_rand(0, 3), $st);
        }
    }
}

// ---------------------------------------------------------------- regression cases
$g->family('regression');
foreach (require __DIR__ . '/../regression/cases.php' as $rc) {
    $st = $g->state();
    foreach ($rc['regs'] ?? [] as $n => $v) {
        $st['regs'][$n] = $v;
    }
    foreach ($rc['xmm'] ?? [] as $n => $v) {
        $st['xmm'][$n] = $v;
    }
    if (isset($rc['flags'])) {
        $st['flags'] = $rc['flags'];
    }
    $g->add($rc['insn'], $st, $rc['undef'] ?? 0);
}

// ---------------------------------------------------------------- write the programs
$dir = __DIR__ . '/build';
if (!is_dir($dir)) {
    mkdir($dir, 0o777, true);
}
$byFamily = [];
foreach ($g->cases as $c) {
    $byFamily[$c['family']][] = $c;
}
$reg = static function (mixed $v): string {
    if ($v === 'mid') {
        return 'scratch_mid';
    }
    if (is_array($v)) {
        return 'scratch_mid + (' . $v[1] . ')';
    }
    return sprintf('0x%x', $v);
};
foreach ($byFamily as $fam => $cases) {
    $code = '';
    $data = '';
    $manifest = [];
    foreach ($cases as $k => $c) {
        // Patch scratch for cases that need specific memory contents.
        $scratchBytes = pack('P*', ...$c['scratch']);
        if (isset($c['scratchfill'])) {
            $pos = mt_rand(0, 127);
            $scratchBytes[$pos] = chr($c['scratchfill']);
        }
        if (isset($c['memval'])) {
            [$off, $size, $v] = $c['memval'];
            $scratchBytes = substr_replace($scratchBytes, substr(pack('P', $v), 0, $size), 64 + $off, $size);
        }
        if (isset($c['eqoff'])) {
            [$off, $size] = $c['eqoff'];
            $mv = unpack('P', substr($scratchBytes, 64 + $off, $size) . str_repeat("\0", 8 - $size))[1];
            $c['regs'][0] = ($c['regs'][0] & ~Gen::mask($size)) | $mv;
            if ($size === 8) {
                $c['regs'][0] = $mv;
            }
        }
        $regs = [];
        foreach ($c['regs'] as $n => $v) {
            $regs[] = $n === 4 ? '0' : $reg($v);
        }
        $flags = ($c['flags'] & (ARITH | DF)) | 0x202;
        $data .= "rec$k:\n    dq " . implode(', ', $regs) . "\n    dq " . sprintf('0x%x', $flags)
            . "\n    dq " . implode(', ', array_map(static fn (int $q): string => sprintf('0x%x', $q), $c['xmm']))
            . "\n    db " . implode(',', array_map('ord', str_split($scratchBytes))) . "\n";
        $next = $k + 1 < count($cases) ? 'c' . ($k + 1) : 'finish';
        $code .= "c$k:\n    mov qword [rel recptr], rec$k\n    mov qword [rel retptr], c{$k}_run\n    mov qword [rel nextptr], $next\n    jmp load_state\nc{$k}_run:\n    "
            . $c['insn'] . "\n    jmp dump_state\n";
        $manifest[] = [
            'insn' => $c['insn'],
            'undef' => $c['undef'],
            'regs' => array_map(static fn (mixed $v): string => is_int($v) ? sprintf('%016x', $v) : 'scratch', $c['regs']),
            'flags' => $flags,
        ];
    }
    $asm = <<<ASM
        bits 64
        default rel
        section .bss
        alignb 4096
        stack_area: resb 4096
        stack_top: resb 4096
        alignb 4096
        pad: resb 4096 - 64
        scratch: resb 64
        scratch_mid: resb 64
        resb 4096
        dump: resb 392
        recptr: resq 1
        retptr: resq 1
        nextptr: resq 1
        section .data
        align 8
        $data
        section .text
        global _start
        _start:
            jmp c0
        load_state:
            mov rsp, stack_top
            mov rax, [rel recptr]

        ASM;
    for ($q = 0; $q < 16; $q++) {
        $asm .= "    mov rcx, [rax + " . (200 + $q * 8) . "]\n    mov [rel scratch + " . ($q * 8) . "], rcx\n";
    }
    for ($q = 0; $q < 8; $q++) {
        $asm .= "    mov qword [rel stack_top - 48 + " . ($q * 8) . "], 0\n";
    }
    for ($q = 0; $q < 4; $q++) {
        $asm .= "    movdqu xmm$q, [rax + " . (136 + $q * 16) . "]\n";
    }
    $asm .= "    push qword [rax + 128]\n    popfq\n";
    foreach ([1, 2, 3, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15] as $n) {
        $asm .= '    mov ' . R64[$n] . ', [rax + ' . ($n * 8) . "]\n";
    }
    $asm .= "    mov rax, [rax]\n    jmp [rel retptr]\ndump_state:\n";
    for ($n = 0; $n < 16; $n++) {
        $asm .= '    mov [rel dump + ' . ($n * 8) . '], ' . R64[$n] . "\n";
    }
    for ($q = 0; $q < 16; $q++) {
        $asm .= "    mov rax, [rel scratch + " . ($q * 8) . "]\n    mov [rel dump + " . (200 + $q * 8) . "], rax\n";
    }
    for ($q = 0; $q < 8; $q++) {
        $asm .= "    mov rax, [rel stack_top - 48 + " . ($q * 8) . "]\n    mov [rel dump + " . (328 + $q * 8) . "], rax\n";
    }
    for ($q = 0; $q < 4; $q++) {
        $asm .= "    movdqu [rel dump + " . (136 + $q * 16) . "], xmm$q\n";
    }
    $asm .= <<<ASM
            mov rsp, stack_top
            pushfq
            pop qword [rel dump + 128]
            mov eax, 1
            mov edi, 1
            lea rsi, [rel dump]
            mov edx, 392
            syscall
            jmp [rel nextptr]
        finish:
            mov eax, 231
            xor edi, edi
            syscall
        section .text

        ASM;
    file_put_contents("$dir/$fam.asm", $asm . $code);
    file_put_contents("$dir/$fam.json", json_encode($manifest));
    printf("%-8s %5d cases\n", $fam, count($cases));
}
printf("total    %5d cases (seed %d)\n", count($g->cases), $seed);
