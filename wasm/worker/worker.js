// Cloudflare Worker: php-wasm (asyncify build) runs the pure-PHP x86-64 emulator, which runs the
// WPASM binary; its MySQL connection goes to the in-process SQLite shim. Public demo, read-only:
// only GET/HEAD, no wp-admin or login, and a fresh copy of the seed database for every request.
import { PHP, loadPHPRuntime, __private__dont__use } from '@php-wasm/universal';
import * as phpLoader from '../node_modules/@php-wasm/web-8-3/asyncify/php_8_3.js';
import phpModule from '../node_modules/@php-wasm/web-8-3/asyncify/8_3_37/php_8_3.wasm';
import appBin from '../web/public/app.bin';
import appIndex from '../web/public/app.json';

const BLOCKED = /^\/(wp-admin(\/|$)|wp-login\.php|wp-comments-post\.php|wp-register\.php|xmlrpc\.php|wp-trackback\.php|wp-pass\.php)/;

let phpPromise = null;
let requests = 0;

async function boot() {
	const t0 = performance.now();
	// workerd is neither a browser nor a web worker; the WEB code path only needs instantiateWasm.
	const loader = { ...phpLoader, init: (_runtime, options) => phpLoader.init('WEB', options) };
	const runtime = await loadPHPRuntime(loader, {
		instantiateWasm(imports, done) {
			WebAssembly.instantiate(phpModule, imports).then((instance) => done(instance, phpModule));
			return {};
		},
	});
	const php = new PHP(runtime);
	const bytes = new Uint8Array(appBin);
	for (const f of appIndex) {
		php.mkdir(f.path.slice(0, f.path.lastIndexOf('/')));
		php.writeFile(f.path, bytes.subarray(f.offset, f.offset + f.length));
	}
	return { php, bootMs: performance.now() - t0 };
}

function page(status, title, text) {
	return new Response(`<!doctype html><title>${title}</title><h1>${title}</h1><p>${text}</p><p><a href="/">Back to the homepage</a></p>`, {
		status,
		headers: { 'content-type': 'text/html; charset=utf-8' },
	});
}

export default {
	async fetch(request, env) {
		const url = new URL(request.url);
		if (request.method !== 'GET' && request.method !== 'HEAD') {
			return page(405, 'Read-only demo', 'This demo does not accept form submissions.');
		}
		if (BLOCKED.test(url.pathname)) {
			return page(403, 'Read-only demo', 'Logging in, the admin and comments are disabled in this public demo.');
		}
		const ip = request.headers.get('cf-connecting-ip') ?? 'unknown';
		// Gateway's rule: a path ending in / or .php runs the guest; anything else is a static file.
		const emulated = url.pathname.endsWith('/') || url.pathname.endsWith('.php');
		const limit = emulated ? await env.EMULATION_LIMIT.limit({ key: ip }) : { success: true };
		console.log(JSON.stringify({ rateLimit: limit, emulated }));
		if (!limit.success) {
			return page(429, 'Slow down', 'Each page costs about 10 seconds of CPU in this demo; try again in a minute.');
		}
		const cold = phpPromise === null;
		phpPromise ??= boot();
		const { php, bootMs } = await phpPromise;
		requests++;
		// A fresh copy of the seed for every request: nothing the guest writes outlives it.
		php.writeFile('/tmp/wordpress.sqlite', php.readFileAsBuffer('/app/var/wasm/wordpress.seed.sqlite'));
		for (const f of ['/tmp/wordpress.sqlite-wal', '/tmp/wordpress.sqlite-shm']) {
			if (php.fileExists(f)) php.unlink(f);
		}
		const headers = {};
		for (const name of ['user-agent', 'accept', 'accept-language', 'if-modified-since']) {
			const v = request.headers.get(name);
			if (v !== null) headers[name] = v;
		}
		php.writeFile(
			'/tmp/request.json',
			JSON.stringify({
				method: request.method,
				uri: url.pathname + url.search,
				headers,
				body: '',
				host: url.hostname,
				https: url.protocol === 'https:',
				sqlite_path: '/tmp/wordpress.sqlite',
			}),
		);
		const t1 = performance.now();
		const res = await php.run({
			code: "<?php ini_set('memory_limit', '96M'); $wasmRequestFile = '/tmp/request.json'; require '/app/wasm/worker-entry.php';",
		});
		// performance.now() only advances across I/O on deployed Workers: there, use cpuTime from wrangler tail.
		const runMs = performance.now() - t1;
		if (res.exitCode !== 0) {
			console.error('php failed', res.exitCode, res.errors.slice(0, 2000));
			return page(500, 'Error', 'The emulator failed on this request.');
		}
		const out = JSON.parse(res.text);
		const wasmMiB = Math.round(php[__private__dont__use].HEAPU8.length / 1048576);
		console.log(
			JSON.stringify({ uri: url.pathname + url.search, status: out.status, cold, bootMs: Math.round(bootMs), runMs: Math.round(runMs), wasmMiB, requests, ...out.stats }),
		);
		const h = new Headers();
		for (const [n, v] of out.headers) h.append(n, v);
		h.set('x-wpasm-instructions', String(out.stats.instructions));
		h.set('x-wpasm-cold', String(cold));
		h.set('x-wpasm-wasm-mib', String(wasmMiB));
		const body = Uint8Array.from(atob(out.body), (c) => c.charCodeAt(0));
		return new Response(request.method === 'HEAD' ? null : body, { status: out.status, headers: h });
	},
};
