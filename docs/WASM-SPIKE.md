# Spike T3140: the emulator inside php-wasm

**TLDR.** The chain WASM → PHP 8.3 → x86-64 emulator → WPASM works:
- in Node, also with no sockets at all (SQLite behind an in-process MySQL shim);
- in a browser tab, with the theme, links, forms, login and a database kept in IndexedDB;
- on Cloudflare Workers, live at <https://wpasm-php-wasm.matej21.workers.dev> as a read-only demo.

php-wasm runs the emulator 3.2-3.4x slower than native PHP without JIT: about 4.0 s per homepage
locally. A deployed Worker spends 6.9-10.9 s of CPU per warm homepage and 10.9-19.7 s cold.

## Setup

```bash
wasm/setup.sh       # translator + mysql-proxy at the pinned commit, patch, npm ci, var/wasm/wordpress{,.seed}.sqlite
tools/db/setup.sh   # MariaDB, only for the MariaDB path
cpu-lease run -n 2 --no-smt -- node --experimental-wasm-jspi wasm/run-node.mjs --runs=5 /             # MariaDB via php-wasm's WS proxy
cpu-lease run -n 2 --no-smt -- node --experimental-wasm-jspi wasm/run-node.mjs --db=sqlite --runs=5 / # SQLite shim
PHP_NET=host cpu-lease run -n 2 --no-smt -- tools/php wasm/bench-native.php 5 - - /                   # native baseline
PHP_NET=host cpu-lease run -n 2 -- tools/php wasm/tools/compare-sqlite.php var/wasm/wordpress.sqlite   # MariaDB vs SQLite, 44 requests
cd wasm && npm run web:build && npm run web:preview    # browser demo, writable, at http://127.0.0.1:18140/
cd wasm && npm run worker:dev                           # the Worker in local workerd at http://127.0.0.1:18141/
CLOUDFLARE_ACCOUNT_ID=<id> npm --prefix wasm run worker:deploy   # read-only browser build + Worker
CLOUDFLARE_ACCOUNT_ID=<id> npm --prefix wasm run worker:tail     # live logs with cpuTime per request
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

`wasm/web` writes 124 files (3.68 MiB) into php-wasm's MEMFS: the PHP sources, `guest/wp-fcgi`,
the static files and the seeded SQLite database. Each request goes through `wasm/worker-entry.php`,
the same entry the Worker uses.

- **Rendering.** Pages show in an iframe sandboxed with `allow-same-origin allow-forms` and no
  scripts.
- **Static files.** Theme CSS, inline `<style>` and its `url()` references, and images are
  fetched through the emulator's static-file path and turned into blob URLs.
- **Navigation.** Link clicks and form submits (GET and POST) become emulated requests, with a
  cookie jar and redirects.
- **Persistence.** After every non-GET request the SQLite file is saved to IndexedDB and restored
  on load. "Reset database" drops it.

Verified with agent-browser on the local preview (writable build):

- homepage styled: 3 stylesheets loaded;
- the link to `/?p=6` works;
- a comment posted on `/?p=1` survives a page reload ("database restored from IndexedDB");
- `admin`/`adminpass` logs in;
- `/wp-admin/edit-comments.php` lists the comment.

The homepage renders in 4.0-5.3 s, `/?p=6` in 6.3 s.

The public build (`VITE_READ_ONLY=1`) starts from the seed for every request and persists
nothing. It passes `read_only` to `worker-entry.php`, which applies the same rule as the Worker
(below).

## Cloudflare Workers (deployed, read-only)

**URL:** <https://wpasm-php-wasm.matej21.workers.dev>
- `/` and every WPASM page run the emulator in the Worker.
- `/browser/` is the read-only browser demo, served as static assets; it runs in the visitor's
  browser.

The Worker is `wasm/worker/worker.js`. It uses php-wasm's asyncify build, with the wasm imported as
a module.

- **Read-only.** `worker-entry.php` applies the rule to the path after `rawurldecode()`, as
  Gateway decodes and routes it:
  - only GET and HEAD are accepted (405 otherwise);
  - `/wp-admin`, `/wp-login.php`, comments, registration, xmlrpc, trackbacks and `wp-pass.php`
    return 403, case-insensitive and with any leading slashes.

  `wasm/tests/read-only-test.php` covers 18 cases, encoded ones included (`/wp-login%2ephp`,
  `/wp-%61dmin/`, `//wp-admin/`), natively and in php-wasm. The live Worker returns 403 for
  these. Every request also starts from a fresh copy of the seed database, and the guest file
  system is read-only.
- **No secrets in the bundle.** The only credentials are the upstream seed's public demo
  defaults (`wp`/`wppass` for the in-process shim, `admin`/`adminpass` in the seed), and the login
  is blocked.
- **Delete it:** `CLOUDFLARE_ACCOUNT_ID=da1f0966499880f106fb83e1a4d04331 npx wrangler delete --name wpasm-php-wasm`
  (run from `wasm/`).

**Measured on the live Worker** (wrangler tail, Workers Paid, 2026-12-11; 15 homepage requests,
6 cold and 9 warm, plus other pages):

| Measure | Result |
| --- | --- |
| CPU, warm homepage (`/`, 9.54M instr) | 6.9-10.9 s (median ~8.2 s) |
| CPU, cold homepage (new isolate) | 10.9-19.7 s (median ~13 s): wasm compile and tier-up add 3-9 s |
| CPU, other pages (all cold) | `/?p=6` 27.7 s; `/?feed=rss2` 20.9 s; `/?p=1` 5.8 s; `/?s=needle` 4.8 s; `style.css` (static) 0.2 s |
| Cold start | Startup Time (global scope) 57-102 ms. 6 of 15 homepage requests reached a new isolate, and those cost 3-9 s CPU more |
| Memory | No `exceededMemory` outcome; all 30+ requests `ok`. Wasm memory reported by the Worker: 92 MiB after a homepage, 77 MiB after smaller pages. Local workerd isolate after 5 pages: JS heap 7.6 MiB, ArrayBuffers 10 MiB, plus wasm 92 MiB, about 110 MiB of the 128 MB limit |
| Errors (wrangler tail) | none: no exceptions, no `exceededCpu` or `exceededMemory` |
| Bundle | 22.2 MB raw, 8.07 MB gzip (limit 10 MB); browser assets 39 MB as static assets |
| Output | live `/` is byte-identical to native PHP over MariaDB (apart from the timing comment) |

Why it is 2x slower than in Node: Liftoff-only wasm (no tier-up) is 1.3x slower in Node. The rest
is plausibly slower, shared CPUs, but that was not measured. `performance.now()` does not advance
during CPU work on a deployed Worker, so the timings come from tail's `cpuTime`.

**Cost.** Workers Paid charges $0.02 per million CPU-ms after 30M included a month: about
$0.0002 per page, $20 per 100,000 pages. `limits.cpu_ms` caps one request at 60 s.

A per-IP rate-limit binding is configured (6 emulated pages per 60 s, checked on the decoded
path), but it did not enforce in any test. From one IP:
- 8 parallel requests;
- 9 sequential ones over ~30 s;
- 10 sequential ones in 5 s.

All returned `success: true` and no 429. A crawler is the remaining cost risk; deleting the
Worker ends it.

## Recommendation

- **Browser demo:** done. Next would be serving it from the Worker with writes kept in the
  visitor's browser; that would mean relaxing the read-only rule for the browser build.
- **Workers:** it works, and memory fits, but every page costs 5-28 s of CPU (homepage 7-20 s)
  and as many seconds of wall time. It is a demo, not a site. Persistence would need the shim on Durable Object SQLite
  instead of a per-request seed copy.
- **Performance** is the emulator's: php-wasm costs a constant ~3.3x without JIT, a Worker another
  ~2x. Any speedup of the emulator carries over.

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
- Deploy round 1 (Claude subagent, `5237e43`): `changes`. Blocking findings:
  - the blocklist ran on the encoded path, so `/wp-login%2ephp` reached the login form live;
  - the same bypass in the browser build;
  - non-HTML responses broke the browser demo (and risked unescaped markup);
  - the admin's GET writes were not persisted;
  - the doc overclaimed read-only.

  All fixed in the following commit, with `wasm/tests/read-only-test.php`. Also fixed:
  - PHP fatals now give a 500 page;
  - `window.open` only for http(s);
  - redirect hops resolve against the previous hop, and 308 is followed;
  - cookie `Max-Age`;
  - the doc's wording.

  Won't fix (spike): base64 in the JSON (bodies are under 30 KB); the private-symbol memory probe
  (measurement only, php-wasm has no public accessor).
- Deploy round 2 (Claude subagent, `f3f9285`): `approve`. One nit fixed in the next commit:
  `/wp-admin%3F/` passed the rule. It was not exploitable (an empty 200), but it cost a full page;
  now 403 live.
