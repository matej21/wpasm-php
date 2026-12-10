<?php

declare(strict_types=1);

namespace WpasmPhp\Cpu;

/**
 * Fixed-width integer helpers. PHP ints are signed 64-bit and overflow to float on + - *,
 * so 64-bit guest arithmetic goes through these when the fast path overflows.
 */
final class Arith
{
    public const MASK = [1 => 0xFF, 2 => 0xFFFF, 4 => 0xFFFFFFFF, 8 => -1];

    /** Wrapping 64-bit addition. */
    public static function add64(int $a, int $b): int
    {
        $s = $a + $b;
        if (is_int($s)) {
            return $s;
        }
        $lo = ($a & 0xFFFFFFFF) + ($b & 0xFFFFFFFF);
        $hi = ($a >> 32) + ($b >> 32) + ($lo >> 32);
        return ($hi << 32) | ($lo & 0xFFFFFFFF);
    }

    /** Wrapping 64-bit subtraction. */
    public static function sub64(int $a, int $b): int
    {
        $s = $a - $b;
        if (is_int($s)) {
            return $s;
        }
        $lo = ($a & 0xFFFFFFFF) - ($b & 0xFFFFFFFF);
        $hi = ($a >> 32) - ($b >> 32) + ($lo >> 32);
        return ($hi << 32) | ($lo & 0xFFFFFFFF);
    }

    /** Unsigned less-than on 64-bit values. */
    public static function ult(int $a, int $b): bool
    {
        return ($a ^ PHP_INT_MIN) < ($b ^ PHP_INT_MIN);
    }

    /** Logical right shift, 0 <= $n <= 63. */
    public static function shr(int $v, int $n): int
    {
        if ($n === 0) {
            return $v;
        }
        return ($v >> $n) & (PHP_INT_MAX >> ($n - 1));
    }

    /** Sign-extends the low $bits bits of $v. */
    public static function sext(int $v, int $bits): int
    {
        if ($bits >= 64) {
            return $v;
        }
        $s = 64 - $bits;
        return ($v << $s) >> $s;
    }

    /** Low 64 bits of a 64x64 multiply (same for signed and unsigned operands). */
    public static function mullo64(int $a, int $b): int
    {
        $al = $a & 0xFFFFFFFF;
        $ah = ($a >> 32) & 0xFFFFFFFF;
        $bl = $b & 0xFFFFFFFF;
        $bh = ($b >> 32) & 0xFFFFFFFF;
        // al * bl as 64 bits, via 16-bit pieces so no partial product exceeds 2^49.
        $t = ($al & 0xFFFF) * $bl;
        $u = ($al >> 16) * $bl;
        $low = $t + (($u & 0xFFFF) << 16);
        $hi = ($u >> 16) + ($low >> 32);
        // Low 32 bits of ah * bl + al * bh.
        $cross = (($ah & 0xFFFF) * $bl + ((($ah >> 16) * $bl & 0xFFFF) << 16)
            + ($al & 0xFFFF) * $bh + ((($al >> 16) * $bh & 0xFFFF) << 16)) & 0xFFFFFFFF;
        return ((($hi + $cross) & 0xFFFFFFFF) << 32) | ($low & 0xFFFFFFFF);
    }

    /**
     * Unsigned 32x32 -> 64 multiply, returned as [hi32, lo32] (both non-negative).
     *
     * @return array{int, int}
     */
    private static function mul32(int $x, int $y): array
    {
        $t = ($x & 0xFFFF) * $y;
        $u = ($x >> 16) * $y;
        $low = $t + (($u & 0xFFFF) << 16);
        return [($u >> 16) + ($low >> 32), $low & 0xFFFFFFFF];
    }

    /**
     * Unsigned 64x64 -> 128 multiply, returned as [hi64, lo64].
     *
     * @return array{int, int}
     */
    public static function umul128(int $a, int $b): array
    {
        $a0 = $a & 0xFFFFFFFF;
        $a1 = ($a >> 32) & 0xFFFFFFFF;
        $b0 = $b & 0xFFFFFFFF;
        $b1 = ($b >> 32) & 0xFFFFFFFF;
        [$h00, $l00] = self::mul32($a0, $b0);
        [$h01, $l01] = self::mul32($a0, $b1);
        [$h10, $l10] = self::mul32($a1, $b0);
        [$h11, $l11] = self::mul32($a1, $b1);
        // 32-bit limbs of the result: w0..w3.
        $w0 = $l00;
        $s1 = $h00 + $l01 + $l10;
        $w1 = $s1 & 0xFFFFFFFF;
        $s2 = ($s1 >> 32) + $h01 + $h10 + $l11;
        $w2 = $s2 & 0xFFFFFFFF;
        $w3 = (($s2 >> 32) + $h11) & 0xFFFFFFFF;
        return [($w3 << 32) | $w2, ($w1 << 32) | $w0];
    }

    /**
     * Signed 64x64 -> 128 multiply, returned as [hi64, lo64].
     *
     * @return array{int, int}
     */
    public static function smul128(int $a, int $b): array
    {
        [$hi, $lo] = self::umul128($a, $b);
        if ($a < 0) {
            $hi = self::sub64($hi, $b);
        }
        if ($b < 0) {
            $hi = self::sub64($hi, $a);
        }
        return [$hi, $lo];
    }

    /**
     * Unsigned 128/64 division. Caller guarantees $d != 0 and quotient fits (hi < d unsigned).
     *
     * @return array{int, int} [quotient, remainder]
     */
    public static function udiv128(int $hi, int $lo, int $d): array
    {
        if ($hi === 0 && $lo >= 0 && $d > 0) {
            return [intdiv($lo, $d), $lo % $d];
        }
        // Restoring long division, one bit at a time over the 128-bit dividend.
        $q = 0;
        $r = $hi;
        for ($bit = 63; $bit >= 0; $bit--) {
            $carry = $r < 0; // top bit set before shifting out
            $r = ($r << 1) | (($lo >> $bit) & 1);
            $q <<= 1;
            if ($carry || !self::ult($r, $d)) {
                $r = self::sub64($r, $d);
                $q |= 1;
            }
        }
        return [$q, $r];
    }

    /** IEEE-754 binary64 bits -> PHP float. */
    public static function f64(int $bits): float
    {
        return unpack('e', pack('q', $bits))[1];
    }

    /** PHP float -> IEEE-754 binary64 bits. */
    public static function bits64(float $f): int
    {
        return unpack('q', pack('e', $f))[1];
    }
}
