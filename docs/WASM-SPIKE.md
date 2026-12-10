# Spike T3140: the emulator inside php-wasm

**TLDR.** The chain WASM → PHP 8.3 → x86-64 emulator → WPASM works in Node, in Node with no
sockets at all (SQLite behind an in-process MySQL shim), and in a browser tab. php-wasm runs the
emulator 3.2-3.4x slower than native PHP without JIT: about 4.0 s per homepage. Cloudflare
Workers would fit the paid plan's CPU and bundle limits, but memory is at about 120 of 128 MB.

## Setup

```bash
wasm/setup.sh       # translator + mysql-proxy at the pinned commit, patch, npm ci, var/wasm/wordpress{,.seed}.sqlite
tools/db/setup.sh   # MariaDB, only for the MariaDB path
cpu-lease run -n 2 --no-smt -- node --experimental-wasm-jspi wasm/run-node.mjs --runs=5 /             # MariaDB via php-wasm's WS proxy
cpu-lease run -n 2 --no-smt -- node --experimental-wasm-jspi wasm/run-node.mjs --db=sqlite --runs=5 / # SQLite shim
PHP_NET=host cpu-lease run -n 2 --no-smt -- tools/php wasm/bench-native.php 5 - - /                   # native baseline
PHP_NET=host cpu-lease run -n 2 -- tools/php wasm/tools/compare-sqlite.php var/wasm/wordpress.sqlite   # MariaDB vs SQLite, 44 requests
cd wasm && node tools/build-bundle.mjs && npx vite build && npx vite preview                           # browser page
```

Without `--experimental-wasm-jspi`, Node 24 uses php-wasm's asyncify build.

## Results

All runs are on one machine under `cpu-lease run -n 2 --no-smt`. The homepage `/` takes 9.54M guest
instructions, and each run is a fresh guest (ELF load, startup, DB connect, request). Times are wall
time per request over 5 runs; php-wasm boot (about 0.2 s) is not included. A later rerun of the
php-wasm rows under the same lease gave 4.3-5.1 s: the shared machine adds noise of up to ~25%.

| Step | Result | Min / median per homepage | vs native | Memory | Evidence |
| --- | --- | ---: | ---: | --- | --- |
| Native PHP 8.3, no JIT, MariaDB (baseline) | 200 | 1.21 / 1.24 s | 1.0x | PHP peak 28 MiB | `wasm/bench-native.php` |
| 1. php-wasm 3.1.68 asyncify, Node 24, MariaDB via WS→TCP proxy | 200, body identical | 4.14 / 4.16 s | 3.4x | PHP peak 28 MiB, Node RSS 255 MiB | `run-node.mjs` |
| 1. php-wasm JSPI, MariaDB via proxy | 200, body identical | 3.92 / 3.93 s | 3.2x | same | `run-node.mjs` |
| 2. native PHP, SQLite shim | 200, body identical | 1.26-1.45 s (3 runs, partly unleased) | 1.0-1.2x | PHP peak 34 MiB | `compare-sqlite.php`: 44 of 44 identical |
| 2. php-wasm JSPI, SQLite shim | 200, body identical | 3.97 / 4.00 s | 3.3x | PHP peak 34 MiB, wasm memory 92 MiB (77 MiB on the MariaDB path), JS heap 25-31 MiB | `run-node.mjs --db=sqlite` |
| 3. Chrome (headless), php-wasm JSPI, SQLite shim | `/`: 200, 16,656 bytes; `/?p=6`: 200, 24,840 bytes | `/` 4.82 s, `/?p=6` 6.87 s (1 run each, no lease) | ~4x | PHP peak 32 MiB | `wasm/web`, screenshot in the task evidence |

"Body identical" means byte-identical to the native MariaDB render, except WPASM's own
`N queries. N seconds.` comment. Native PHP with the tracing JIT renders the homepage in 0.58-0.71 s
(docs/PERFORMANCE.md); php-wasm has no JIT.

### Step 2: the translator

- WPASM's query set: a MariaDB general log over `tools/test-routes.sh` and `tools/test-writes.sh`
  (38 routes, a comment, an admin post) captured 1,219 statements from the `wp` user (1,172
  queries, 47 `COM_INIT_DB`; about 120 distinct shapes: SELECT, 3 INSERT, 2 UPDATE, 1 SHOW).
- `wasm/tools/translator-check.php` replays them in order through `WP_MySQL_On_SQLite`: 1,219 of
  1,219 run without error, at 0.28 ms per query natively.
- `wasm/tools/compare-sqlite.php` sends the same 44-request sequence through MariaDB and through
  the shim: 22 public routes, login, 15 admin routes, a comment and an admin post, then 4 pages
  showing them. All 44 responses are identical (status, headers, body). The comment (ID 63,
  pending) and the post (ID 112, published) land in both databases.
- Translator time per homepage (20 queries): 16-22 ms native, 46-86 ms in php-wasm.
- `wasm/tests/shim-test.php` drives the shim fd like a MySQL client, natively and inside php-wasm
  (`node wasm/tests/run-in-wasm.mjs wasm/tests/shim-test.php`). It covers the
  mysql_native_password login, a result set, pipelined queries, a packet split across writes,
  an internal adapter error (ERR 1105 without internal details, logged) and COM_QUIT. 10 of 10
  checks pass in both.

Three things the shim needed:

- **Non-strict SQL mode.** WPASM omits the NOT NULL column `pinged` when it inserts a post.
  MariaDB here runs with `sql_mode=""` (tools/db/setup.sh), so the shim sets
  `SET SESSION sql_mode = ''` too. The translator emulates non-strict mode correctly.
- **A translator bug.** `CONCAT('a:', 1 + 1, ':{')` is translated to `('a:' || 1 + 1 || ':{')`.
  SQLite binds `||` tighter than `+`, so the result is `1`. The shop demo seed hit this and
  stored `active_plugins = 1`, so the shop plugin was off and the homepage differed.
  `wasm/patches/` parenthesizes every CONCAT argument; worth reporting upstream.
- **`SUBSTRING_INDEX`** is not implemented by the translator. Only the shop seed uses it, not
  WPASM, so the seed loader registers it as an SQLite function.
- **A logger.** mysql-proxy's `Logger` writes to `STDERR`, which php-wasm (`PHP_SAPI` `wasm`)
  does not define. Any internal shim error would kill the request, so `ShimLogger` replaces it.
- The connector shares one translator instance across the guest's connections (SQL mode,
  `LAST_INSERT_ID`, transactions). This is fine while connections are sequential, as WPASM's are.

The shim is `wasm/src/MysqlShimFd.php`. It is a guest file description; Playground's
`MySQL_Session` speaks the MySQL wire protocol (handshake, mysql_native_password, `COM_QUERY`,
`COM_INIT_DB`). It is installed through `DatabaseConnector`, a hook in the kernel's `connect()`,
null by default. The emulator still decodes and executes every guest instruction; the guest's
own MySQL client code runs unchanged.

### Step 3: the browser

`wasm/web` loads `@php-wasm/web` 8.3 and writes 122 files (3.67 MiB) into MEMFS, then renders the
requested URI: the PHP sources, `guest/wp-fcgi`, the static files and the seeded SQLite database.
The page shows the HTML in a sandboxed `srcdoc` iframe. The theme's CSS and links are not served
yet, so the page is unstyled and its links are dead.

## Cloudflare Workers estimate (not deployed)

| Limit | Measured | Verdict |
| --- | --- | --- |
| CPU per request: Free 10 ms; Paid 30 s by default, configurable up to 5 min | about 4.0 s CPU for `/` (V8 is the engine in Node and workerd; Node `user` time 4.74 s for one cold run including boot); `/?p=6` has 13.5M instructions, so about 5.6 s | Free: impossible. Paid: fits, with ~7x headroom at the default limit. Cost about 4,000 CPU-ms per page |
| Memory: 128 MB per isolate | wasm linear memory 92 MiB plus JS heap 25-31 MiB, about 117-123 MiB; PHP itself peaks at 34 MiB | Marginal. The 92 MiB is mostly php-wasm's preallocated heap, not PHP's use; a smaller initial memory would need a custom php-wasm build (not checked) |
| Bundle: Paid 10 MB compressed, Free 3 MB | `php_8_3.wasm` (web) 18.1 MB, 7.0 MB gzip; app files 3.67 MiB, 1.0 MB gzip; loader JS ~50 kB gzip; total about 8.1 MB gzip | Paid: fits with ~2 MB margin. Free: no |
| Not measured | JSPI in workerd; compiling an 18 MB wasm module within the startup limit; persistence (MEMFS SQLite is per isolate and loses writes) | open risks |

## Recommendation

- **Browser demo: continue, if wanted.** It already works and it is the most convincing form of
  "WordPress in assembly in PHP in WebAssembly". Remaining work, about 2-4 agent hours:
  - serve static files and CSS from MEMFS;
  - intercept link clicks and form posts;
  - keep the SQLite file in OPFS or IndexedDB so writes survive a reload.
- **Workers: do not invest yet.** The CPU and bundle limits are met only on the paid plan, and
  memory has about 5 MB of headroom. A real workerd run (about 1 agent hour) should measure memory
  before any further work, and persistence would need the shim on Durable Object SQLite instead of
  MEMFS.
- **Performance** is not a php-wasm problem: php-wasm costs a constant ~3.3x without JIT. Any
  speedup of the emulator carries over.

## Review

- Round 1 (Claude subagent, commits `bba4144..cd62cbc`): `changes`.
  - Blocking: mysql-proxy's `Logger` writes to `STDERR`, which php-wasm does not define. Fixed in `bc332c3` with `ShimLogger`, tested in php-wasm.
  - Minor, all fixed in `bc332c3`:
    - `?uri=` was interpolated into PHP code;
    - the adapter's internal-error check was missing;
    - the benchmark counters were cumulative;
    - `setup.sh` did not create the seed copy;
    - `bench-native.php` ignored its SQLite path in Docker;
    - DSN escaping.
- Round 2 (Claude subagent, `cd62cbc..bc332c3`): `approve`. One nit, per-run `shimErrors`, fixed in `a5b43ac`.
