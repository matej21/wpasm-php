# WPASM-PHP progress

## Upstream pin

- Repository: https://github.com/cullenwebber/wpasm
- Commit: `b9c07085d3223f120c3fed299117fe935cdc7505` (2026-12-10, "Add E-Commerce Functionality"),
  also in `tools/WPASM_COMMIT`.
- Licence: GPL-2.0-or-later (upstream `LICENSE`). The binary is built from the pinned commit by
  `tools/build-wpasm.sh` into `guest/` (git-ignored). Redistributing it in the deployment
  package is allowed under GPL-2.0 with the corresponding source offer (the pinned commit URL).
  The build is reproducible: `guest/wp-fcgi` sha256 starts with `afd4d266d4663a58`.

## Milestones

| # | Milestone | State | Evidence |
| --- | --- | --- | --- |
| 1 | Build and analyze the original WPASM binary | done | `docs/analysis/INVENTORY.md` |
| 2 | Load an ELF and execute a minimal exit syscall | done | `tests/guest/exit42.asm` exits 42 |
| 3 | Standalone assembly Hello World | done | `tests/guest/hello.asm`, 8 instructions |
| 4 | Core integer instruction set validated | in progress | differential harness next |
| 5 | WPASM startup | done | 5,149 instructions to `accept()` |
| 6 | FastCGI accept loop | done | socket/setsockopt/bind/listen/accept emulated |
| 7 | Synthetic FastCGI request | done | `Gateway` builds the request, guest answers |
| 8 | Real MySQL connection from the guest | done | guest mysql.asm over a PHP TCP stream to MariaDB 11.4 |
| 9 | First database-backed homepage | done | `bin/compare.php /`: identical to native except the render-time comment |
| 10 | PHP web entry point | todo | |
| 11 | More routes, posts, admin | todo | |
| 12 | Profile and optimize | todo | |
| 13 | Shared-hosting package | todo | |

## Architecture decisions

- **Guest memory: 4 KiB pages of 512 PHP ints (64-bit words), not binary strings.** Measured in
  `php:8.3-cli` (one core, 2M ops, ns/op; JIT off / tracing JIT on):

  | Operation | string pages | word pages |
  | --- | --- | --- |
  | aligned 64-bit read | 85 / 33 (`unpack('P')`) | 19 / 3.2 |
  | aligned 64-bit write | 168-180 / 81-96 | 18 / 4.3 |
  | byte read | 35 / 7.5 | 27 / 4.3 |
  | byte write | 24 / 9.6 | 44 / 8.0 |

  64-bit stack and pointer traffic dominates the guest, so word pages win by 5-20x. Bulk copies
  (`read`, `write`, `rep movs/stos`) convert with `pack('P*')`/`unpack('P*')` per page. Memory
  cost is 16 bytes per 8 guest bytes, only for touched pages (2.5 MiB resident for the homepage).
  This deviates from the brief's "binary strings" wording; the brief asked to benchmark first.
- Mapped-but-untouched pages are absent and read as zero (19.9 MB `.bss`, 48 MiB of arenas cost
  nothing until written). Read-only pages are tracked so the inlined store fast path still
  faults on writes to `.text`/`.rodata`.
- Decoded instructions are cached per address as packed arrays; the interpreter `switch` uses
  integer literals because PHP only builds a jump table (`SWITCH_LONG`) for literal case labels
  (class constants from another file compile to a linear compare chain).
- Lazy flags: add/sub/cmp/logic/inc/dec record operands and result; conditions are derived on
  demand (fast paths for `cmp`/`test` followed by `jcc`). Rarer instructions materialise flags.
- 64-bit wrapping arithmetic: try the native `+`/`-`, fall back to 32-bit halves when PHP
  overflows to float. 128-bit `mul`/`imul`/`div`/`idiv` use 32-bit limbs; no GMP/BCMath.
- FastCGI is virtual: `bind`/`listen` never touch the host; `accept()` hands out the prepared
  request stream; the run stops at the next `accept()` (the guest retries on `EINTR`).
- Network: `connect()` is allowed only to the configured DB endpoint (IPv4 + port), mapped to a
  PHP stream. Filesystem: read-only mounts (`WP_ABSPATH` -> `guest/static`), path traversal and
  escaping symlinks refused.

## Known issues / limitations

- Signals are recorded (`rt_sigaction`) but never delivered.
- `fork`, `wait4`, `epoll`, `io_uring` return `ENOSYS` (only used by the multi-worker and HTTP modes).
- Filesystem is read-only (`EROFS` for writes): admin features that write files (theme editor) fail.

## Current blockers

None.
