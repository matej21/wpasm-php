#!/usr/bin/env python3
"""Encoding inventory of an x86-64 ELF: groups instructions by (prefixes, opcode, /reg, operand kind).

Usage: objdump -d -M intel <elf> | python3 encodings.py
Only the .text disassembly is considered; data embedded in .text shows up as '(bad)' rows.
"""
import re
import sys
from collections import Counter

LEGACY = {0x66: '66', 0x67: '67', 0xF2: 'F2', 0xF3: 'F3', 0xF0: 'LOCK', 0x2E: 'CS', 0x3E: 'DS',
          0x26: 'ES', 0x36: 'SS', 0x64: 'FS', 0x65: 'GS'}
# One-byte opcodes that carry a ModRM byte (subset of the opcode map relevant to general code).
MODRM_1 = set(list(range(0x00, 0x40)) + [0x62, 0x63, 0x69, 0x6B] + list(range(0x80, 0x90)) +
              [0xC0, 0xC1, 0xC4, 0xC5, 0xC6, 0xC7, 0xD0, 0xD1, 0xD2, 0xD3] + list(range(0xD8, 0xE0)) +
              [0xF6, 0xF7, 0xFE, 0xFF])
for b in range(0x00, 0x40):
    if (b & 7) in (4, 5, 6, 7):
        MODRM_1.discard(b)
GROUP_1 = {0x80, 0x81, 0x83, 0x8F, 0xC0, 0xC1, 0xC6, 0xC7, 0xD0, 0xD1, 0xD2, 0xD3, 0xF6, 0xF7, 0xFE, 0xFF}
NO_MODRM_0F = set([0x05, 0x0B, 0x31, 0xA2] + list(range(0x80, 0x90)) + list(range(0xC8, 0xD0)) + [0x77])
GROUP_0F = {0xBA, 0xAE, 0xC7, 0x71, 0x72, 0x73, 0x18, 0x1F}

line_re = re.compile(r'^\s*([0-9a-f]+):\t((?:[0-9a-f]{2} )+)\s*\t?(.*)$')

def classify(bs):
    i = 0
    pfx = []
    while i < len(bs) and bs[i] in LEGACY:
        pfx.append(LEGACY[bs[i]])
        i += 1
    rex = None
    if i < len(bs) and 0x40 <= bs[i] <= 0x4F:
        rex = bs[i]
        i += 1
    if i >= len(bs):
        return None
    op = bs[i]
    i += 1
    has_modrm = False
    group = False
    if op == 0x0F:
        if i >= len(bs):
            return None
        op2 = bs[i]
        i += 1
        if op2 in (0x38, 0x3A):
            opname = '0F%02X%02X' % (op2, bs[i])
            i += 1
            has_modrm = True
        else:
            opname = '0F%02X' % op2
            has_modrm = op2 not in NO_MODRM_0F
            group = op2 in GROUP_0F
    else:
        opname = '%02X' % op
        has_modrm = op in MODRM_1
        group = op in GROUP_1
    kind = '-'
    if has_modrm and i < len(bs):
        m = bs[i]
        mod, reg, rm = m >> 6, (m >> 3) & 7, m & 7
        if group:
            opname += '/%d' % reg
        if mod == 3:
            kind = 'reg'
        elif mod == 0 and rm == 5:
            kind = 'rip'
        elif rm == 4:
            kind = 'sib'
        else:
            kind = 'mem'
    w = 'W' if rex is not None and rex & 8 else ''
    return ' '.join(pfx + (['REX.W'] if w else []) + [opname, kind])

counts = Counter()
mn = {}
cur_bytes = []
cur_text = None
def flush():
    if cur_text is None:
        return
    c = classify(bytes(cur_bytes))
    if c:
        counts[c] += 1
        mn.setdefault(c, cur_text.split()[0] if cur_text.split() else '?')

for line in sys.stdin:
    m = line_re.match(line.rstrip('\n'))
    if not m:
        continue
    bs = [int(x, 16) for x in m.group(2).split()]
    text = m.group(3).strip()
    if text:
        flush()
        cur_bytes = bs
        cur_text = text
    else:
        cur_bytes += bs  # continuation line of a long instruction
flush()
for k, v in counts.most_common():
    print('%7d  %-28s %s' % (v, k, mn[k]))
