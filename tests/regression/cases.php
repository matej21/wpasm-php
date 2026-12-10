<?php

declare(strict_types=1);

// Fixed differential cases for emulator bugs found so far. tests/diff/gen.php always emits them
// as the "regression" family; inputs not listed here are random. Keys: insn, regs (index =>
// value), xmm (qword index => value), flags, undef (flags not compared).
$d = static fn (float $f): int => unpack('q', pack('e', $f))[1];

$cases = [
    // bsf/bsr with a zero source leave the destination untouched, without 32-bit zero-extension.
    ['insn' => 'bsf r15d, ebp', 'regs' => [5 => 0x2f469d2800000000, 15 => 0x0d07f4006586a58a], 'undef' => 0x895],
    ['insn' => 'bsr eax, ebp', 'regs' => [5 => -0x3b75c27400000000, 0 => -0x68734b5b8a8a14c1], 'undef' => 0x895],
    ['insn' => 'bsf rcx, rdx', 'regs' => [2 => 0, 1 => -1], 'undef' => 0x895],
    // shld/shrd with a masked count of 0 still zero-extend a 32-bit register destination.
    ['insn' => 'shld ebx, r13d, 0', 'regs' => [3 => 0x092024f0ace92d94]],
    ['insn' => 'shld r13d, edx, 32', 'regs' => [13 => -0x0639008799e643ee]],
    ['insn' => 'shrd r11d, edx, 0', 'regs' => [11 => 0x7fc7a40301d9a54e]],
    ['insn' => 'shld ebx, r13d, cl', 'regs' => [1 => 0x100, 3 => -0x58ca56eae1e6a2b6]],
    // Inlined address arithmetic wraps at 64 bits when base + disp overflows PHP's int.
    ['insn' => 'mov rax, [rbx + rcx + 8]', 'regs' => [3 => ['mid', 0x7ffffffffffffff0], 1 => -0x7ffffffffffffff0]],
    ['insn' => 'mov [rbx + rcx + 8], rdx', 'regs' => [3 => ['mid', 0x7ffffffffffffff0], 1 => -0x7ffffffffffffff0]],
    ['insn' => 'movzx eax, byte [rbx + rcx*2 + 3]', 'regs' => [3 => ['mid', 0x7ffffffffffffff0], 1 => -0x3ffffffffffffff8]],
];
// cvtsd2si rounds half to even and must not pre-round values just below .5.
foreach ([0.49999999999999994, 0.5, -0.5, 1.5, 2.5, -2.5, 3.5, -1.4999999999999998, 4503599627370495.5] as $f) {
    $cases[] = ['insn' => 'cvtsd2si r15d, xmm1', 'xmm' => [2 => $d($f)]];
    $cases[] = ['insn' => 'cvtsd2si r15, xmm1', 'xmm' => [2 => $d($f)]];
}

return $cases;
