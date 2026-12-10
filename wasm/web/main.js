// Renders the WPASM homepage entirely in the browser: php-wasm runs the pure-PHP x86-64 emulator,
// which runs the WPASM binary; its MySQL connection goes to the in-process SQLite shim.
import { PHP } from '@php-wasm/universal';
import { loadWebRuntime } from '@php-wasm/web';

const status = document.getElementById('status');
const say = (s) => {
	status.textContent = s;
};
const uri = new URLSearchParams(location.search).get('uri') || '/';

const t0 = performance.now();
const [runtime, index, bin] = await Promise.all([
	loadWebRuntime('8.3'),
	fetch('./app.json').then((r) => r.json()),
	fetch('./app.bin').then((r) => r.arrayBuffer()),
]);
const php = new PHP(runtime);
for (const f of index) {
	php.mkdir(f.path.slice(0, f.path.lastIndexOf('/')));
	php.writeFile(f.path, new Uint8Array(bin, f.offset, f.length));
}
php.writeFile('/tmp/wordpress.sqlite', php.readFileAsBuffer('/app/var/wasm/wordpress.seed.sqlite'));
php.mkdir('/out');
const tBoot = performance.now() - t0;
say(`booted in ${Math.round(tBoot)} ms, rendering ${uri}…`);

// Inputs go in as a JSON file, never into PHP source.
php.writeFile(
	'/tmp/wasm-args.json',
	JSON.stringify({
		uris: [uri],
		runs: 1,
		config: { db_host: '127.0.0.1', db_port: 3306, db_user: 'wp', db_pass: 'wppass', db_name: 'wordpress', sqlite_path: '/tmp/wordpress.sqlite' },
		outDir: '/out',
	}),
);
const code = `<?php
ini_set('memory_limit', '1G');
$wasmArgsFile = '/tmp/wasm-args.json';
require '/app/wasm/bench-entry.php';
`;
const t1 = performance.now();
const res = await php.run({ code });
const tRun = performance.now() - t1;
if (res.exitCode !== 0) {
	say(`PHP failed (exit ${res.exitCode}): ${res.errors}`);
	throw new Error(res.errors);
}
const stats = JSON.parse(res.text.trim().split('\n').pop());
const name = (uri.replace(/[^A-Za-z0-9]+/g, '_') || 'root') + '.html';
document.getElementById('page').srcdoc = php.readFileAsText('/out/' + name);
const result = { bootMs: Math.round(tBoot), renderMs: Math.round(tRun), ...stats };
window.wpasmResult = result;
say(
	`HTTP ${stats.status}, ${stats.bytes} bytes, ${(stats.instructions / 1e6).toFixed(2)}M guest instructions, ` +
		`render ${(tRun / 1000).toFixed(2)} s (boot ${(tBoot / 1000).toFixed(2)} s), PHP peak ${stats.peakRealMiB} MiB, ` +
		`${typeof WebAssembly.Suspending === 'function' ? 'JSPI' : 'asyncify'}`,
);
