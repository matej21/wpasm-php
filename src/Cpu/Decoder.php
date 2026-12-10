<?php

declare(strict_types=1);

namespace WpasmPhp\Cpu;

use WpasmPhp\Memory\Memory;
use WpasmPhp\Memory\MemoryFault;

/**
 * x86-64 machine code decoder for the subset used by the target (see docs/analysis/INVENTORY.md).
 *
 * Produces Op::I_* arrays; it never executes anything. Unknown encodings decode to Op::UD so
 * the fault is raised only if the instruction is actually reached.
 */
final class Decoder
{
    private string $b = '';
    private int $p = 0;
    private int $rex = 0;

    public function __construct(private readonly Memory $mem)
    {
    }

    /** @return array<int, mixed> */
    public function decode(int $rip): array
    {
        $page = $rip >> Memory::PAGE_SHIFT;
        if (!isset($this->mem->prot[$page]) || ($this->mem->prot[$page] & Memory::PROT_EXEC) === 0) {
            throw new MemoryFault($rip, 'execute');
        }
        // Fetch up to 15 bytes, stopping at the end of executable memory.
        $avail = Memory::PAGE_SIZE - ($rip & Memory::PAGE_MASK);
        if ($avail < 15 && isset($this->mem->prot[$page + 1]) && ($this->mem->prot[$page + 1] & Memory::PROT_EXEC) !== 0) {
            $avail = 15;
        }
        $this->b = $this->mem->readBytes($rip, min(15, $avail)) . str_repeat("\xF4", 16);
        $this->p = 0;
        try {
            return $this->decodeOne($rip);
        } catch (DecodeError $e) {
            return $this->ud($rip, $e->getMessage());
        }
    }

    private function byte(): int
    {
        return ord($this->b[$this->p++]);
    }

    private function imm8s(): int
    {
        $v = ord($this->b[$this->p++]);
        return $v >= 0x80 ? $v - 0x100 : $v;
    }

    private function imm16(): int
    {
        $v = unpack('v', $this->b, $this->p)[1];
        $this->p += 2;
        return $v;
    }

    private function imm32s(): int
    {
        $v = unpack('V', $this->b, $this->p)[1];
        $this->p += 4;
        return $v >= 0x80000000 ? $v - 0x100000000 : $v;
    }

    private function imm64(): int
    {
        $v = unpack('P', $this->b, $this->p)[1];
        $this->p += 8;
        return $v;
    }

    /** Immediate of an operand size: 8-bit, 16-bit, or 32-bit sign-extended for 32/64-bit operands. */
    private function immOfSize(int $size): int
    {
        return match ($size) {
            1 => ord($this->b[$this->p++]),
            2 => $this->imm16(),
            4 => $this->imm32s() & 0xFFFFFFFF,
            default => $this->imm32s(),
        };
    }

    /** Masks a sign-extended immediate to the operand size (64-bit stays signed). */
    private static function maskImm(int $v, int $size): int
    {
        return match ($size) {
            1 => $v & 0xFF,
            2 => $v & 0xFFFF,
            4 => $v & 0xFFFFFFFF,
            default => $v,
        };
    }

    /** Byte register number for a ModRM/opcode register field. */
    private function byteReg(int $n): int
    {
        if ($this->rex === 0 && $n >= 4 && $n <= 7) {
            return 16 + $n - 4;
        }
        return $n;
    }

    /**
     * Parses ModRM (+SIB, displacement) into $i. Returns the raw ModRM.reg (without REX.R).
     *
     * @param array<int, mixed> $i
     */
    private function modrm(array &$i, bool $byteOperands = false): int
    {
        $m = $this->byte();
        $mod = $m >> 6;
        $reg = ($m >> 3) & 7;
        $rm = $m & 7;
        $regFull = $reg | (($this->rex & 4) << 1);
        $i[Op::I_REG] = $byteOperands ? $this->byteReg($regFull) : $regFull;
        if ($mod === 3) {
            $rmFull = $rm | (($this->rex & 1) << 3);
            $i[Op::I_MEM] = false;
            $i[Op::I_RM] = $byteOperands ? $this->byteReg($rmFull) : $rmFull;
            return $reg;
        }
        $i[Op::I_MEM] = true;
        $base = -1;
        $index = -1;
        $scale = 0;
        $disp = 0;
        $ripRel = false;
        if ($rm === 4) {
            $sib = $this->byte();
            $scale = $sib >> 6;
            $idx = (($sib >> 3) & 7) | (($this->rex & 2) << 2);
            if ($idx !== 4) {
                $index = $idx;
            }
            $b = $sib & 7;
            if ($b === 5 && $mod === 0) {
                $disp = $this->imm32s();
            } else {
                $base = $b | (($this->rex & 1) << 3);
            }
        } elseif ($rm === 5 && $mod === 0) {
            $ripRel = true;
            $disp = $this->imm32s();
        } else {
            $base = $rm | (($this->rex & 1) << 3);
        }
        if ($mod === 1) {
            $disp = $this->imm8s();
        } elseif ($mod === 2) {
            $disp = $this->imm32s();
        }
        $i[Op::I_RM] = $base;
        $i[Op::I_IDX] = $index;
        $i[Op::I_SCALE] = $scale;
        $i[Op::I_DISP] = $disp;
        $i[Op::I_IMM] = $ripRel ? 'rip' : 0; // fixed up once the length is known
        return $reg;
    }

    /** @return array<int, mixed> */
    private function blank(int $rip): array
    {
        return [Op::NOP, 0, 8, 0, false, -1, -1, 0, 0, 0, 0, $rip, 0, false];
    }

    /** @return array<int, mixed> */
    private function ud(int $rip, string $why): array
    {
        $i = $this->blank($rip);
        $i[Op::I_OP] = Op::UD;
        $i[Op::I_NEXT] = $rip + 1;
        $i[Op::I_X] = $why;
        return $i;
    }

    /** @return array<int, mixed> */
    private function decodeOne(int $rip): array
    {
        $i = $this->blank($rip);
        $opsize16 = false;
        $rep = 0;
        $seg = 0;
        $addr32 = false;
        $this->rex = 0;
        while (true) {
            $c = ord($this->b[$this->p]);
            if ($c === 0x66) {
                $opsize16 = true;
            } elseif ($c === 0xF3) {
                $rep = 1;
            } elseif ($c === 0xF2) {
                $rep = 2;
            } elseif ($c === 0xF0 || $c === 0x2E || $c === 0x3E || $c === 0x26 || $c === 0x36) {
                // LOCK is a no-op for a single-threaded guest; CS/DS/ES/SS overrides are ignored in 64-bit mode.
            } elseif ($c === 0x64 || $c === 0x65) {
                $seg = $c;
            } elseif ($c === 0x67) {
                $addr32 = true;
            } else {
                break;
            }
            $this->p++;
            if ($this->p > 14) {
                throw new DecodeError('too many prefixes');
            }
        }
        $c = ord($this->b[$this->p]);
        if ($c >= 0x40 && $c <= 0x4F) {
            $this->rex = $c;
            $this->p++;
        }
        $rexW = ($this->rex & 8) !== 0;
        $size = $rexW ? 8 : ($opsize16 ? 2 : 4);
        $i[Op::I_SEG] = $seg;
        $i[Op::I_ADDR32] = $addr32;
        $op = $this->byte();

        if ($op === 0x0F) {
            $this->decode0F($i, $size, $rep, $opsize16);
        } elseif ($op < 0x40 && ($op & 7) < 6) {
            // Group-1 ALU: 00-05 add, 08-0D or, 10-15 adc, 18-1D sbb, 20-25 and, 28-2D sub, 30-35 xor, 38-3D cmp.
            $alu = $op >> 3;
            $form = $op & 7;
            $i[Op::I_X] = $alu;
            if ($form === 0 || $form === 1) {
                $i[Op::I_SIZE] = $form === 0 ? 1 : $size;
                $this->modrm($i, $form === 0);
                $i[Op::I_OP] = Op::ALU_RM_R;
            } elseif ($form === 2 || $form === 3) {
                $i[Op::I_SIZE] = $form === 2 ? 1 : $size;
                $this->modrm($i, $form === 2);
                $i[Op::I_OP] = Op::ALU_R_RM;
            } else {
                $sz = $form === 4 ? 1 : $size;
                $i[Op::I_SIZE] = $sz;
                $i[Op::I_MEM] = false;
                $i[Op::I_RM] = 0;
                $i[Op::I_IMM] = $this->immOfSize($sz);
                $i[Op::I_OP] = Op::ALU_RM_IMM;
            }
        } elseif ($op >= 0x50 && $op <= 0x57) {
            $i[Op::I_OP] = Op::PUSH_R;
            $i[Op::I_REG] = ($op & 7) | (($this->rex & 1) << 3);
            $i[Op::I_SIZE] = $opsize16 ? 2 : 8;
        } elseif ($op >= 0x58 && $op <= 0x5F) {
            $i[Op::I_OP] = Op::POP_R;
            $i[Op::I_REG] = ($op & 7) | (($this->rex & 1) << 3);
            $i[Op::I_SIZE] = $opsize16 ? 2 : 8;
        } elseif ($op === 0x63) {
            $i[Op::I_OP] = Op::MOVSX;
            $i[Op::I_SIZE] = $size;
            $i[Op::I_X] = 4;
            $this->modrm($i);
        } elseif ($op === 0x68 || $op === 0x6A) {
            $i[Op::I_OP] = Op::PUSH_IMM;
            $i[Op::I_SIZE] = $opsize16 ? 2 : 8;
            $i[Op::I_IMM] = $op === 0x6A ? $this->imm8s() : ($opsize16 ? $this->imm16() : $this->imm32s());
        } elseif ($op === 0x69 || $op === 0x6B) {
            $i[Op::I_OP] = Op::IMUL3;
            $i[Op::I_SIZE] = $size;
            $this->modrm($i);
            $imm = $op === 0x6B ? $this->imm8s() : ($size === 2 ? $this->imm16() : $this->imm32s());
            if ($size === 2 && $op === 0x69 && $imm >= 0x8000) {
                $imm -= 0x10000;
            }
            $i[Op::I_X] = $imm; // signed immediate
        } elseif ($op >= 0x70 && $op <= 0x7F) {
            $i[Op::I_OP] = Op::JCC;
            $i[Op::I_X] = $op & 0xF;
            $rel = $this->imm8s();
            $i[Op::I_IMM] = $rel; // fixed up below
        } elseif ($op >= 0x80 && $op <= 0x83) {
            $byteOp = $op === 0x80 || $op === 0x82;
            $sz = $byteOp ? 1 : $size;
            $i[Op::I_SIZE] = $sz;
            $i[Op::I_X] = $this->modrm($i, $byteOp);
            $imm = $op === 0x81 ? $this->immOfSize($sz) : self::maskImm($this->imm8s(), $sz);
            $i[Op::I_IMM] = $this->setImm($i, $imm);
            $i[Op::I_OP] = Op::ALU_RM_IMM;
        } elseif ($op === 0x84 || $op === 0x85) {
            $i[Op::I_SIZE] = $op === 0x84 ? 1 : $size;
            $this->modrm($i, $op === 0x84);
            $i[Op::I_OP] = Op::TEST_RM_R;
        } elseif ($op === 0x86 || $op === 0x87) {
            $i[Op::I_SIZE] = $op === 0x86 ? 1 : $size;
            $this->modrm($i, $op === 0x86);
            $i[Op::I_OP] = Op::XCHG;
        } elseif ($op >= 0x88 && $op <= 0x8B) {
            $byteOp = ($op & 1) === 0;
            $i[Op::I_SIZE] = $byteOp ? 1 : $size;
            $this->modrm($i, $byteOp);
            $i[Op::I_OP] = $op <= 0x89 ? Op::MOV_RM_R : Op::MOV_R_RM;
        } elseif ($op === 0x8D) {
            $i[Op::I_SIZE] = $size;
            $this->modrm($i);
            if (!$i[Op::I_MEM]) {
                throw new DecodeError('lea with register operand');
            }
            $i[Op::I_OP] = Op::LEA;
        } elseif ($op === 0x8F) {
            $i[Op::I_SIZE] = $opsize16 ? 2 : 8;
            if ($this->modrm($i) !== 0) {
                throw new DecodeError('8F /r with r != 0');
            }
            $i[Op::I_OP] = Op::POP_RM;
        } elseif ($op === 0x90 && $rep === 1) {
            $i[Op::I_OP] = Op::NOP; // pause
        } elseif ($op >= 0x90 && $op <= 0x97) {
            $r = ($op & 7) | (($this->rex & 1) << 3);
            if ($r === 0) {
                $i[Op::I_OP] = Op::NOP;
            } else {
                $i[Op::I_OP] = Op::XCHG;
                $i[Op::I_SIZE] = $size;
                $i[Op::I_REG] = 0;
                $i[Op::I_MEM] = false;
                $i[Op::I_RM] = $r;
            }
        } elseif ($op === 0x98) {
            $i[Op::I_OP] = Op::CBW;
            $i[Op::I_SIZE] = $size;
        } elseif ($op === 0x99) {
            $i[Op::I_OP] = Op::CWD;
            $i[Op::I_SIZE] = $size;
        } elseif ($op === 0x9C) {
            $i[Op::I_OP] = Op::PUSHF;
        } elseif ($op === 0x9D) {
            $i[Op::I_OP] = Op::POPF;
        } elseif ($op === 0xA8 || $op === 0xA9) {
            $sz = $op === 0xA8 ? 1 : $size;
            $i[Op::I_SIZE] = $sz;
            $i[Op::I_MEM] = false;
            $i[Op::I_RM] = 0;
            $i[Op::I_IMM] = $this->immOfSize($sz);
            $i[Op::I_OP] = Op::TEST_RM_IMM;
        } elseif (($op >= 0xA4 && $op <= 0xA7) || ($op >= 0xAA && $op <= 0xAF)) {
            $kind = match ($op & 0xFE) {
                0xA4 => Op::S_MOVS,
                0xA6 => Op::S_CMPS,
                0xAA => Op::S_STOS,
                0xAC => Op::S_LODS,
                default => Op::S_SCAS,
            };
            $i[Op::I_OP] = Op::STRING;
            $i[Op::I_SIZE] = ($op & 1) === 0 ? 1 : $size;
            $i[Op::I_X] = $kind | ($rep << 4);
        } elseif ($op >= 0xB0 && $op <= 0xB7) {
            $i[Op::I_OP] = Op::MOV_R_IMM;
            $i[Op::I_SIZE] = 1;
            $i[Op::I_REG] = $this->byteReg(($op & 7) | (($this->rex & 1) << 3));
            $i[Op::I_IMM] = $this->byte();
        } elseif ($op >= 0xB8 && $op <= 0xBF) {
            $i[Op::I_OP] = Op::MOV_R_IMM;
            $i[Op::I_SIZE] = $size;
            $i[Op::I_REG] = ($op & 7) | (($this->rex & 1) << 3);
            $i[Op::I_IMM] = match ($size) {
                8 => $this->imm64(),
                4 => $this->imm32s() & 0xFFFFFFFF,
                default => $this->imm16(),
            };
        } elseif ($op === 0xC0 || $op === 0xC1 || ($op >= 0xD0 && $op <= 0xD3)) {
            $byteOp = ($op & 1) === 0;
            $i[Op::I_SIZE] = $byteOp ? 1 : $size;
            $i[Op::I_X] = $this->modrm($i, $byteOp);
            $count = match ($op) {
                0xC0, 0xC1 => $this->byte(),
                0xD0, 0xD1 => 1,
                default => -1,
            };
            $i[Op::I_IMM] = $this->setImm($i, $count);
            $i[Op::I_OP] = Op::SHIFT;
        } elseif ($op === 0xC2 || $op === 0xC3) {
            $i[Op::I_OP] = Op::RET;
            $i[Op::I_IMM] = $op === 0xC2 ? $this->imm16() : 0;
        } elseif ($op === 0xC6 || $op === 0xC7) {
            $byteOp = $op === 0xC6;
            $sz = $byteOp ? 1 : $size;
            $i[Op::I_SIZE] = $sz;
            if ($this->modrm($i, $byteOp) !== 0) {
                throw new DecodeError(sprintf('%02X /r with r != 0', $op));
            }
            $i[Op::I_IMM] = $this->setImm($i, $this->immOfSize($sz));
            $i[Op::I_OP] = Op::MOV_RM_IMM;
        } elseif ($op === 0xC9) {
            $i[Op::I_OP] = Op::LEAVE;
        } elseif ($op === 0xE8 || $op === 0xE9 || $op === 0xEB) {
            $i[Op::I_OP] = $op === 0xE8 ? Op::CALL : Op::JMP;
            $i[Op::I_IMM] = $op === 0xEB ? $this->imm8s() : $this->imm32s();
        } elseif ($op === 0xF4) {
            $i[Op::I_OP] = Op::HLT;
        } elseif ($op === 0xF5) {
            $i[Op::I_OP] = Op::CMC;
        } elseif ($op === 0xF6 || $op === 0xF7) {
            $byteOp = $op === 0xF6;
            $sz = $byteOp ? 1 : $size;
            $i[Op::I_SIZE] = $sz;
            $sub = $this->modrm($i, $byteOp);
            if ($sub === 0 || $sub === 1) {
                $i[Op::I_IMM] = $this->setImm($i, $this->immOfSize($sz));
                $i[Op::I_OP] = Op::TEST_RM_IMM;
            } elseif ($sub === 2) {
                $i[Op::I_OP] = Op::NOT;
            } elseif ($sub === 3) {
                $i[Op::I_OP] = Op::NEG;
            } else {
                $i[Op::I_OP] = Op::MUL1;
                $i[Op::I_X] = $sub;
            }
        } elseif ($op === 0xF8) {
            $i[Op::I_OP] = Op::CLC;
        } elseif ($op === 0xF9) {
            $i[Op::I_OP] = Op::STC;
        } elseif ($op === 0xFC) {
            $i[Op::I_OP] = Op::CLD;
        } elseif ($op === 0xFD) {
            $i[Op::I_OP] = Op::STD;
        } elseif ($op === 0xFE || $op === 0xFF) {
            $byteOp = $op === 0xFE;
            $sz = $byteOp ? 1 : $size;
            $i[Op::I_SIZE] = $sz;
            $sub = $this->modrm($i, $byteOp);
            if ($sub <= 1) {
                $i[Op::I_OP] = Op::INCDEC;
                $i[Op::I_X] = $sub;
            } elseif ($byteOp) {
                throw new DecodeError("FE /$sub");
            } elseif ($sub === 2) {
                $i[Op::I_OP] = Op::CALL_RM;
                $i[Op::I_SIZE] = 8;
            } elseif ($sub === 4) {
                $i[Op::I_OP] = Op::JMP_RM;
                $i[Op::I_SIZE] = 8;
            } elseif ($sub === 6) {
                $i[Op::I_OP] = Op::PUSH_RM;
                $i[Op::I_SIZE] = $opsize16 ? 2 : 8;
            } else {
                throw new DecodeError("FF /$sub");
            }
        } else {
            throw new DecodeError(sprintf('opcode %02X', $op));
        }

        $next = $rip + $this->p;
        $i[Op::I_NEXT] = $next;
        if ($i[Op::I_IMM] === 'rip') {
            $i[Op::I_IMM] = 0;
            $i[Op::I_DISP] += $next;
        } elseif (is_array($i[Op::I_IMM])) {
            // setImm() deferred an immediate behind a RIP-relative operand.
            [$imm] = $i[Op::I_IMM];
            $i[Op::I_IMM] = $imm;
            if ($i[Op::I_RIPFIX] ?? false) {
                $i[Op::I_DISP] += $next;
            }
        }
        unset($i[Op::I_RIPFIX]);
        $op0 = $i[Op::I_OP];
        if ($op0 === Op::JCC || $op0 === Op::JMP || $op0 === Op::CALL) {
            $i[Op::I_IMM] = $next + $i[Op::I_IMM];
        }
        return $this->specialise($i);
    }

    /**
     * Stores an immediate decoded after ModRM. When the ModRM operand was RIP-relative, the
     * displacement fix-up must still happen at the end, so remember it.
     *
     * @param array<int, mixed> $i
     * @return int|array{int}
     */
    private function setImm(array &$i, int $imm): int|array
    {
        if ($i[Op::I_IMM] === 'rip') {
            $i[Op::I_RIPFIX] = true;
            return [$imm];
        }
        return $imm;
    }

    /**
     * @param array<int, mixed> $i
     * @return array<int, mixed>
     */
    private function specialise(array $i): array
    {
        if ($i[Op::I_SEG] !== 0 || $i[Op::I_ADDR32]) {
            return $i;
        }
        $op = $i[Op::I_OP];
        if ($i[Op::I_SIZE] === 8) {
            if ($op === Op::MOV_R_RM) {
                $i[Op::I_OP] = $i[Op::I_MEM] ? Op::MOV_LOAD64 : Op::MOV_RR64;
            } elseif ($op === Op::MOV_RM_R) {
                if ($i[Op::I_MEM]) {
                    $i[Op::I_OP] = Op::MOV_STORE64;
                } else {
                    // mov rm, reg  ==  mov reg', rm' with swapped roles.
                    $i[Op::I_OP] = Op::MOV_RR64;
                    [$i[Op::I_REG], $i[Op::I_RM]] = [$i[Op::I_RM], $i[Op::I_REG]];
                }
            } elseif ($op === Op::LEA) {
                $i[Op::I_OP] = Op::LEA64;
            }
        }
        $size = $i[Op::I_SIZE];
        if ($op === Op::SSE && $i[Op::I_MEM] && ($i[Op::I_X] === Sse::MOVDQU_LOAD || $i[Op::I_X] === Sse::MOVDQU_STORE)) {
            $i[Op::I_OP] = $i[Op::I_X] === Sse::MOVDQU_LOAD ? Op::MOVDQU_LOAD_M : Op::MOVDQU_STORE_M;
            return $i;
        }
        if ($size === 1 && $i[Op::I_MEM]) {
            if ($op === Op::MOV_R_RM && $i[Op::I_REG] < 16) {
                $i[Op::I_OP] = Op::MOV_LOAD8;
            } elseif ($op === Op::MOV_RM_R) {
                $i[Op::I_OP] = Op::MOV_STORE8;
            }
            return $i;
        }
        if ($size !== 4 && $size !== 8) {
            return $i;
        }
        if ($size === 4 && $i[Op::I_MEM]) {
            if ($op === Op::MOV_R_RM) {
                $i[Op::I_OP] = Op::MOV_LOAD32;
                return $i;
            }
            if ($op === Op::MOV_RM_R) {
                $i[Op::I_OP] = Op::MOV_STORE32;
                return $i;
            }
        }
        if ($op === Op::IMUL2 && $size === 8 && !$i[Op::I_MEM]) {
            $i[Op::I_OP] = Op::IMUL_RR64;
            return $i;
        }
        if ($op === Op::SHIFT && !$i[Op::I_MEM] && $i[Op::I_IMM] > 0 && in_array($i[Op::I_X], [4, 5, 6, 7], true)
            && ($i[Op::I_IMM] & ($size === 8 ? 63 : 31)) !== 0) {
            $i[Op::I_OP] = Op::SHIFT_RI;
            $i[Op::I_IMM] &= $size === 8 ? 63 : 31;
            return $i;
        }
        // ADC/SBB need the carry-in and stay on the generic path.
        $plainAlu = $op === Op::ALU_RM_R || $op === Op::ALU_R_RM || $op === Op::ALU_RM_IMM;
        if ($plainAlu && ($i[Op::I_X] === Op::ADC || $i[Op::I_X] === Op::SBB)) {
            return $i;
        }
        if ($op === Op::ALU_RM_R && !$i[Op::I_MEM]) {
            $i[Op::I_OP] = Op::ALU_RR;
        } elseif ($op === Op::ALU_R_RM && $i[Op::I_MEM]) {
            $i[Op::I_OP] = Op::ALU_R_M;
        } elseif ($op === Op::ALU_R_RM && !$i[Op::I_MEM]) {
            // Normalise to destination in I_RM, source in I_REG.
            $i[Op::I_OP] = Op::ALU_RR;
            [$i[Op::I_REG], $i[Op::I_RM]] = [$i[Op::I_RM], $i[Op::I_REG]];
        } elseif ($op === Op::ALU_RM_IMM) {
            if (!$i[Op::I_MEM]) {
                $i[Op::I_OP] = Op::ALU_RI;
            } elseif ($i[Op::I_X] === Op::CMP) {
                $i[Op::I_OP] = Op::CMP_MI;
            }
        } elseif ($op === Op::TEST_RM_R && !$i[Op::I_MEM]) {
            $i[Op::I_OP] = Op::TEST_RR;
        } elseif ($op === Op::INCDEC && !$i[Op::I_MEM]) {
            $i[Op::I_OP] = Op::INCDEC_R;
        } elseif ($op === Op::MOVZX && $i[Op::I_MEM] && $i[Op::I_X] === 1) {
            $i[Op::I_OP] = Op::MOVZX8_LOAD;
        }
        return $i;
    }

    /** @param array<int, mixed> $i */
    private function decode0F(array &$i, int $size, int $rep, bool $opsize16): void
    {
        $op = $this->byte();
        if ($op === 0x05) {
            $i[Op::I_OP] = Op::SYSCALL;
        } elseif ($op === 0x0B) {
            $i[Op::I_OP] = Op::UD;
            $i[Op::I_X] = 'ud2';
        } elseif ($op === 0x1F || $op === 0x18) {
            $this->modrm($i); // multi-byte nop / prefetch
            $i[Op::I_OP] = Op::NOP;
        } elseif ($op >= 0x40 && $op <= 0x4F) {
            $i[Op::I_SIZE] = $size;
            $this->modrm($i);
            $i[Op::I_OP] = Op::CMOV;
            $i[Op::I_X] = $op & 0xF;
        } elseif ($op >= 0x80 && $op <= 0x8F) {
            $i[Op::I_OP] = Op::JCC;
            $i[Op::I_X] = $op & 0xF;
            $i[Op::I_IMM] = $this->imm32s();
        } elseif ($op >= 0x90 && $op <= 0x9F) {
            $i[Op::I_SIZE] = 1;
            $this->modrm($i, true);
            $i[Op::I_OP] = Op::SETCC;
            $i[Op::I_X] = $op & 0xF;
        } elseif ($op === 0xA3 || $op === 0xAB || $op === 0xB3 || $op === 0xBB) {
            $i[Op::I_SIZE] = $size;
            $this->modrm($i);
            $i[Op::I_OP] = Op::BT;
            $i[Op::I_X] = match ($op) {
                0xA3 => 4,
                0xAB => 5,
                0xB3 => 6,
                default => 7,
            };
            $i[Op::I_IMM] = $this->setImm($i, -1);
        } elseif ($op === 0xBA) {
            $i[Op::I_SIZE] = $size;
            $sub = $this->modrm($i);
            if ($sub < 4) {
                throw new DecodeError("0FBA /$sub");
            }
            $i[Op::I_OP] = Op::BT;
            $i[Op::I_X] = $sub;
            $i[Op::I_IMM] = $this->setImm($i, $this->byte());
        } elseif ($op === 0xA4 || $op === 0xA5 || $op === 0xAC || $op === 0xAD) {
            $i[Op::I_SIZE] = $size;
            $this->modrm($i);
            $i[Op::I_OP] = Op::SHLD;
            $i[Op::I_X] = $op >= 0xAC ? 1 : 0;
            $i[Op::I_IMM] = $this->setImm($i, ($op & 1) === 0 ? $this->byte() : -1);
        } elseif ($op === 0xAE) {
            $sub = $this->modrm($i);
            if (!$i[Op::I_MEM] && $sub >= 5) {
                $i[Op::I_OP] = Op::NOP; // lfence / mfence / sfence
            } else {
                throw new DecodeError("0FAE /$sub");
            }
        } elseif ($op === 0xAF) {
            $i[Op::I_SIZE] = $size;
            $this->modrm($i);
            $i[Op::I_OP] = Op::IMUL2;
        } elseif ($op === 0xB0 || $op === 0xB1) {
            $i[Op::I_SIZE] = $op === 0xB0 ? 1 : $size;
            $this->modrm($i, $op === 0xB0);
            $i[Op::I_OP] = Op::CMPXCHG;
        } elseif ($op === 0xC0 || $op === 0xC1) {
            $i[Op::I_SIZE] = $op === 0xC0 ? 1 : $size;
            $this->modrm($i, $op === 0xC0);
            $i[Op::I_OP] = Op::XADD;
        } elseif ($op === 0xB6 || $op === 0xB7 || $op === 0xBE || $op === 0xBF) {
            $i[Op::I_SIZE] = $size;
            $src = ($op & 1) === 0 ? 1 : 2;
            $this->modrm($i, false);
            if ($src === 1 && !$i[Op::I_MEM]) {
                $i[Op::I_RM] = $this->byteReg($i[Op::I_RM]);
            }
            $i[Op::I_OP] = $op <= 0xB7 ? Op::MOVZX : Op::MOVSX;
            $i[Op::I_X] = $src;
        } elseif ($op === 0xBC || $op === 0xBD) {
            $i[Op::I_SIZE] = $size;
            $this->modrm($i);
            $i[Op::I_OP] = Op::BSF;
            $i[Op::I_X] = ($op === 0xBD ? 1 : 0) + ($rep === 1 ? 2 : 0);
        } elseif ($op >= 0xC8 && $op <= 0xCF) {
            $i[Op::I_OP] = Op::BSWAP;
            $i[Op::I_SIZE] = $size;
            $i[Op::I_REG] = ($op & 7) | (($this->rex & 1) << 3);
        } else {
            $this->decodeSse($i, $op, $rep, $opsize16);
        }
    }

    /** @param array<int, mixed> $i */
    private function decodeSse(array &$i, int $op, int $rep, bool $p66): void
    {
        $rexW = ($this->rex & 8) !== 0;
        $sse = null;
        if ($op === 0x10 || $op === 0x11 || $op === 0x28 || $op === 0x29) {
            $load = $op === 0x10 || $op === 0x28;
            if ($rep === 2 && $op <= 0x11) {
                $sse = $load ? Sse::MOVSD_LOAD : Sse::MOVSD_STORE;
            } elseif ($rep === 0) {
                $sse = $load ? Sse::MOVDQU_LOAD : Sse::MOVDQU_STORE;
            }
        } elseif ($op === 0x6F && ($p66 || $rep === 1)) {
            $sse = Sse::MOVDQU_LOAD;
        } elseif ($op === 0x7F && ($p66 || $rep === 1)) {
            $sse = Sse::MOVDQU_STORE;
        } elseif ($op === 0x7E && $rep === 1) {
            $sse = Sse::MOVQ_LOAD;
        } elseif ($op === 0xD6 && $p66) {
            $sse = Sse::MOVQ_STORE;
        } elseif ($op === 0x6E && $p66) {
            $sse = Sse::MOVD_TO_XMM;
        } elseif ($op === 0x7E && $p66) {
            $sse = Sse::MOVD_FROM_XMM;
        } elseif ($p66) {
            $sse = match ($op) {
                0xEF, 0x57 => Sse::PXOR,
                0xDB, 0x54 => Sse::PAND,
                0xEB, 0x56 => Sse::POR,
                0xDF, 0x55 => Sse::PANDN,
                0x74 => Sse::PCMPEQB,
                0x76 => Sse::PCMPEQD,
                0x64 => Sse::PCMPGTB,
                0xD7 => Sse::PMOVMSKB,
                0x60 => Sse::PUNPCKLBW,
                0x61 => Sse::PUNPCKLWD,
                0x6C => Sse::PUNPCKLQDQ,
                0x70 => Sse::PSHUFD,
                0x2E, 0x2F => Sse::UCOMISD,
                0xF8 => Sse::PSUBB,
                0xFC => Sse::PADDB,
                0xDA => Sse::PMINUB,
                default => null,
            };
        } elseif ($rep === 2) {
            $sse = match ($op) {
                0x58 => Sse::ADDSD,
                0x59 => Sse::MULSD,
                0x5C => Sse::SUBSD,
                0x5E => Sse::DIVSD,
                0x51 => Sse::SQRTSD,
                0x2A => Sse::CVTSI2SD,
                0x2C => Sse::CVTTSD2SI,
                0x2D => Sse::CVTSD2SI,
                default => null,
            };
        } elseif ($rep === 0 && $op === 0x57) {
            $sse = Sse::PXOR; // xorps
        }
        if ($sse === null) {
            throw new DecodeError(sprintf('0F %02X (prefix %s)', $op, $p66 ? '66' : ($rep === 1 ? 'F3' : ($rep === 2 ? 'F2' : 'none'))));
        }
        $this->modrm($i);
        $i[Op::I_OP] = Op::SSE;
        $i[Op::I_X] = $sse;
        $i[Op::I_SIZE] = $rexW ? 8 : 4; // integer operand width for movd/movq/cvt*
        if ($sse === Sse::PSHUFD) {
            $i[Op::I_IMM] = $this->setImm($i, $this->byte());
        }
    }
}
