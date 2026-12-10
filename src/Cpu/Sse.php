<?php

declare(strict_types=1);

namespace WpasmPhp\Cpu;

/** SSE/SSE2 sub-operation ids (Op::I_X of an Op::SSE instruction). */
final class Sse
{
    public const MOVDQU_LOAD = 0;   // xmm <- xmm/m128 (movdqu/movdqa/movups/movaps/movupd/movapd)
    public const MOVDQU_STORE = 1;  // xmm/m128 <- xmm
    public const MOVQ_LOAD = 2;     // F3 0F7E: xmm <- xmm/m64, upper zeroed
    public const MOVQ_STORE = 3;    // 66 0FD6: xmm/m64 <- xmm low
    public const MOVD_TO_XMM = 4;   // 66 0F6E: xmm <- r/m32 or r/m64 (REX.W), upper zeroed
    public const MOVD_FROM_XMM = 5; // 66 0F7E: r/m32 or r/m64 <- xmm low
    public const MOVSD_LOAD = 6;    // F2 0F10
    public const MOVSD_STORE = 7;   // F2 0F11
    public const PXOR = 8;
    public const PAND = 9;
    public const POR = 10;
    public const PANDN = 11;
    public const PCMPEQB = 12;
    public const PMOVMSKB = 13;
    public const PUNPCKLBW = 14;
    public const PUNPCKLWD = 15;
    public const PUNPCKLQDQ = 16;
    public const PSHUFD = 17;
    public const ADDSD = 18;
    public const MULSD = 19;
    public const SUBSD = 20;
    public const DIVSD = 21;
    public const SQRTSD = 22;
    public const UCOMISD = 23;      // also comisd (no QNaN distinction needed)
    public const CVTSI2SD = 24;
    public const CVTTSD2SI = 25;
    public const CVTSD2SI = 26;
    public const PCMPEQD = 27;
    public const PSUBB = 28;
    public const PMINUB = 29;
    public const PCMPGTB = 30;
    public const PADDB = 31;
}
