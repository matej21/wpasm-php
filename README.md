# WPASM-PHP

WordPress, rewritten in assembly, running in PHP, because regular PHP was too fast.

A pure PHP x86-64 userspace emulator that runs the unmodified WPASM binary
(https://github.com/cullenwebber/wpasm, a WordPress 1.5 reimplementation in NASM, static ELF, no libc).
It fetches, decodes and executes the guest's machine code. Every guest interaction with the outside
goes through emulated Linux syscalls: a virtual FastCGI connection in, and a real TCP stream to
MySQL/MariaDB out. The brief is in `docs/BRIEF.md`; the status and the decisions are in `PROGRESS.md`.

## Layout

| Path | What |
| --- | --- |
| `src/Elf` | ELF64 loader |
| `src/Memory` | sparse guest address space (4 KiB pages of 64-bit words) |
| `src/Cpu` | decoder, interpreter, lazy flags, 128-bit arithmetic helpers |
| `src/Linux` | process setup (stack, auxv), syscall layer, fd table, sockets, read-only VFS |
| `src/FastCgi` | FastCGI record encoding/decoding (host side) |
| `src/Wpasm` | gateway: HTTP request -> FastCGI -> emulated WPASM -> HTTP response |
| `bin/run.php` | CLI entry point |
| `public/index.php` | web entry point |
| `package/`, `tools/package.sh` | shared-hosting package |
| `tests/` | NASM programs, differential instruction tests, regression cases |
| `wasm/` | spike: the emulator in php-wasm (Node, browser) with an in-process SQLite MySQL shim; see `docs/WASM-SPIKE.md` |

## Setup (development host: Docker only)

The host needs Docker. PHP, NASM, binutils and MariaDB all run in containers.

```bash
docker build -t wpasm-php-devtools -f tools/docker/devtools.Dockerfile tools/docker  # NASM, ld, objdump, gdb
tools/build-wpasm.sh          # clone upstream at tools/WPASM_COMMIT, build guest/wp-fcgi, copy guest/static
tools/db/setup.sh             # MariaDB 11.4 on 127.0.0.1:33325 with the upstream seed (reruns reset it)
```

`tools/php` runs `php:8.3-cli` with the repo at `/app`. Set `PHP_NET=host` for database access,
and `PHP_JIT=1` for OPcache with the tracing JIT.

## Use

```bash
PHP_NET=host tools/php bin/run.php --request=/                 # homepage HTML on stdout
PHP_NET=host tools/php bin/run.php --request=/wp-admin/ --include
PHP_NET=host tools/php bin/run.php --request=/ --stats          # instructions, timings, top handlers, syscalls
PHP_NET=host tools/php bin/run.php --request=/ --trace          # syscall trace
tools/php bin/run-elf.php tests/guest/build/hello               # any static x86-64 ELF
tools/serve.sh                                                  # web entry on http://127.0.0.1:18025/
```

Admin login: `admin` / `adminpass`, the upstream seed's default.

## Tests

```bash
tools/nasm-build.sh tests/guest/*.asm         # standalone guest programs
tools/php bin/run-elf.php tests/guest/build/limits     # host limits, resumable REP: exits 0
tools/php bin/run-elf.php tests/guest/build/repfault   # huge REP count: prompt page fault, exit 139
cpu-lease run -n 2 -- tools/test-diff.sh      # 10,497 differential instruction cases vs native x86-64
tools/native-ref.sh                           # native WPASM as a FastCGI server on 127.0.0.1:19025
cpu-lease run -n 2 -- tools/test-routes.sh    # 38 public and admin routes: emulated vs native responses
cpu-lease run -n 2 -- tools/test-writes.sh    # DB edit, comment and admin post through the emulator
```

## Benchmarks

```bash
PHP_NET=host PHP_JIT=1 cpu-lease run -n 2 --no-smt -- tools/php bin/bench.php --runs=5 / '/?p=6'
PHP_NET=host cpu-lease run -n 2 --no-smt -- tools/php bin/bench.php --runs=1 --profile /
```

Results and method: `docs/PERFORMANCE.md`.

## Deployment

`tools/package.sh` builds `dist/wpasm-php.zip`, a single directory for shared PHP hosting:
an `index.php` front controller, `.htaccess`, and everything else in a denied `app/`.
See `package/DEPLOY.md`.

## Licence

The WPASM binary, static files and seed SQL are GPL-2.0-or-later (upstream `LICENSE`). They are
built from the pinned commit and are not committed here.
