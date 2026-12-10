// Run the WPASM emulator inside php-wasm (PHP 8.3 compiled to WebAssembly) under Node.
// Usage: node wasm/run-node.mjs [--runs=N] [--out=DIR] [--db=mysql|sqlite] /uri ...
import { PHP, __private__dont__use } from '@php-wasm/universal';
import { loadNodeRuntime, createNodeFsMountHandler } from '@php-wasm/node';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import fs from 'node:fs';

const repo = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const args = process.argv.slice(2);
const opt = (name, def) => {
	const a = args.find((x) => x.startsWith(`--${name}=`));
	return a ? a.slice(name.length + 3) : def;
};
const uris = args.filter((a) => !a.startsWith('--'));
const runs = Number(opt('runs', '1'));
const outDir = opt('out', null);
const db = opt('db', 'mysql');

const t0 = performance.now();
const php = new PHP(await loadNodeRuntime('8.3', { emscriptenOptions: { processId: 1 } }));
await php.mount('/app', createNodeFsMountHandler(repo));
if (outDir) {
	php.mkdir('/out');
	await php.mount('/out', createNodeFsMountHandler(path.resolve(outDir)));
}
if (db === 'sqlite') {
	// The database lives in php-wasm's in-memory FS, as it would in a Worker or a browser tab.
	php.writeFile('/tmp/wordpress.sqlite', fs.readFileSync(path.join(repo, 'var/wasm/wordpress.seed.sqlite')));
}
const tBoot = performance.now() - t0;

const config =
	db === 'sqlite'
		? `['db_host' => '127.0.0.1', 'db_port' => 3306, 'db_user' => 'wp', 'db_pass' => 'wppass', 'db_name' => 'wordpress', 'sqlite_path' => '/tmp/wordpress.sqlite']`
		: `['db_host' => '127.0.0.1', 'db_port' => 33325, 'db_user' => 'wp', 'db_pass' => 'wppass', 'db_name' => 'wordpress']`;
const code = `<?php
ini_set('memory_limit', '2G');
$wasmUris = ${JSON.stringify(uris.length ? uris : ['/'])};
$wasmRuns = ${runs};
$wasmConfig = ${config};
$wasmOutDir = ${outDir ? "'/out'" : 'null'};
require '/app/wasm/bench-entry.php';
`;
const res = await php.run({ code });
process.stdout.write(res.text);
if (res.errors) process.stderr.write(res.errors);
const mem = process.memoryUsage();
process.stderr.write(
	JSON.stringify({
		bootMs: Math.round(tBoot),
		exitCode: res.exitCode,
		nodeRssMiB: Math.round(mem.rss / 1048576),
		arrayBuffersMiB: Math.round(mem.arrayBuffers / 1048576),
		// php-wasm linear memory after the runs: the part a Worker isolate's 128 MB must hold.
		wasmMemoryMiB: Math.round(php[__private__dont__use].HEAPU8.length / 1048576),
		heapUsedMiB: Math.round(mem.heapUsed / 1048576),
	}) + '\n',
);
php.exit();
