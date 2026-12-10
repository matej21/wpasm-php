<?php

declare(strict_types=1);

namespace WpasmPhp\Cpu;

/**
 * Decoded instruction layout and handler ids.
 *
 * A decoded instruction is a packed array indexed by the I_* constants. Register operands use
 * 0..15 for RAX..R15; byte registers 16..19 mean AH, CH, DH, BH (high byte of 0..3).
 */
final class Op
{
    // Decoded instruction fields.
    public const I_OP = 0;      // handler id
    public const I_NEXT = 1;    // address of the next instruction
    public const I_SIZE = 2;    // operand size in bytes (1, 2, 4, 8; 16 for xmm)
    public const I_REG = 3;     // ModRM.reg / opcode register operand
    public const I_MEM = 4;     // true when the r/m operand is memory
    public const I_RM = 5;      // r/m register, or memory base register (-1 = none)
    public const I_IDX = 6;     // memory index register (-1 = none)
    public const I_SCALE = 7;   // index shift (0..3)
    public const I_DISP = 8;    // displacement (absolute address for RIP-relative)
    public const I_IMM = 9;     // immediate / branch target
    public const I_X = 10;      // sub-operation: ALU op, condition code, rep prefix, source size...
    public const I_ADDR = 11;   // address of this instruction
    public const I_SEG = 12;    // 0, or 0x64 (FS) / 0x65 (GS)
    public const I_ADDR32 = 13; // 0x67 address-size override
    public const I_RIPFIX = 14; // decoder-internal, removed before the instruction is returned

    // Handler ids. Kept dense so the interpreter switch compiles to a jump table.
    public const NOP = 0;
    public const MOV_RM_R = 1;
    public const MOV_R_RM = 2;
    public const MOV_RM_IMM = 3;
    public const MOV_R_IMM = 4;
    public const MOVZX = 5;
    public const MOVSX = 6;
    public const LEA = 7;
    public const XCHG = 8;
    public const PUSH_R = 9;
    public const POP_R = 10;
    public const PUSH_IMM = 11;
    public const PUSH_RM = 12;
    public const POP_RM = 13;
    public const CMOV = 14;
    public const SETCC = 15;
    public const BSWAP = 16;
    public const CBW = 17;          // 98: cbw/cwde/cdqe
    public const CWD = 18;          // 99: cwd/cdq/cqo
    public const ALU_RM_R = 19;     // I_X = ALU op
    public const ALU_R_RM = 20;
    public const ALU_RM_IMM = 21;
    public const TEST_RM_R = 22;
    public const TEST_RM_IMM = 23;
    public const INCDEC = 24;       // I_X: 0 inc, 1 dec
    public const NOT = 25;
    public const NEG = 26;
    public const MUL1 = 27;         // F6/F7 /4../7, I_X = 4 mul, 5 imul, 6 div, 7 idiv
    public const IMUL2 = 28;        // 0FAF
    public const IMUL3 = 29;        // 69 / 6B
    public const SHIFT = 30;        // I_X = group op, I_IMM = count or -1 for CL
    public const BT = 31;           // I_X: 4 bt, 5 bts, 6 btr, 7 btc; I_IMM = bit or -1 for reg
    public const BSF = 32;          // I_X: 0 bsf, 1 bsr, 2 tzcnt, 3 lzcnt
    public const CMPXCHG = 33;
    public const XADD = 34;
    public const JCC = 35;          // I_X = condition code, I_IMM = target
    public const JMP = 36;
    public const JMP_RM = 37;
    public const CALL = 38;
    public const CALL_RM = 39;
    public const RET = 40;          // I_IMM = bytes to pop
    public const SYSCALL = 41;
    public const HLT = 42;
    public const CLD = 43;
    public const STD = 44;
    public const LEAVE = 45;
    public const STRING = 46;       // I_X = string op | rep << 4
    public const PUSHF = 47;
    public const POPF = 48;
    public const CLC = 49;
    public const STC = 50;
    public const CMC = 51;
    public const SHLD = 52;         // I_X: 0 shld, 1 shrd; I_IMM count or -1 for CL
    public const SSE = 53;          // I_X = SSE op id (Sse::*)
    public const MOV_LOAD64 = 54;   // specialised: mov r64, [mem]
    public const MOV_STORE64 = 55;  // specialised: mov [mem], r64
    public const MOV_RR64 = 56;     // specialised: mov r64, r64
    public const LEA64 = 57;        // specialised: lea r64, [mem]
    public const UD = 58;           // undecodable: raises an invalid-opcode fault when executed
    public const ALU_RR = 59;       // specialised: add/or/and/sub/xor/cmp reg, reg (32/64-bit); dst I_RM, src I_REG
    public const ALU_RI = 60;       // specialised: add/or/and/sub/xor/cmp reg, imm (32/64-bit)
    public const TEST_RR = 61;      // specialised: test reg, reg (32/64-bit)
    public const INCDEC_R = 62;     // specialised: inc/dec reg (32/64-bit)
    public const MOVZX8_LOAD = 63;  // specialised: movzx r32/r64, byte [mem]
    public const CMP_MI = 64;       // specialised: cmp qword/dword [mem], imm
    public const ALU_R_M = 65;      // specialised: add/or/and/sub/xor/cmp reg, [mem] (32/64-bit)
    public const MOVDQU_LOAD_M = 66; // specialised: movdqu/movups xmm, [mem]
    public const MOVDQU_STORE_M = 67; // specialised: movdqu/movups [mem], xmm
    public const MOV_LOAD8 = 68;    // specialised: mov r8, [mem] (not AH..BH)
    public const MOV_STORE8 = 69;   // specialised: mov [mem], r8
    public const MOV_LOAD32 = 70;   // specialised: mov r32, [mem]
    public const MOV_STORE32 = 71;  // specialised: mov [mem], r32
    public const IMUL_RR64 = 72;    // specialised: imul r64, r64
    public const SHIFT_RI = 73;     // specialised: shl/shr/sar r32/r64, imm (count != 0 after masking)

    // ALU sub-operations (x86 group 1 order).
    public const ADD = 0;
    public const OR = 1;
    public const ADC = 2;
    public const SBB = 3;
    public const AND = 4;
    public const SUB = 5;
    public const XOR = 6;
    public const CMP = 7;

    // String operations (I_X low nibble); rep in bits 4..5: 1 = REP/REPE (F3), 2 = REPNE (F2).
    public const S_MOVS = 0;
    public const S_STOS = 1;
    public const S_LODS = 2;
    public const S_SCAS = 3;
    public const S_CMPS = 4;

    public const NAMES = [
        'nop', 'mov rm,r', 'mov r,rm', 'mov rm,imm', 'mov r,imm', 'movzx', 'movsx', 'lea', 'xchg',
        'push r', 'pop r', 'push imm', 'push rm', 'pop rm', 'cmovcc', 'setcc', 'bswap', 'cbw', 'cwd',
        'alu rm,r', 'alu r,rm', 'alu rm,imm', 'test rm,r', 'test rm,imm', 'inc/dec', 'not', 'neg',
        'mul/div', 'imul2', 'imul3', 'shift', 'bt*', 'bsf/bsr', 'cmpxchg', 'xadd', 'jcc', 'jmp',
        'jmp rm', 'call', 'call rm', 'ret', 'syscall', 'hlt', 'cld', 'std', 'leave', 'string',
        'pushf', 'popf', 'clc', 'stc', 'cmc', 'shld/shrd', 'sse', 'mov r64,[m]', 'mov [m],r64',
        'mov r64,r64', 'lea r64', 'ud', 'alu r,r', 'alu r,imm', 'test r,r', 'inc/dec r',
        'movzx r,[m8]', 'cmp [m],imm', 'alu r,[m]', 'movdqu x,[m]', 'movdqu [m],x', 'mov r8,[m]', 'mov [m],r8',
        'mov r32,[m]', 'mov [m],r32', 'imul r64,r64', 'shift r,imm',
    ];
}
