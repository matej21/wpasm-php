// Cloudflare Worker: php-wasm (asyncify build) runs the pure-PHP x86-64 emulator, which runs the
// WPASM binary; its MySQL connection goes to the in-process SQLite shim. Public demo, read-only:
// worker-entry.php refuses non-GET requests and the admin, login and comment paths, and every
// request starts from a fresh copy of the seed database.
import { PHP, loadPHPRuntime, __private__dont__use } from '@php-wasm/universal';
import * as phpLoader from '../node_modules/@php-wasm/web-8-3/asyncify/php_8_3.js';
import phpModule from '../node_modules/@php-wasm/web-8-3/asyncify/8_3_37/php_8_3.wasm';
import appBin from '../web/public/app.bin';
import appIndex from '../web/public/app.json';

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

/** The JSON worker-entry.php prints, checked once here. */
function parseOutput(text) {
	const out = JSON.parse(text);
	const ok =
		Number.isInteger(out?.status) &&
		Array.isArray(out.headers) &&
		out.headers.every((h) => Array.isArray(h) && h.length === 2 && typeof h[0] === 'string' && typeof h[1] === 'string') &&
		typeof out.body === 'string' &&
		typeof out.stats === 'object' &&
		out.stats !== null;
	if (!ok) throw new Error('unexpected output from worker-entry.php');
	return out;
}

export default {
	async fetch(request, env) {
		const url = new URL(request.url);
		let path;
		try {
			path = decodeURIComponent(url.pathname);
		} catch {
			return page(400, 'Bad request', 'The path is not valid percent-encoding.');
		}
		// Gateway's rule on the decoded path: ending in / or .php runs the guest, anything else is a static file.
		const emulated = path.endsWith('/') || path.toLowerCase().endsWith('.php');
		const ip = request.headers.get('cf-connecting-ip') ?? 'unknown';
		const limit = emulated ? await env.EMULATION_LIMIT.limit({ key: ip }) : { success: true };
		if (!limit.success) {
			return page(429, 'Slow down', 'Each page costs about 10 seconds of CPU in this demo; try again in a minute.');
		}
		const cold = phpPromise === null;
		phpPromise ??= boot();
		const { php, bootMs } = await phpPromise;
		requests++;
		// A fresh copy of the seed for every request: nothing the guest writes outlives it.
		php.writeFile('/tmp/wordpress.sqlite', php.readFileAsBuffer('/app/var/wasm/wordpress.seed.sqlite'));
		for (const f of ['/tmp/wordpress.sqlite-wal', '/tmp/wordpress.sqlite-shm', '/tmp/wordpress.sqlite-journal']) {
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
				read_only: true,
			}),
		);
		let out;
		try {
			const res = await php.run({
				code: "<?php ini_set('memory_limit', '96M'); $wasmRequestFile = '/tmp/request.json'; require '/app/wasm/worker-entry.php';",
			});
			out = parseOutput(res.text);
		} catch (err) {
			console.error('php failed', String(err).slice(0, 2000));
			return page(500, 'Error', 'The emulator failed on this request.');
		}
		// Wasm linear memory size for the 128 MB budget; php-wasm has no public accessor for it.
		const wasmMiB = Math.round(php[__private__dont__use].HEAPU8.length / 1048576);
		// performance.now() only advances across I/O on deployed Workers: there, use cpuTime from wrangler tail.
		console.log(
			JSON.stringify({ uri: url.pathname + url.search, status: out.status, cold, bootMs: Math.round(bootMs), rateLimit: limit.success, wasmMiB, requests, ...out.stats }),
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
