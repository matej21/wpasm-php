<?php

declare(strict_types=1);

namespace WpasmPhp\Cpu;

use WpasmPhp\Memory\Memory;
use WpasmPhp\Memory\MemoryFault;

/**
 * x86-64 user-mode CPU interpreter.
 *
 * Executes decoded instructions (cached per address) one at a time. Flags are evaluated
 * lazily: arithmetic records its operands and result; condition codes are derived on demand.
 *
 * The interpreter switches use integer literals (the Op::* values) because PHP only builds a
 * jump table (SWITCH_LONG) for literal case labels.
 */
final class Cpu
{
    // Lazy flag kinds.
    public const F_RAW = 0;   // $fraw holds CF PF AF ZF SF OF bits
    public const F_ADD = 1;   // fa + fb = fr
    public const F_SUB = 2;   // fa - fb = fr
    public const F_LOGIC = 3; // CF = OF = 0
    public const F_INC = 4;   // fa + 1, CF preserved in $fcf
    public const F_DEC = 5;   // fa - 1, CF preserved in $fcf

    public const CF = 0x1;
    public const PF = 0x4;
    public const AF = 0x10;
    public const ZF = 0x40;
    public const SF = 0x80;
    public const DF = 0x400;
    public const OF = 0x800;
    public const ARITH_FLAGS = 0x8D5;

    /** @var array<int, int> */
    public array $r = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];
    public int $rip = 0;
    /** @var array<int, int> xmm n = [2n] low qword, [2n+1] high qword */
    public array $xmm = [];

    public int $fop = self::F_RAW;
    public int $fa = 0;
    public int $fb = 0;
    public int $fr = 0;
    public int $fsz = 64;
    public int $fcf = 0;
    public int $fraw = 0;
    public bool $df = false;
    public int $fsBase = 0;
    public int $gsBase = 0;

    /** Executed instruction count. */
    public int $icount = 0;
    public bool $halted = false;

    /** @var array<int, array<int, mixed>> decoded instruction cache */
    public array $icache = [];

    /** @var array<int, array<int, int>> shared with Memory::$pages */
    public array $pages;
    /** @var array<int, true> shared with Memory::$readOnly */
    public array $readOnly;

    public readonly Decoder $decoder;

    /** Diagnostics (all off by default). */
    public bool $debug = false;
    public int $historySize = 64;
    /** @var list<int> */
    public array $history = [];
    /** @var array<int, int> handler id => count */
    public array $opStats = [];
    /** @var null|\Closure(Cpu, array<int, mixed>): void */
    public ?\Closure $tracer = null;

    /** @var list<int> */
    private static array $parity = [];

    public function __construct(public readonly Memory $mem, public SyscallHandler $sys)
    {
        $this->pages = &$mem->pages;
        $this->readOnly = &$mem->readOnly;
        $this->decoder = new Decoder($mem);
        $this->xmm = array_fill(0, 32, 0);
        if (self::$parity === []) {
            for ($i = 0; $i < 256; $i++) {
                self::$parity[$i] = (substr_count(decbin($i), '1') % 2 === 0) ? self::PF : 0;
            }
        }
    }

    // ---------------------------------------------------------------- flags

    public function getCF(): int
    {
        switch ($this->fop) {
            case self::F_ADD:
                return Arith::ult($this->fr, $this->fa) ? 1 : 0;
            case self::F_SUB:
                return Arith::ult($this->fa, $this->fb) ? 1 : 0;
            case self::F_LOGIC:
                return 0;
            case self::F_INC:
            case self::F_DEC:
                return $this->fcf;
            default:
                return $this->fraw & 1;
        }
    }

    private function getOF(): int
    {
        $s = $this->fsz - 1;
        switch ($this->fop) {
            case self::F_ADD:
            case self::F_INC:
                return ((($this->fa ^ $this->fr) & ($this->fb ^ $this->fr)) >> $s) & 1;
            case self::F_SUB:
            case self::F_DEC:
                return ((($this->fa ^ $this->fb) & ($this->fa ^ $this->fr)) >> $s) & 1;
            case self::F_LOGIC:
                return 0;
            default:
                return ($this->fraw >> 11) & 1;
        }
    }

    private function getZF(): int
    {
        if ($this->fop === self::F_RAW) {
            return ($this->fraw >> 6) & 1;
        }
        return $this->fr === 0 ? 1 : 0;
    }

    private function getSF(): int
    {
        if ($this->fop === self::F_RAW) {
            return ($this->fraw >> 7) & 1;
        }
        return ($this->fr >> ($this->fsz - 1)) & 1;
    }

    private function getPF(): int
    {
        if ($this->fop === self::F_RAW) {
            return ($this->fraw >> 2) & 1;
        }
        return self::$parity[$this->fr & 0xFF] !== 0 ? 1 : 0;
    }

    private function getAF(): int
    {
        if ($this->fop === self::F_RAW) {
            return ($this->fraw >> 4) & 1;
        }
        if ($this->fop === self::F_LOGIC) {
            return 0;
        }
        return (($this->fa ^ $this->fb ^ $this->fr) >> 4) & 1;
    }

    /** Arithmetic flags (CF PF AF ZF SF OF) as RFLAGS bits. */
    public function arithFlags(): int
    {
        if ($this->fop === self::F_RAW) {
            return $this->fraw;
        }
        return $this->getCF() | ($this->getPF() << 2) | ($this->getAF() << 4) | ($this->getZF() << 6)
            | ($this->getSF() << 7) | ($this->getOF() << 11);
    }

    /** Full RFLAGS value (IF and reserved bit 1 set). */
    public function rflags(): int
    {
        return $this->arithFlags() | ($this->df ? self::DF : 0) | 0x202;
    }

    public function setRflags(int $f): void
    {
        $this->fop = self::F_RAW;
        $this->fraw = $f & self::ARITH_FLAGS;
        $this->df = ($f & self::DF) !== 0;
    }

    /** Sets flags from a result with explicit CF/OF (AF cleared). */
    private function setResultFlags(int $res, int $bits, int $cf, int $of): void
    {
        $this->fop = self::F_RAW;
        $this->fraw = $cf | self::$parity[$res & 0xFF] | ($res === 0 ? self::ZF : 0)
            | ((($res >> ($bits - 1)) & 1) << 7) | ($of << 11);
    }

    public function cond(int $cc): bool
    {
        $fop = $this->fop;
        if ($fop === self::F_SUB) {
            $a = $this->fa;
            $b = $this->fb;
            switch ($cc) {
                case 2:
                    return ($a ^ PHP_INT_MIN) < ($b ^ PHP_INT_MIN);
                case 3:
                    return ($a ^ PHP_INT_MIN) >= ($b ^ PHP_INT_MIN);
                case 4:
                    return $this->fr === 0;
                case 5:
                    return $this->fr !== 0;
                case 6:
                    return ($a ^ PHP_INT_MIN) <= ($b ^ PHP_INT_MIN);
                case 7:
                    return ($a ^ PHP_INT_MIN) > ($b ^ PHP_INT_MIN);
                case 12:
                case 13:
                case 14:
                case 15:
                    if ($this->fsz < 64) {
                        $s = 64 - $this->fsz;
                        $a = ($a << $s) >> $s;
                        $b = ($b << $s) >> $s;
                    }
                    return match ($cc) {
                        12 => $a < $b,
                        13 => $a >= $b,
                        14 => $a <= $b,
                        default => $a > $b,
                    };
            }
        } elseif ($fop === self::F_LOGIC) {
            switch ($cc) {
                case 0:
                case 2:
                    return false;
                case 1:
                case 3:
                    return true;
                case 4:
                case 6:
                    return $this->fr === 0;
                case 5:
                case 7:
                    return $this->fr !== 0;
                case 8:
                case 12:
                    return (($this->fr >> ($this->fsz - 1)) & 1) === 1;
                case 9:
                case 13:
                    return (($this->fr >> ($this->fsz - 1)) & 1) === 0;
                case 14:
                    return $this->fr === 0 || (($this->fr >> ($this->fsz - 1)) & 1) === 1;
                case 15:
                    return $this->fr !== 0 && (($this->fr >> ($this->fsz - 1)) & 1) === 0;
            }
        }
        $r = match ($cc >> 1) {
            0 => $this->getOF() === 1,
            1 => $this->getCF() === 1,
            2 => $this->getZF() === 1,
            3 => $this->getCF() === 1 || $this->getZF() === 1,
            4 => $this->getSF() === 1,
            5 => $this->getPF() === 1,
            6 => $this->getSF() !== $this->getOF(),
            default => $this->getZF() === 1 || $this->getSF() !== $this->getOF(),
        };
        return ($cc & 1) === 1 ? !$r : $r;
    }

    // ---------------------------------------------------------------- operands

    public function getReg(int $n, int $size): int
    {
        switch ($size) {
            case 8:
                return $this->r[$n];
            case 4:
                return $this->r[$n] & 0xFFFFFFFF;
            case 2:
                return $this->r[$n] & 0xFFFF;
            default:
                if ($n >= 16) {
                    return ($this->r[$n - 16] >> 8) & 0xFF;
                }
                return $this->r[$n] & 0xFF;
        }
    }

    public function setReg(int $n, int $size, int $v): void
    {
        switch ($size) {
            case 8:
                $this->r[$n] = $v;
                return;
            case 4:
                $this->r[$n] = $v & 0xFFFFFFFF;
                return;
            case 2:
                $this->r[$n] = ($this->r[$n] & ~0xFFFF) | ($v & 0xFFFF);
                return;
            default:
                if ($n >= 16) {
                    $this->r[$n - 16] = ($this->r[$n - 16] & ~0xFF00) | (($v & 0xFF) << 8);
                } else {
                    $this->r[$n] = ($this->r[$n] & ~0xFF) | ($v & 0xFF);
                }
        }
    }

    /** @param array<int, mixed> $i */
    public function ea(array $i): int
    {
        $a = $i[8];
        if ($i[5] >= 0) {
            $a = Arith::add64($a, $this->r[$i[5]]);
        }
        if ($i[6] >= 0) {
            $a = Arith::add64($a, $this->r[$i[6]] << $i[7]);
        }
        if ($i[12] !== 0) {
            $a = Arith::add64($a, $i[12] === 0x64 ? $this->fsBase : $this->gsBase);
        }
        if ($i[13]) {
            $a &= 0xFFFFFFFF;
        }
        return $a;
    }

    public function load(int $a, int $size): int
    {
        if ($size === 8 && ($a & 7) === 0 && isset($this->pages[$a >> 12])) {
            return $this->pages[$a >> 12][($a >> 3) & 511];
        }
        return $this->mem->readN($a, $size);
    }

    public function store(int $a, int $size, int $v): void
    {
        if ($size === 8 && ($a & 7) === 0 && isset($this->pages[$a >> 12]) && !isset($this->readOnly[$a >> 12])) {
            $this->pages[$a >> 12][($a >> 3) & 511] = $v;
            return;
        }
        $this->mem->writeN($a, $v, $size);
    }

    /** @param array<int, mixed> $i */
    private function readRm(array $i, int $size): int
    {
        if ($i[4]) {
            return $this->load($this->ea($i), $size);
        }
        return $this->getReg($i[5], $size);
    }

    /** @param array<int, mixed> $i */
    private function writeRm(array $i, int $size, int $v): void
    {
        if ($i[4]) {
            $this->store($this->ea($i), $size, $v);
        } else {
            $this->setReg($i[5], $size, $v);
        }
    }

    public function push64(int $v): void
    {
        $sp = $this->r[4] - 8;
        $this->store($sp, 8, $v);
        $this->r[4] = $sp;
    }

    public function pop64(): int
    {
        $v = $this->load($this->r[4], 8);
        $this->r[4] += 8;
        return $v;
    }

    // ---------------------------------------------------------------- ALU

    /** Group-1 ALU operation; sets flags and returns the result (CMP returns $a unchanged). */
    private function alu(int $op, int $a, int $b, int $size): int
    {
        $bits = $size << 3;
        $mask = Arith::MASK[$size];
        switch ($op) {
            case 0: // add
                $res = $size === 8 ? Arith::add64($a, $b) : ($a + $b) & $mask;
                $this->fop = self::F_ADD;
                $this->fa = $a;
                $this->fb = $b;
                $this->fr = $res;
                $this->fsz = $bits;
                return $res;
            case 5: // sub
            case 7: // cmp
                $res = $size === 8 ? Arith::sub64($a, $b) : ($a - $b) & $mask;
                $this->fop = self::F_SUB;
                $this->fa = $a;
                $this->fb = $b;
                $this->fr = $res;
                $this->fsz = $bits;
                return $op === 7 ? $a : $res;
            case 1:
                $res = $a | $b;
                break;
            case 4:
                $res = $a & $b;
                break;
            case 6:
                $res = $a ^ $b;
                break;
            case 2: // adc
                $c = $this->getCF();
                if ($size === 8) {
                    $res = Arith::add64(Arith::add64($a, $b), $c);
                    $cf = (Arith::ult($res, $a) || ($c === 1 && $res === $a)) ? 1 : 0;
                } else {
                    $s = $a + $b + $c;
                    $res = $s & $mask;
                    $cf = $s > $mask ? 1 : 0;
                }
                $of = ((($a ^ $res) & ($b ^ $res)) >> ($bits - 1)) & 1;
                $this->setResultFlags($res, $bits, $cf, $of);
                $this->fraw |= (($a ^ $b ^ $res) & 0x10);
                return $res;
            default: // sbb
                $c = $this->getCF();
                if ($size === 8) {
                    $res = Arith::sub64(Arith::sub64($a, $b), $c);
                } else {
                    $res = ($a - $b - $c) & $mask;
                }
                $cf = (Arith::ult($a, $b) || ($c === 1 && $a === $b)) ? 1 : 0;
                $of = ((($a ^ $b) & ($a ^ $res)) >> ($bits - 1)) & 1;
                $this->setResultFlags($res, $bits, $cf, $of);
                $this->fraw |= (($a ^ $b ^ $res) & 0x10);
                return $res;
        }
        $this->fop = self::F_LOGIC;
        $this->fr = $res;
        $this->fsz = $bits;
        return $res;
    }

    /** @param array<int, mixed> $i */
    private function shift(array $i): void
    {
        $size = $i[2];
        $bits = $size << 3;
        $mask = Arith::MASK[$size];
        $count = $i[9] >= 0 ? $i[9] : $this->r[1] & 0xFF;
        $count &= $bits === 64 ? 63 : 31;
        $isMem = $i[4];
        $addr = $isMem ? $this->ea($i) : 0;
        $a = $isMem ? $this->load($addr, $size) : $this->getReg($i[5], $size);
        if ($count === 0) {
            if (!$isMem && $size === 4) {
                $this->setReg($i[5], 4, $a); // 32-bit destination is still zero-extended
            }
            return;
        }
        $op = $i[10];
        $flags = $this->arithFlags();
        switch ($op) {
            case 4: // shl
            case 6: // sal
                if ($bits === 64) {
                    $res = $a << $count;
                    $cf = Arith::shr($a, 64 - $count) & 1;
                } else {
                    $wide = $a << $count;
                    $res = $wide & $mask;
                    $cf = ($wide >> $bits) & 1;
                }
                $of = (($res >> ($bits - 1)) & 1) ^ $cf;
                $this->setResultFlags($res, $bits, $cf, $of);
                break;
            case 5: // shr
                $res = $bits === 64 ? Arith::shr($a, $count) : $a >> $count;
                $cf = ($bits === 64 ? Arith::shr($a, $count - 1) : $a >> ($count - 1)) & 1;
                $of = ($a >> ($bits - 1)) & 1;
                $this->setResultFlags($res, $bits, $cf, $of);
                break;
            case 7: // sar
                $s = Arith::sext($a, $bits);
                $res = ($s >> min($count, 63)) & $mask;
                $cf = ($s >> min($count - 1, 63)) & 1;
                $this->setResultFlags($res, $bits, $cf, 0);
                break;
            case 0: // rol
            case 1: // ror
                $n = $count % $bits;
                if ($op === 0) {
                    $res = $n === 0 ? $a : (($a << $n) | ($bits === 64 ? Arith::shr($a, 64 - $n) : $a >> ($bits - $n))) & $mask;
                    $cf = $res & 1;
                    $of = (($res >> ($bits - 1)) & 1) ^ $cf;
                } else {
                    $res = $n === 0 ? $a : (($bits === 64 ? Arith::shr($a, $n) : $a >> $n) | ($a << ($bits - $n))) & $mask;
                    $cf = ($res >> ($bits - 1)) & 1;
                    $of = $cf ^ (($res >> ($bits - 2)) & 1);
                }
                $this->fop = self::F_RAW;
                $this->fraw = ($flags & ~(self::CF | self::OF)) | $cf | ($of << 11);
                break;
            default: // rcl (2) / rcr (3): rotate through carry, one bit at a time
                $n = $bits < 32 ? $count % ($bits + 1) : $count;
                $cf = $flags & 1;
                $res = $a;
                for ($k = 0; $k < $n; $k++) {
                    if ($op === 2) {
                        $out = ($res >> ($bits - 1)) & 1;
                        $res = (($res << 1) | $cf) & $mask;
                    } else {
                        $out = $res & 1;
                        $res = ($bits === 64 ? Arith::shr($res, 1) : $res >> 1) | ($cf << ($bits - 1));
                        $res &= $mask;
                    }
                    $cf = $out;
                }
                $of = $op === 2 ? ((($res >> ($bits - 1)) & 1) ^ $cf) : ((($res >> ($bits - 1)) ^ ($res >> ($bits - 2))) & 1);
                $this->fop = self::F_RAW;
                $this->fraw = ($flags & ~(self::CF | self::OF)) | $cf | ($of << 11);
        }
        if ($isMem) {
            $this->store($addr, $size, $res);
        } else {
            $this->setReg($i[5], $size, $res);
        }
    }

    /** @param array<int, mixed> $i */
    private function mulDiv(array $i): void
    {
        $size = $i[2];
        $bits = $size << 3;
        $mask = Arith::MASK[$size];
        $src = $this->readRm($i, $size);
        $op = $i[10];
        if ($op === 4 || $op === 5) {
            $acc = $this->getReg(0, $size);
            if ($op === 4) {
                [$hi, $lo] = $this->splitProduct(Arith::umul128($acc, $src), $bits);
                $over = $hi !== 0 ? 1 : 0;
            } else {
                if ($size === 8) {
                    [$hi, $lo] = Arith::smul128($acc, $src);
                    $over = $hi !== ($lo >> 63) ? 1 : 0;
                } else {
                    $p = Arith::sext($acc, $bits) * Arith::sext($src, $bits);
                    $lo = $p & $mask;
                    $hi = ($p >> $bits) & $mask;
                    $over = Arith::sext($lo, $bits) !== $p ? 1 : 0;
                }
            }
            if ($size === 1) {
                $this->setReg(0, 2, ($hi << 8) | $lo);
            } else {
                $this->setReg(0, $size, $lo);
                $this->setReg(2, $size, $hi);
            }
            $this->setResultFlags($lo, $bits, $over, $over);
            return;
        }
        if ($src === 0) {
            throw new CpuFault('divide error (#DE): division by zero', $this);
        }
        if ($size === 1) {
            $hi = 0;
            $lo = $this->getReg(0, 2);
        } else {
            $hi = $this->getReg(2, $size);
            $lo = $this->getReg(0, $size);
        }
        if ($op === 6) { // div
            if ($size === 8) {
                if (!Arith::ult($hi, $src)) {
                    throw new CpuFault('divide error (#DE): quotient overflow', $this);
                }
                [$q, $rem] = Arith::udiv128($hi, $lo, $src);
            } else {
                $dividend = $size === 1 ? $lo : (($hi << $bits) | $lo);
                if ($size === 4 && $dividend < 0) {
                    [$q, $rem] = Arith::udiv128(0, $dividend, $src);
                } else {
                    $q = intdiv($dividend, $src);
                    $rem = $dividend % $src;
                }
                if (Arith::ult($mask, $q)) {
                    throw new CpuFault('divide error (#DE): quotient overflow', $this);
                }
            }
        } else { // idiv
            $d = Arith::sext($src, $bits);
            if ($size === 8) {
                $nNeg = $hi < 0;
                if ($hi === ($lo >> 63)) {
                    if ($lo === PHP_INT_MIN && $d === -1) {
                        throw new CpuFault('divide error (#DE): quotient overflow', $this);
                    }
                    $q = intdiv($lo, $d);
                    $rem = $lo % $d;
                } else {
                    // Full 128-bit signed division via magnitudes.
                    $mh = $hi;
                    $ml = $lo;
                    if ($nNeg) {
                        // 128-bit two's complement negation.
                        $ml = Arith::sub64(0, $lo);
                        $mh = $lo === 0 ? Arith::add64(~$hi, 1) : ~$hi;
                    }
                    $md = $d < 0 ? Arith::sub64(0, $d) : $d;
                    if (!Arith::ult($mh, $md)) {
                        throw new CpuFault('divide error (#DE): quotient overflow', $this);
                    }
                    [$uq, $ur] = Arith::udiv128($mh, $ml, $md);
                    $qNeg = $nNeg !== ($d < 0);
                    if ($qNeg ? Arith::ult(PHP_INT_MIN, $uq) : $uq < 0) {
                        throw new CpuFault('divide error (#DE): quotient overflow', $this);
                    }
                    $q = $qNeg ? Arith::sub64(0, $uq) : $uq;
                    $rem = $nNeg ? Arith::sub64(0, $ur) : $ur;
                }
            } else {
                $dividend = $size === 1 ? Arith::sext($lo, 16) : Arith::sext(($hi << $bits) | $lo, $bits * 2);
                $q = intdiv($dividend, $d);
                $rem = $dividend % $d;
                $lim = 1 << ($bits - 1);
                if ($q >= $lim || $q < -$lim) {
                    throw new CpuFault('divide error (#DE): quotient overflow', $this);
                }
            }
        }
        if ($size === 1) {
            $this->setReg(0, 2, (($rem & 0xFF) << 8) | ($q & 0xFF));
        } else {
            $this->setReg(0, $size, $q & $mask);
            $this->setReg(2, $size, $rem & $mask);
        }
    }

    /**
     * @param array{int, int} $p 128-bit product [hi64, lo64] of two values below 2^bits
     * @return array{int, int} [high half, low half] at the given operand width
     */
    private function splitProduct(array $p, int $bits): array
    {
        [$hi64, $lo64] = $p;
        if ($bits === 64) {
            return [$hi64, $lo64];
        }
        $mask = (1 << $bits) - 1;
        return [Arith::shr($lo64, $bits) & $mask, $lo64 & $mask];
    }

    /** Signed multiply truncated to $size; sets CF=OF on overflow. */
    private function imulTrunc(int $a, int $b, int $size): int
    {
        $bits = $size << 3;
        if ($size === 8) {
            [$hi, $lo] = Arith::smul128($a, $b);
            $over = $hi !== ($lo >> 63) ? 1 : 0;
            $res = $lo;
        } else {
            $p = Arith::sext($a, $bits) * Arith::sext($b, $bits);
            $res = $p & Arith::MASK[$size];
            $over = Arith::sext($res, $bits) !== $p ? 1 : 0;
        }
        $this->setResultFlags($res, $bits, $over, $over);
        return $res;
    }

    // ---------------------------------------------------------------- execution

    /**
     * Runs until the instruction limit, a halt request from the syscall layer, or a fault.
     *
     * @throws CpuFault|MemoryFault
     */
    public function run(int $maxInstructions = PHP_INT_MAX): void
    {
        $r = &$this->r;
        $pages = &$this->pages;
        $ro = &$this->readOnly;
        $cache = &$this->icache;
        $decoder = $this->decoder;
        $debug = $this->debug;
        $rip = $this->rip;
        $n = 0;
        $i = null;
        $this->halted = false;
        try {
            while ($n < $maxInstructions) {
                $i = $cache[$rip] ?? ($cache[$rip] = $decoder->decode($rip));
                ++$n;
                if ($debug) {
                    $this->rip = $rip;
                    $this->debugHook($i);
                }
                switch ($i[0]) {
                    case 56: // MOV_RR64
                        $r[$i[3]] = $r[$i[5]];
                        $rip = $i[1];
                        break;
                    case 54: // MOV_LOAD64
                        $a = $i[8];
                        if ($i[5] >= 0) {
                            $a += $r[$i[5]];
                        }
                        if ($i[6] >= 0) {
                            $a += $r[$i[6]] << $i[7];
                        }
                        if (($a & 7) === 0 && isset($pages[$a >> 12])) {
                            $r[$i[3]] = $pages[$a >> 12][($a >> 3) & 511];
                        } else {
                            $r[$i[3]] = $this->mem->readN($a, 8);
                        }
                        $rip = $i[1];
                        break;
                    case 55: // MOV_STORE64
                        $a = $i[8];
                        if ($i[5] >= 0) {
                            $a += $r[$i[5]];
                        }
                        if ($i[6] >= 0) {
                            $a += $r[$i[6]] << $i[7];
                        }
                        if (($a & 7) === 0 && isset($pages[$a >> 12]) && !isset($ro[$a >> 12])) {
                            $pages[$a >> 12][($a >> 3) & 511] = $r[$i[3]];
                        } else {
                            $this->mem->writeN($a, $r[$i[3]], 8);
                        }
                        $rip = $i[1];
                        break;
                    case 57: // LEA64
                        $a = $i[8];
                        if ($i[5] >= 0) {
                            $a += $r[$i[5]];
                        }
                        if ($i[6] >= 0) {
                            $a += $r[$i[6]] << $i[7];
                        }
                        $r[$i[3]] = is_int($a) ? $a : $this->ea($i);
                        $rip = $i[1];
                        break;
                    case 9: // PUSH_R
                        if ($i[2] !== 8) {
                            $this->rip = $rip;
                            $rip = $this->exec($i);
                            break;
                        }
                        $a = $r[4] - 8;
                        if (($a & 7) === 0 && isset($pages[$a >> 12]) && !isset($ro[$a >> 12])) {
                            $pages[$a >> 12][($a >> 3) & 511] = $r[$i[3]];
                        } else {
                            $this->mem->writeN($a, $r[$i[3]], 8);
                        }
                        $r[4] = $a;
                        $rip = $i[1];
                        break;
                    case 10: // POP_R
                        if ($i[2] !== 8) {
                            $this->rip = $rip;
                            $rip = $this->exec($i);
                            break;
                        }
                        $a = $r[4];
                        if (($a & 7) === 0 && isset($pages[$a >> 12])) {
                            $v = $pages[$a >> 12][($a >> 3) & 511];
                        } else {
                            $v = $this->mem->readN($a, 8);
                        }
                        $r[4] = $a + 8;
                        $r[$i[3]] = $v;
                        $rip = $i[1];
                        break;
                    case 38: // CALL
                        $a = $r[4] - 8;
                        if (($a & 7) === 0 && isset($pages[$a >> 12]) && !isset($ro[$a >> 12])) {
                            $pages[$a >> 12][($a >> 3) & 511] = $i[1];
                        } else {
                            $this->mem->writeN($a, $i[1], 8);
                        }
                        $r[4] = $a;
                        $rip = $i[9];
                        break;
                    case 40: // RET
                        $a = $r[4];
                        if (($a & 7) === 0 && isset($pages[$a >> 12])) {
                            $rip = $pages[$a >> 12][($a >> 3) & 511];
                        } else {
                            $rip = $this->mem->readN($a, 8);
                        }
                        $r[4] = $a + 8 + $i[9];
                        break;
                    case 35: // JCC
                        $rip = $this->cond($i[10]) ? $i[9] : $i[1];
                        break;
                    case 36: // JMP
                        $rip = $i[9];
                        break;
                    case 41: // SYSCALL
                        $this->rip = $i[1];
                        $r[1] = $i[1];
                        $r[11] = $this->rflags();
                        $r[0] = $this->sys->syscall($this, $r[0], $r[7], $r[6], $r[2], $r[10], $r[8], $r[9]);
                        $rip = $this->rip;
                        if ($this->halted) {
                            $this->icount += $n;
                            $n = 0;
                            $i = null;
                            $this->rip = $rip;
                            return;
                        }
                        break;
                    default:
                        $this->rip = $rip;
                        $rip = $this->exec($i);
                }
            }
        } catch (MemoryFault $e) {
            if ($i !== null) {
                $rip = $i[11];
            }
            throw new CpuFault($e->getMessage(), $this, $e);
        } finally {
            $this->rip = $rip;
            $this->icount += $n;
        }
    }

    /** @param array<int, mixed> $i */
    private function debugHook(array $i): void
    {
        $this->history[] = $i[11];
        if (count($this->history) > $this->historySize) {
            array_shift($this->history);
        }
        $this->opStats[$i[0]] = ($this->opStats[$i[0]] ?? 0) + 1;
        if ($this->tracer !== null) {
            ($this->tracer)($this, $i);
        }
    }

    /**
     * Executes one decoded instruction (generic path). $this->rip holds its address.
     *
     * @param array<int, mixed> $i
     * @return int next RIP
     */
    public function exec(array $i): int
    {
        $next = $i[1];
        $size = $i[2];
        switch ($i[0]) {
            case 0: // NOP
                return $next;
            case 1: // MOV_RM_R
                $this->writeRm($i, $size, $this->getReg($i[3], $size));
                return $next;
            case 2: // MOV_R_RM
                $this->setReg($i[3], $size, $this->readRm($i, $size));
                return $next;
            case 3: // MOV_RM_IMM
                $this->writeRm($i, $size, $i[9]);
                return $next;
            case 4: // MOV_R_IMM
                $this->setReg($i[3], $size, $i[9]);
                return $next;
            case 5: // MOVZX
                $this->setReg($i[3], $size, $this->readRm($i, $i[10]));
                return $next;
            case 6: // MOVSX / MOVSXD
                $src = $i[10];
                $v = Arith::sext($this->readRm($i, $src), $src << 3);
                $this->setReg($i[3], $size, $v & Arith::MASK[$size]);
                return $next;
            case 7: // LEA
            case 57:
                $this->setReg($i[3], $size, $this->ea($i) & Arith::MASK[$size]);
                return $next;
            case 8: // XCHG
                if ($i[4]) {
                    $a = $this->ea($i);
                    $m = $this->load($a, $size);
                    $this->store($a, $size, $this->getReg($i[3], $size));
                    $this->setReg($i[3], $size, $m);
                } else {
                    $x = $this->getReg($i[5], $size);
                    $this->setReg($i[5], $size, $this->getReg($i[3], $size));
                    $this->setReg($i[3], $size, $x);
                }
                return $next;
            case 9: // PUSH_R
                if ($size === 2) {
                    $sp = $this->r[4] - 2;
                    $this->store($sp, 2, $this->r[$i[3]]);
                    $this->r[4] = $sp;
                } else {
                    $this->push64($this->r[$i[3]]);
                }
                return $next;
            case 10: // POP_R
                if ($size === 2) {
                    $v = $this->load($this->r[4], 2);
                    $this->r[4] += 2;
                    $this->setReg($i[3], 2, $v);
                } else {
                    $this->r[$i[3]] = $this->pop64();
                }
                return $next;
            case 11: // PUSH_IMM
                if ($size === 2) {
                    $sp = $this->r[4] - 2;
                    $this->store($sp, 2, $i[9]);
                    $this->r[4] = $sp;
                } else {
                    $this->push64($i[9]);
                }
                return $next;
            case 12: // PUSH_RM
                $this->push64($this->readRm($i, 8));
                return $next;
            case 13: // POP_RM
                $v = $this->pop64();
                $this->writeRm($i, 8, $v);
                return $next;
            case 14: // CMOV
                $v = $this->readRm($i, $size);
                if ($this->cond($i[10])) {
                    $this->setReg($i[3], $size, $v);
                } elseif ($size === 4) {
                    $this->setReg($i[3], 4, $this->r[$i[3]]); // zero-extends even when not taken
                }
                return $next;
            case 15: // SETCC
                $this->writeRm($i, 1, $this->cond($i[10]) ? 1 : 0);
                return $next;
            case 16: // BSWAP
                $n = $i[3];
                if ($size === 8) {
                    $this->r[$n] = unpack('J', pack('P', $this->r[$n]))[1];
                } else {
                    $this->r[$n] = unpack('N', pack('V', $this->r[$n] & 0xFFFFFFFF))[1];
                }
                return $next;
            case 17: // CBW/CWDE/CDQE
                $half = $size << 2;
                $this->setReg(0, $size, Arith::sext($this->getReg(0, $size >> 1), $half) & Arith::MASK[$size]);
                return $next;
            case 18: // CWD/CDQ/CQO
                $neg = ($this->getReg(0, $size) >> (($size << 3) - 1)) & 1;
                $this->setReg(2, $size, $neg ? -1 : 0);
                return $next;
            case 19: // ALU_RM_R
                $op = $i[10];
                if ($i[4]) {
                    $a = $this->ea($i);
                    $res = $this->alu($op, $this->load($a, $size), $this->getReg($i[3], $size), $size);
                    if ($op !== 7) {
                        $this->store($a, $size, $res);
                    }
                } else {
                    $res = $this->alu($op, $this->getReg($i[5], $size), $this->getReg($i[3], $size), $size);
                    if ($op !== 7) {
                        $this->setReg($i[5], $size, $res);
                    }
                }
                return $next;
            case 20: // ALU_R_RM
                $op = $i[10];
                $res = $this->alu($op, $this->getReg($i[3], $size), $this->readRm($i, $size), $size);
                if ($op !== 7) {
                    $this->setReg($i[3], $size, $res);
                }
                return $next;
            case 21: // ALU_RM_IMM
                $op = $i[10];
                if ($i[4]) {
                    $a = $this->ea($i);
                    $res = $this->alu($op, $this->load($a, $size), $i[9], $size);
                    if ($op !== 7) {
                        $this->store($a, $size, $res);
                    }
                } else {
                    $res = $this->alu($op, $this->getReg($i[5], $size), $i[9], $size);
                    if ($op !== 7) {
                        $this->setReg($i[5], $size, $res);
                    }
                }
                return $next;
            case 22: // TEST_RM_R
                $this->fop = self::F_LOGIC;
                $this->fr = $this->readRm($i, $size) & $this->getReg($i[3], $size);
                $this->fsz = $size << 3;
                return $next;
            case 23: // TEST_RM_IMM
                $this->fop = self::F_LOGIC;
                $this->fr = $this->readRm($i, $size) & $i[9];
                $this->fsz = $size << 3;
                return $next;
            case 24: // INCDEC
                $cf = $this->getCF();
                $addr = $i[4] ? $this->ea($i) : 0;
                $a = $i[4] ? $this->load($addr, $size) : $this->getReg($i[5], $size);
                if ($i[10] === 0) {
                    $res = $size === 8 ? Arith::add64($a, 1) : ($a + 1) & Arith::MASK[$size];
                    $this->fop = self::F_INC;
                } else {
                    $res = $size === 8 ? Arith::sub64($a, 1) : ($a - 1) & Arith::MASK[$size];
                    $this->fop = self::F_DEC;
                }
                $this->fa = $a;
                $this->fb = 1;
                $this->fr = $res;
                $this->fsz = $size << 3;
                $this->fcf = $cf;
                if ($i[4]) {
                    $this->store($addr, $size, $res);
                } else {
                    $this->setReg($i[5], $size, $res);
                }
                return $next;
            case 25: // NOT
                if ($i[4]) {
                    $a = $this->ea($i);
                    $this->store($a, $size, ~$this->load($a, $size) & Arith::MASK[$size]);
                } else {
                    $this->setReg($i[5], $size, ~$this->getReg($i[5], $size) & Arith::MASK[$size]);
                }
                return $next;
            case 26: // NEG
                $addr = $i[4] ? $this->ea($i) : 0;
                $a = $i[4] ? $this->load($addr, $size) : $this->getReg($i[5], $size);
                $res = $this->alu(5, 0, $a, $size);
                if ($i[4]) {
                    $this->store($addr, $size, $res);
                } else {
                    $this->setReg($i[5], $size, $res);
                }
                return $next;
            case 27: // MUL1
                $this->mulDiv($i);
                return $next;
            case 28: // IMUL2
                $this->setReg($i[3], $size, $this->imulTrunc($this->getReg($i[3], $size), $this->readRm($i, $size), $size));
                return $next;
            case 29: // IMUL3
                $this->setReg($i[3], $size, $this->imulTrunc($this->readRm($i, $size), $i[10] & Arith::MASK[$size], $size));
                return $next;
            case 30: // SHIFT
                $this->shift($i);
                return $next;
            case 31: // BT*
                $this->bitTest($i);
                return $next;
            case 32: // BSF/BSR/TZCNT/LZCNT
                $this->bitScan($i);
                return $next;
            case 33: // CMPXCHG
                $addr = $i[4] ? $this->ea($i) : 0;
                $dst = $i[4] ? $this->load($addr, $size) : $this->getReg($i[5], $size);
                $acc = $this->getReg(0, $size);
                $this->alu(7, $acc, $dst, $size);
                if ($acc === $dst) {
                    $v = $this->getReg($i[3], $size);
                    if ($i[4]) {
                        $this->store($addr, $size, $v);
                    } else {
                        $this->setReg($i[5], $size, $v);
                    }
                } else {
                    $this->setReg(0, $size, $dst);
                }
                return $next;
            case 34: // XADD
                $addr = $i[4] ? $this->ea($i) : 0;
                $dst = $i[4] ? $this->load($addr, $size) : $this->getReg($i[5], $size);
                $src = $this->getReg($i[3], $size);
                $sum = $this->alu(0, $dst, $src, $size);
                $this->setReg($i[3], $size, $dst);
                if ($i[4]) {
                    $this->store($addr, $size, $sum);
                } else {
                    $this->setReg($i[5], $size, $sum);
                }
                return $next;
            case 35: // JCC
                return $this->cond($i[10]) ? $i[9] : $next;
            case 36: // JMP
                return $i[9];
            case 37: // JMP_RM
                return $this->readRm($i, 8);
            case 38: // CALL
                $this->push64($next);
                return $i[9];
            case 39: // CALL_RM
                $target = $this->readRm($i, 8);
                $this->push64($next);
                return $target;
            case 40: // RET
                $target = $this->pop64();
                $this->r[4] += $i[9];
                return $target;
            case 42: // HLT
                throw new CpuFault('hlt executed in user mode (#GP)', $this);
            case 43: // CLD
                $this->df = false;
                return $next;
            case 44: // STD
                $this->df = true;
                return $next;
            case 45: // LEAVE
                $this->r[4] = $this->r[5];
                $this->r[5] = $this->pop64();
                return $next;
            case 46: // STRING
                $this->stringOp($i);
                return $next;
            case 47: // PUSHF
                $this->push64($this->rflags());
                return $next;
            case 48: // POPF
                $this->setRflags($this->pop64());
                return $next;
            case 49: // CLC
            case 50: // STC
            case 51: // CMC
                $f = $this->arithFlags();
                $cf = match ($i[0]) {
                    49 => 0,
                    50 => 1,
                    default => ($f & 1) ^ 1,
                };
                $this->fop = self::F_RAW;
                $this->fraw = ($f & ~1) | $cf;
                return $next;
            case 52: // SHLD/SHRD
                $this->doubleShift($i);
                return $next;
            case 53: // SSE
                $this->sse($i);
                return $next;
            case 54: // MOV_LOAD64
                $this->r[$i[3]] = $this->load($this->ea($i), 8);
                return $next;
            case 55: // MOV_STORE64
                $this->store($this->ea($i), 8, $this->r[$i[3]]);
                return $next;
            case 56: // MOV_RR64
                $this->r[$i[3]] = $this->r[$i[5]];
                return $next;
            case 41: // SYSCALL
                $this->r[1] = $next;
                $this->r[11] = $this->rflags();
                $this->rip = $next;
                $this->r[0] = $this->sys->syscall($this, $this->r[0], $this->r[7], $this->r[6], $this->r[2], $this->r[10], $this->r[8], $this->r[9]);
                return $this->rip;
            default: // UD
                throw new CpuFault('invalid or unsupported instruction (#UD): ' . $i[10], $this);
        }
    }

    /** @param array<int, mixed> $i */
    private function bitTest(array $i): void
    {
        $size = $i[2];
        $bits = $size << 3;
        $flags = $this->arithFlags();
        if ($i[9] >= 0) {
            $bit = $i[9] & ($bits - 1);
            $addr = $i[4] ? $this->ea($i) : 0;
        } else {
            $off = Arith::sext($this->getReg($i[3], $size), $bits);
            if ($i[4]) {
                $addr = Arith::add64($this->ea($i), ($off >> ($bits === 64 ? 6 : ($bits === 32 ? 5 : 4))) * $size);
                $bit = $off & ($bits - 1);
            } else {
                $addr = 0;
                $bit = $off & ($bits - 1);
            }
        }
        $v = $i[4] ? $this->load($addr, $size) : $this->getReg($i[5], $size);
        $cf = ($v >> $bit) & 1;
        $this->fop = self::F_RAW;
        $this->fraw = ($flags & ~1) | $cf;
        $op = $i[10];
        if ($op === 4) {
            return;
        }
        $m = 1 << $bit;
        $nv = match ($op) {
            5 => $v | $m,
            6 => $v & ~$m,
            default => $v ^ $m,
        };
        $nv &= Arith::MASK[$size];
        if ($i[4]) {
            $this->store($addr, $size, $nv);
        } else {
            $this->setReg($i[5], $size, $nv);
        }
    }

    /** @param array<int, mixed> $i */
    private function bitScan(array $i): void
    {
        $size = $i[2];
        $bits = $size << 3;
        $v = $this->readRm($i, $size);
        $op = $i[10];
        $flags = $this->arithFlags();
        if ($op <= 1) {
            if ($v === 0) {
                // Zero source: the destination is left untouched (no 32-bit zero-extension either).
                $this->fop = self::F_RAW;
                $this->fraw = $flags | self::ZF;
                return;
            }
            $idx = $op === 0 ? self::lowestBit($v) : self::highestBit($v);
            $this->setReg($i[3], $size, $idx);
            $this->fop = self::F_RAW;
            $this->fraw = $flags & ~self::ZF;
            return;
        }
        if ($v === 0) {
            $res = $bits;
        } else {
            $res = $op === 2 ? self::lowestBit($v) : $bits - 1 - self::highestBit($v);
        }
        $this->setReg($i[3], $size, $res);
        $this->fop = self::F_RAW;
        $this->fraw = ($flags & ~(self::CF | self::ZF)) | ($v === 0 ? self::CF : 0) | ($res === 0 ? self::ZF : 0);
    }

    private static function lowestBit(int $v): int
    {
        $n = 0;
        while ((($v >> $n) & 1) === 0) {
            $n++;
        }
        return $n;
    }

    private static function highestBit(int $v): int
    {
        if ($v < 0) {
            return 63;
        }
        $n = 0;
        while ($v > 1) {
            $v >>= 1;
            $n++;
        }
        return $n;
    }

    /** @param array<int, mixed> $i */
    private function doubleShift(array $i): void
    {
        $size = $i[2];
        $bits = $size << 3;
        $mask = Arith::MASK[$size];
        $count = ($i[9] >= 0 ? $i[9] : $this->r[1]) & ($bits === 64 ? 63 : 31);
        $addr = $i[4] ? $this->ea($i) : 0;
        $dst = $i[4] ? $this->load($addr, $size) : $this->getReg($i[5], $size);
        if ($count === 0) {
            if (!$i[4] && $size === 4) {
                $this->setReg($i[5], 4, $dst); // 32-bit destination is still zero-extended
            }
            return;
        }
        $src = $this->getReg($i[3], $size);
        if ($i[10] === 0) { // shld
            $res = (($dst << $count) | ($bits === 64 ? Arith::shr($src, $bits - $count) : $src >> ($bits - $count))) & $mask;
            $cf = ($bits === 64 ? Arith::shr($dst, $bits - $count) : $dst >> ($bits - $count)) & 1;
        } else { // shrd
            $res = (($bits === 64 ? Arith::shr($dst, $count) : $dst >> $count) | ($src << ($bits - $count))) & $mask;
            $cf = ($bits === 64 ? Arith::shr($dst, $count - 1) : $dst >> ($count - 1)) & 1;
        }
        $of = ((($res ^ $dst) >> ($bits - 1)) & 1);
        $this->setResultFlags($res, $bits, $cf, $of);
        if ($i[4]) {
            $this->store($addr, $size, $res);
        } else {
            $this->setReg($i[5], $size, $res);
        }
    }

    /** @param array<int, mixed> $i */
    private function stringOp(array $i): void
    {
        $size = $i[2];
        $kind = $i[10] & 0xF;
        $rep = $i[10] >> 4;
        $step = $this->df ? -$size : $size;
        if ($rep === 0) {
            $this->stringStep($kind, $size, $step);
            return;
        }
        $count = $this->r[1];
        if ($count === 0) {
            return;
        }
        // Bulk paths for the forward, non-overlapping cases.
        if (!$this->df && $count > 0) {
            if ($kind === Op::S_STOS) {
                $len = $count * $size;
                $pat = match ($size) {
                    1 => chr($this->r[0] & 0xFF),
                    2 => pack('v', $this->r[0]),
                    4 => pack('V', $this->r[0]),
                    default => pack('P', $this->r[0]),
                };
                $this->mem->writeBytes($this->r[7], str_repeat($pat, $count));
                $this->r[7] += $len;
                $this->r[1] = 0;
                return;
            }
            if ($kind === Op::S_MOVS) {
                $len = $count * $size;
                $src = $this->r[6];
                $dst = $this->r[7];
                if ($dst <= $src || $dst >= $src + $len) {
                    $this->mem->writeBytes($dst, $this->mem->readBytes($src, $len));
                    $this->r[6] += $len;
                    $this->r[7] += $len;
                    $this->r[1] = 0;
                    return;
                }
            }
            if ($kind === Op::S_SCAS && $size === 1 && $rep === 2) {
                $this->repneScasb($count);
                return;
            }
        }
        while ($count !== 0) {
            $this->stringStep($kind, $size, $step);
            $count--;
            $this->r[1] = $count;
            if ($kind === Op::S_SCAS || $kind === Op::S_CMPS) {
                $zf = $this->fr === 0;
                if (($rep === 1 && !$zf) || ($rep === 2 && $zf)) {
                    break;
                }
            }
        }
    }

    private function stringStep(int $kind, int $size, int $step): void
    {
        $r = &$this->r;
        switch ($kind) {
            case Op::S_MOVS:
                $this->store($r[7], $size, $this->load($r[6], $size));
                $r[6] += $step;
                $r[7] += $step;
                return;
            case Op::S_STOS:
                $this->store($r[7], $size, $r[0]);
                $r[7] += $step;
                return;
            case Op::S_LODS:
                $this->setReg(0, $size, $this->load($r[6], $size));
                $r[6] += $step;
                return;
            case Op::S_SCAS:
                $this->alu(7, $this->getReg(0, $size), $this->load($r[7], $size), $size);
                $r[7] += $step;
                return;
            default: // CMPS
                $this->alu(7, $this->load($r[6], $size), $this->load($r[7], $size), $size);
                $r[6] += $step;
                $r[7] += $step;
        }
    }

    /** repne scasb, forward: find AL within RCX bytes at RDI. */
    private function repneScasb(int $count): void
    {
        $al = $this->r[0] & 0xFF;
        $needle = chr($al);
        $addr = $this->r[7];
        $done = 0;
        while ($done < $count) {
            $chunk = min($count - $done, 4096 - (($addr + $done) & 4095));
            $bytes = $this->mem->readBytes($addr + $done, $chunk);
            $pos = strpos($bytes, $needle);
            if ($pos !== false) {
                $done += $pos + 1;
                $this->r[1] = $count - $done;
                $this->r[7] = $addr + $done;
                $this->alu(7, $al, $al, 1);
                return;
            }
            $done += $chunk;
        }
        $last = $this->mem->read8($addr + $count - 1);
        $this->r[1] = 0;
        $this->r[7] = $addr + $count;
        $this->alu(7, $al, $last, 1);
    }

    // ---------------------------------------------------------------- SSE

    /** @param array<int, mixed> $i */
    private function sse(array $i): void
    {
        $x = &$this->xmm;
        $d = $i[3] << 1; // destination xmm (ModRM.reg)
        $op = $i[10];
        switch ($op) {
            case Sse::MOVDQU_LOAD:
                [$lo, $hi] = $this->readXmmRm($i);
                $x[$d] = $lo;
                $x[$d + 1] = $hi;
                return;
            case Sse::MOVDQU_STORE:
                if ($i[4]) {
                    $a = $this->ea($i);
                    $this->store($a, 8, $x[$d]);
                    $this->store($a + 8, 8, $x[$d + 1]);
                } else {
                    $s = $i[5] << 1;
                    $x[$s] = $x[$d];
                    $x[$s + 1] = $x[$d + 1];
                }
                return;
            case Sse::MOVQ_LOAD:
                $x[$d] = $i[4] ? $this->load($this->ea($i), 8) : $x[$i[5] << 1];
                $x[$d + 1] = 0;
                return;
            case Sse::MOVQ_STORE:
                if ($i[4]) {
                    $this->store($this->ea($i), 8, $x[$d]);
                } else {
                    $x[$i[5] << 1] = $x[$d];
                    $x[($i[5] << 1) + 1] = 0;
                }
                return;
            case Sse::MOVD_TO_XMM:
                $x[$d] = $this->readRm($i, $i[2]);
                $x[$d + 1] = 0;
                return;
            case Sse::MOVD_FROM_XMM:
                $this->writeRm($i, $i[2], $i[2] === 8 ? $x[$d] : $x[$d] & 0xFFFFFFFF);
                return;
            case Sse::MOVSD_LOAD:
                if ($i[4]) {
                    $x[$d] = $this->load($this->ea($i), 8);
                    $x[$d + 1] = 0;
                } else {
                    $x[$d] = $x[$i[5] << 1];
                }
                return;
            case Sse::MOVSD_STORE:
                if ($i[4]) {
                    $this->store($this->ea($i), 8, $x[$d]);
                } else {
                    $x[$i[5] << 1] = $x[$d];
                }
                return;
            case Sse::PMOVMSKB:
                $s = $i[5] << 1;
                $m = 0;
                for ($k = 0; $k < 8; $k++) {
                    $m |= (($x[$s] >> ($k * 8 + 7)) & 1) << $k;
                    $m |= (($x[$s + 1] >> ($k * 8 + 7)) & 1) << ($k + 8);
                }
                $this->setReg($i[3], $i[2] === 8 ? 8 : 4, $m);
                return;
            case Sse::UCOMISD:
                $a = Arith::f64($x[$d]);
                $b = Arith::f64($i[4] ? $this->load($this->ea($i), 8) : $x[$i[5] << 1]);
                if (is_nan($a) || is_nan($b)) {
                    $f = self::ZF | self::PF | self::CF;
                } elseif ($a < $b) {
                    $f = self::CF;
                } elseif ($a == $b) {
                    $f = self::ZF;
                } else {
                    $f = 0;
                }
                $this->fop = self::F_RAW;
                $this->fraw = $f;
                return;
            case Sse::CVTSI2SD:
                $v = $this->readRm($i, $i[2]);
                if ($i[2] === 4) {
                    $v = Arith::sext($v, 32);
                }
                $x[$d] = Arith::bits64((float) $v);
                return;
            case Sse::CVTTSD2SI:
            case Sse::CVTSD2SI:
                $f = Arith::f64($i[4] ? $this->load($this->ea($i), 8) : $x[$i[5] << 1]);
                if ($op === Sse::CVTSD2SI && is_finite($f)) {
                    // Round half to even (MXCSR default); PHP's round() pre-rounds and is not exact.
                    $fl = floor($f);
                    $diff = $f - $fl;
                    if ($diff > 0.5 || ($diff === 0.5 && fmod($fl, 2.0) !== 0.0)) {
                        $fl += 1.0;
                    }
                    $f = $fl;
                }
                $sz = $i[2];
                $limit = $sz === 8 ? 9.2233720368547758E18 : 2147483648.0;
                if (is_nan($f) || $f >= $limit || $f < -$limit) {
                    $v = $sz === 8 ? PHP_INT_MIN : 0x80000000;
                } else {
                    $v = (int) $f;
                }
                $this->setReg($i[3], $sz, $v & Arith::MASK[$sz]);
                return;
            case Sse::ADDSD:
            case Sse::SUBSD:
            case Sse::MULSD:
            case Sse::DIVSD:
            case Sse::SQRTSD:
                $b = Arith::f64($i[4] ? $this->load($this->ea($i), 8) : $x[$i[5] << 1]);
                $a = Arith::f64($x[$d]);
                $res = match ($op) {
                    Sse::ADDSD => $a + $b,
                    Sse::SUBSD => $a - $b,
                    Sse::MULSD => $a * $b,
                    Sse::DIVSD => fdiv($a, $b),
                    default => sqrt($b),
                };
                $x[$d] = Arith::bits64($res);
                return;
        }
        // Packed integer operations on 128 bits.
        [$slo, $shi] = $this->readXmmRm($i);
        $dlo = $x[$d];
        $dhi = $x[$d + 1];
        switch ($op) {
            case Sse::PXOR:
                $x[$d] = $dlo ^ $slo;
                $x[$d + 1] = $dhi ^ $shi;
                return;
            case Sse::PAND:
                $x[$d] = $dlo & $slo;
                $x[$d + 1] = $dhi & $shi;
                return;
            case Sse::POR:
                $x[$d] = $dlo | $slo;
                $x[$d + 1] = $dhi | $shi;
                return;
            case Sse::PANDN:
                $x[$d] = ~$dlo & $slo;
                $x[$d + 1] = ~$dhi & $shi;
                return;
            case Sse::PUNPCKLQDQ:
                $x[$d + 1] = $slo;
                return;
            case Sse::PSHUFD:
                $dw = [$slo & 0xFFFFFFFF, ($slo >> 32) & 0xFFFFFFFF, $shi & 0xFFFFFFFF, ($shi >> 32) & 0xFFFFFFFF];
                $imm = $i[9];
                $x[$d] = $dw[$imm & 3] | ($dw[($imm >> 2) & 3] << 32);
                $x[$d + 1] = $dw[($imm >> 4) & 3] | ($dw[($imm >> 6) & 3] << 32);
                return;
        }
        $db = unpack('C16', pack('P2', $dlo, $dhi));
        $sb = unpack('C16', pack('P2', $slo, $shi));
        $out = [];
        switch ($op) {
            case Sse::PCMPEQB:
                for ($k = 1; $k <= 16; $k++) {
                    $out[] = $db[$k] === $sb[$k] ? 0xFF : 0;
                }
                break;
            case Sse::PCMPGTB:
                for ($k = 1; $k <= 16; $k++) {
                    $out[] = Arith::sext($db[$k], 8) > Arith::sext($sb[$k], 8) ? 0xFF : 0;
                }
                break;
            case Sse::PMINUB:
                for ($k = 1; $k <= 16; $k++) {
                    $out[] = min($db[$k], $sb[$k]);
                }
                break;
            case Sse::PSUBB:
                for ($k = 1; $k <= 16; $k++) {
                    $out[] = ($db[$k] - $sb[$k]) & 0xFF;
                }
                break;
            case Sse::PADDB:
                for ($k = 1; $k <= 16; $k++) {
                    $out[] = ($db[$k] + $sb[$k]) & 0xFF;
                }
                break;
            case Sse::PCMPEQD:
                for ($k = 1; $k <= 16; $k += 4) {
                    $eq = $db[$k] === $sb[$k] && $db[$k + 1] === $sb[$k + 1] && $db[$k + 2] === $sb[$k + 2] && $db[$k + 3] === $sb[$k + 3];
                    array_push($out, ...array_fill(0, 4, $eq ? 0xFF : 0));
                }
                break;
            case Sse::PUNPCKLBW:
                for ($k = 1; $k <= 8; $k++) {
                    $out[] = $db[$k];
                    $out[] = $sb[$k];
                }
                break;
            case Sse::PUNPCKLWD:
                for ($k = 1; $k <= 8; $k += 2) {
                    array_push($out, $db[$k], $db[$k + 1], $sb[$k], $sb[$k + 1]);
                }
                break;
            default:
                throw new CpuFault('unsupported SSE operation ' . $op, $this);
        }
        $q = unpack('P2', pack('C16', ...$out));
        $x[$d] = $q[1];
        $x[$d + 1] = $q[2];
    }

    /**
     * @param array<int, mixed> $i
     * @return array{int, int}
     */
    private function readXmmRm(array $i): array
    {
        if ($i[4]) {
            $a = $this->ea($i);
            return [$this->load($a, 8), $this->load($a + 8, 8)];
        }
        $s = $i[5] << 1;
        return [$this->xmm[$s], $this->xmm[$s + 1]];
    }
}
