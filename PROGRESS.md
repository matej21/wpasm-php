# WPASM-PHP progress

TLDR: all 13 milestones are done. The unmodified WPASM ELF runs in pure PHP 8.3 and serves every
tested route (38 public and admin pages) byte-identically to native WPASM against the same
MariaDB, except timing comments. 10,494 differential instruction cases pass against native x86-64.
A homepage takes 1.4 s without JIT and 0.6-0.7 s with the tracing JIT. Limitations are listed below.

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
| 1 | Build and analyze the original WPASM binary | done | `docs/analysis/INVENTORY.md`: 101 mnemonics, ~190 encodings, syscall list |
| 2 | Load an ELF and execute a minimal exit syscall | done | `tests/guest/exit42.asm` exits 42 |
| 3 | Standalone assembly Hello World | done | `tests/guest/hello.asm`, 8 instructions |
| 4 | Core integer instruction set validated | done | `tools/test-diff.sh`: 10,497 cases vs native, 0 failures (seeds 20261210, 3, 7); 4 CPU bugs found and fixed, kept in `tests/regression/cases.php` |
| 5 | WPASM startup | done | 6,828 instructions from entry to the first `accept()` |
| 6 | FastCGI accept loop | done | socket/setsockopt/bind/listen/accept emulated; the guest loops back to `accept()` after each request |
| 7 | Synthetic FastCGI request | done | `Gateway` builds the request, guest answers |
| 8 | Real MySQL connection from the guest | done | guest mysql.asm over a PHP TCP stream to MariaDB 11.4 |
| 9 | First database-backed homepage | done | `bin/compare.php /`: identical to native except the render-time comment |
| 10 | PHP web entry point | done | `public/index.php` under `tools/serve.sh`; screenshots in the evidence directory |
| 11 | More routes, posts, admin | done | `tools/test-routes.sh`: 22 public routes, login POST, 15 admin routes, all identical to native; `tools/test-writes.sh`: an edited post title, a new comment and an admin-created post show up on the homepage |
| 12 | Profile and optimize | done | `docs/PERFORMANCE.md`: homepage 1.93 s -> 1.39 s (no JIT), 0.87 s -> 0.58-0.71 s (JIT) |
| 13 | Shared-hosting package | done | `tools/package.sh` -> `dist/wpasm-php.zip` (808 KB, 91 files), served by `php:8.3-apache` with `.htaccess`; `/app/` returns 403 |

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
- Decoded instructions are cached per address as packed arrays and grouped into basic blocks
  (one hash lookup per block). `mprotect`/`munmap` flush both caches. The interpreter `switch`
  uses integer literals because PHP only builds a jump table (`SWITCH_LONG`) for literal case
  labels (class constants from another file compile to a linear compare chain).
- The decoder specialises hot forms (register ALU, `test`, `inc/dec`, sized loads/stores,
  `cmp [m],imm`, shifts by immediate, `imul r64,r64`) into separate handler ids inlined in
  `Cpu::run()`; everything else goes through the generic `exec()`.
- Lazy flags: add/sub/cmp/logic/inc/dec record operands and result; conditions are derived on
  demand (fast paths for `cmp`/`test` followed by `jcc`). Rarer instructions materialise flags.
- 64-bit wrapping arithmetic: try the native `+`/`-`, fall back to 32-bit halves when PHP
  overflows to float. 128-bit `mul`/`imul`/`div`/`idiv` use 32-bit limbs; no GMP/BCMath.
  Truncating 64-bit `imul` uses PHP's int multiply, which yields a float exactly on signed
  overflow, so CF/OF are known before computing the low 64 bits.
- Startup and request are two phases: the guest runs from the ELF entry until it blocks in
  `accept()` with no connection queued, then the gateway queues the FastCGI request and resumes
  (the guest retries `accept()` on `EINTR`). `RunStats` reports both phases separately.
- FastCGI is virtual: `bind`/`listen` never touch the host; `accept()` hands out the prepared
  request stream; the run stops at the next `accept()`. The gateway encodes the request
  (no keep-alive) and parses `STDOUT`/`END_REQUEST` records into an HTTP response.
- Network: `connect()` is allowed only to the configured DB endpoint (IPv4 + port), mapped to a
  PHP stream (TCP, or a Unix socket via `db_socket`). Filesystem: read-only mounts
  (`WP_ABSPATH` -> `guest/static`), path traversal and escaping symlinks refused.
- Static files (`/wp-content/...`, `/wp-includes/...`) are served by the gateway from the same
  directory the guest would read, without starting the emulator. Native WPASM's FastCGI mode
  expects the web server to do the same.
- Time: `--fixed-time` (`Config::$fixedTime`) pins the realtime clocks (`time`, `gettimeofday`, `CLOCK_REALTIME`) only;
  monotonic clocks keep running. `bin/compare.php` sets it to the native response's second,
  because the guest seeds a PRNG (antispambot e-mail obfuscation) and prints dates from it.
- Diagnostics: a guest fault prints the RIP with the nearest symbol, raw bytes, the decoded
  instruction, registers, the stack and the last 64 executed instructions (`--debug`);
  `--trace` prints every syscall; `--stats` prints instruction counts, timings, the handler mix
  and syscall counts.

## Known issues / limitations

- Performance: 0.3-2.3 s per page without JIT, 0.1-0.9 s with the tracing JIT; native WPASM
  renders a page in about 6 ms. See `docs/PERFORMANCE.md`.
- Signals are recorded (`rt_sigaction`) but never delivered.
- `fork`, `wait4`, `epoll`, `io_uring` return `ENOSYS` (only used by WPASM's multi-worker,
  HTTP and turbo modes, which this project does not run).
- Filesystem is read-only (`EROFS` for writes): admin features that write files (theme editor,
  uploads) fail.
- Subdirectory installs do not work: WPASM generates root-relative links.
- With an empty `siteurl` (the local seed setup), WPASM's admin Referer check accepts only
  Referers starting with `/wp-admin/`; browsers send absolute ones. A deployment must set
  `siteurl`/`home` (`package/DEPLOY.md`). Local scripts send a relative Referer.
- WPASM authenticates to MySQL only with `mysql_native_password`.
- The differential harness does not cover instructions that end the process or fault
  (`hlt`, `ud2`, division by zero), `xchg` with `rsp`, or 16-bit addressing; WPASM uses none of
  them on the tested paths.
- A request is a fresh guest process (ELF load, startup, MySQL connect); there is no persistent
  worker between requests.
- Host limits per request: 512 MiB mapped guest memory (`ENOMEM` beyond), 64 MiB of guest
  writes (the run halts), 8 MiB request body (413), 30 s per blocking socket operation
  (`ETIMEDOUT`), the instruction budget, and the optional `time_limit` checked every 1M
  instructions. A response completed just after the deadline is still returned.
- Every mapped page is readable: `PROT_NONE` and write-only mappings are not enforced for reads.
  Write protection is enforced.
- The instruction budget is checked between basic blocks, so a run can exceed it by up to 63
  instructions.
- Open files keep their canonical host path, not an open handle: the mounted tree must not be
  changed by other host processes while a request runs.

## Reviews

- Round 1 (2797090): a Claude reviewer subagent and GPT-6.1-sol (Codex) reviewed the whole
  codebase, focused on host confinement, gateway HTTP handling and CPU fast paths.
  - Verdict: changes. No confinement breach was found (no file read outside mounts, no
    network beyond the DB endpoint, no host writes).
  - Fixed in 389662b and af0866b: resource limits, resumable REP, 64-bit wrap in inlined
    addresses, the `MAP_FIXED`/`brk` code flush, `getdents64` entry loss, `idiv`/`lseek` PHP
    errors, the web entry's error handling, multipart bodies, `access(W_OK)`, and the FastCGI
    header separator.
  - Left open (minor, in the limitations above): read protection, per-block budget granularity,
    path vs handle, decoder padding cache, and completion after the deadline.

## Current blockers

None.
