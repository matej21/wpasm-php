# Performance

All numbers are from `bin/bench.php`, run as `cpu-lease run -n 2 --no-smt` (one PHP process with
`--cpus 1`) on a shared development machine. Run-to-run noise is about ±10%. Each request is a
fresh guest: ELF load, startup, MySQL connect and handshake, then the request.

## Current (commit after the optimisation rounds)

| URI | guest instructions | JIT off: min s | Minstr/s | JIT on (tracing): min s | Minstr/s |
| --- | ---: | ---: | ---: | ---: | ---: |
| `/` | 9,546,549 | 1.39 | 6.9 | 0.58-0.71 | 13.4-16.4 |
| `/?p=6` (52 comments) | 13,537,671 | 2.33 | 5.8 | 0.87-0.94 | 14.5-15.5 |
| `/?s=needle` | 4,909,668 | 0.73 | 6.7 | 0.31 | 15.8 |
| `/?feed=rss2` | 9,640,317 | 1.58 | 6.1 | 0.66 | 14.6 |
| `/wp-login.php` | 1,603,772 | 0.29 | 5.6 | 0.11 | 15.1 |

- Startup (ELF load to the first `accept()`): 6,828 instructions, about 6 ms, plus 12-20 ms to
  parse the 2.2 MB ELF and build the address space.
- Database wait (time blocked on the MySQL socket): 4-8 ms per page.
- Peak PHP memory: 25 MiB. Guest resident memory: 2.5 MiB of touched pages.
- Native WPASM renders the same homepage in about 6 ms (its own render-time comment), so the
  emulator is about 100x (JIT) to 230x (no JIT) slower: "because regular PHP was too fast".

## Baseline before optimisation

Homepage: JIT off 1.93 s (4.96M instr/s), JIT on 0.87 s (11.0M instr/s).

## What was measured and changed

`bin/bench.php --profile` attributes wall time to handler ids (debug mode, about 270 ns hook
overhead per instruction). Instruction mix for the homepage: `jcc` 19%, `mov r64,r64` 9%,
register ALU 16%, `test` 6%, `inc/dec` 5%, 64-bit loads/stores 7%, `push/pop` 7%, `call/ret` 5%.

| Change | Why (profile) | Effect |
| --- | --- | --- |
| Specialised handlers in the run loop (register ALU, `test`, `inc/dec`, `movzx` byte loads, `cmp [m],imm`) and inline `jcc` for ZF and 64-bit `cmp` conditions | the generic path costs 3-5 method calls per instruction | -13% (no JIT), -15% (JIT) |
| Byte and dword loads/stores, `movdqu`, `mov r,imm`, `alu r,[m]`, shifts by immediate | ~430-500 ns/op on the generic path | -15% (no JIT) |
| `pcmpeqb`/`pmovmskb` with SWAR bit tricks | ~790 ns/op with per-byte pack/unpack; 54k per homepage | part of the above |
| 64-bit `imul`: PHP's int multiply returns a float exactly on signed overflow, so CF/OF come for free and only the low 64 bits are computed | 107k `imul r64,r64` at ~1 µs (hash functions overflow) | `imul` ~4x cheaper |
| Basic-block cache (one hash lookup per block) | per-instruction `$cache[$rip]` lookup | neutral without JIT, -18% with JIT |
| Tracing vs function JIT | | tracing 0.65 s, function 1.11 s |

Measured and rejected:

- References to scalar typed properties are slower than plain property access (27 vs 16 ns per
  iteration). Moving the lazy flags into true locals would need a sync around every generic call,
  for an estimated 5-7% gain. Not done.
- String-based pages: see `PROGRESS.md`; word pages are 5-20x faster for 64-bit accesses.

## Remaining ideas, not done

- Fused compare-and-branch superinstructions (`cmp`/`test` + `jcc`, about 15% of instructions).
- Lazy flags in locals (see above).
- Snapshotting the post-startup state: not worth it, startup is under 1% of a request.
