// WPASM entirely in the browser: php-wasm runs the pure-PHP x86-64 emulator, which runs the WPASM
// binary; its MySQL connection goes to the in-process SQLite shim. Links, forms, cookies and
// static files (theme CSS, images) are routed through the emulator. The SQLite file is kept in
// IndexedDB, unless the page is built read-only (VITE_READ_ONLY=1, the public demo); the read-only
// rule itself is enforced by worker-entry.php on the decoded path, as for the Worker.
import { PHP, loadPHPRuntime } from '@php-wasm/universal';
import { getPHPLoaderModule } from '@php-wasm/web-8-3';

const READ_ONLY = import.meta.env.VITE_READ_ONLY === '1';
const ORIGIN = 'http://localhost';
const DB = '/tmp/wordpress.sqlite';

const $ = (id) => document.getElementById(id);
const say = (s) => {
	$('status').textContent = s;
};

// --- IndexedDB persistence of the SQLite file -------------------------------------------------
function idb() {
	return new Promise((resolve, reject) => {
		const open = indexedDB.open('wpasm-php', 1);
		open.onupgradeneeded = () => open.result.createObjectStore('files');
		open.onsuccess = () => resolve(open.result);
		open.onerror = () => reject(open.error);
	});
}
async function idbOp(mode, fn) {
	const db = await idb();
	return new Promise((resolve, reject) => {
		const req = fn(db.transaction('files', mode).objectStore('files'));
		req.onsuccess = () => resolve(req.result);
		req.onerror = () => reject(req.error);
	});
}
const loadSavedDb = () => idbOp('readonly', (s) => s.get('wordpress.sqlite'));
const saveDb = (bytes) => idbOp('readwrite', (s) => s.put(bytes, 'wordpress.sqlite'));
const deleteSavedDb = () => idbOp('readwrite', (s) => s.delete('wordpress.sqlite'));

// --- PHP runtime and the app files -------------------------------------------------------------
const t0 = performance.now();
const [runtime, index, bin] = await Promise.all([
	getPHPLoaderModule().then((loader) => loadPHPRuntime(loader)),
	fetch('./app.json').then((r) => r.json()),
	fetch('./app.bin').then((r) => r.arrayBuffer()),
]);
const php = new PHP(runtime);
for (const f of index) {
	php.mkdir(f.path.slice(0, f.path.lastIndexOf('/')));
	php.writeFile(f.path, new Uint8Array(bin, f.offset, f.length));
}
const saved = READ_ONLY ? undefined : await loadSavedDb();
php.writeFile(DB, saved ?? php.readFileAsBuffer('/app/var/wasm/wordpress.seed.sqlite'));
const bootMs = Math.round(performance.now() - t0);

// --- One HTTP request through the emulator -------------------------------------------------------
const cookies = new Map();
let busy = Promise.resolve();

async function request(method, uri, body = '', contentType = '') {
	const run = busy.then(async () => {
		const headers = { 'user-agent': navigator.userAgent };
		if (cookies.size) headers.cookie = [...cookies].map(([k, v]) => `${k}=${v}`).join('; ');
		if (contentType) headers['content-type'] = contentType;
		if (READ_ONLY) php.writeFile(DB, php.readFileAsBuffer('/app/var/wasm/wordpress.seed.sqlite'));
		php.writeFile(
			'/tmp/request.json',
			JSON.stringify({ method, uri, headers, body, host: 'localhost', https: false, sqlite_path: DB, read_only: READ_ONLY }),
		);
		const t = performance.now();
		// php.run throws on a PHP fatal error; navigate()'s caller reports it.
		const res = await php.run({
			code: "<?php ini_set('memory_limit', '256M'); $wasmRequestFile = '/tmp/request.json'; require '/app/wasm/worker-entry.php';",
		});
		const out = parseOutput(res.text);
		for (const [name, value] of out.headers) {
			if (name.toLowerCase() === 'set-cookie') storeCookie(value);
		}
		// WPASM's admin also writes on GET (approve, delete links): save after every emulated request.
		if (!READ_ONLY && out.stats.emulated) await saveDb(php.readFileAsBuffer(DB));
		return { ...out, ms: performance.now() - t, body: Uint8Array.from(atob(out.body), (c) => c.charCodeAt(0)) };
	});
	busy = run.catch(() => {});
	return run;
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

/** One Set-Cookie header into the jar (single site, so Path and Domain are ignored). */
function storeCookie(value) {
	const [pair, ...attrs] = value.split(';');
	const eq = pair.indexOf('=');
	if (eq <= 0) return;
	const name = pair.slice(0, eq).trim();
	const attr = (key) => attrs.map((a) => a.trim()).find((a) => a.toLowerCase().startsWith(key + '='))?.slice(key.length + 1);
	const maxAge = attr('max-age');
	const expires = attr('expires');
	const expired = (maxAge !== undefined && Number(maxAge) <= 0) || (expires !== undefined && Date.parse(expires) < Date.now());
	if (expired) cookies.delete(name);
	else cookies.set(name, pair.slice(eq + 1).trim());
}

/** Open a link that leaves the emulated site, but only plain web links. */
function openExternal(url) {
	if (url.protocol === 'http:' || url.protocol === 'https:') window.open(url.href, '_blank', 'noopener');
}

const header = (res, name) => res.headers.find(([n]) => n.toLowerCase() === name)?.[1];

// --- Static files (CSS with its url() references, images) as blob URLs ---------------------------
const blobs = new Map();
async function staticUrl(path) {
	if (blobs.has(path)) return blobs.get(path);
	const res = await request('GET', path);
	if (res.status !== 200) return path;
	const type = header(res, 'content-type') ?? 'application/octet-stream';
	let body = res.body;
	if (type.startsWith('text/css')) {
		body = new TextEncoder().encode(await rewriteCss(new TextDecoder().decode(body), path));
	}
	const url = URL.createObjectURL(new Blob([body], { type }));
	blobs.set(path, url);
	return url;
}

/** Point the url(...) references of a stylesheet at blob URLs of the emulator's static files. */
async function rewriteCss(css, basePath) {
	for (const m of [...css.matchAll(/url\(\s*['"]?([^'")]+)['"]?\s*\)/g)]) {
		const target = new URL(m[1], ORIGIN + basePath);
		if (target.origin === ORIGIN) css = css.replace(m[0], `url("${await staticUrl(target.pathname)}")`);
	}
	return css;
}

// --- Navigation --------------------------------------------------------------------------------
let current = '/';

async function navigate(method, uri, body = '', contentType = '') {
	const target = new URL(uri, ORIGIN + current);
	if (target.origin !== ORIGIN) {
		openExternal(target);
		return;
	}
	let path = target.pathname + target.search;
	say(`${method} ${path}…`);
	let res = await request(method, path, body, contentType);
	for (let hops = 0; [301, 302, 303, 307, 308].includes(res.status) && header(res, 'location') && hops < 5; hops++) {
		const next = new URL(header(res, 'location'), ORIGIN + path);
		if (next.origin !== ORIGIN) {
			openExternal(next);
			break;
		}
		path = next.pathname + next.search;
		res = await request('GET', path);
	}
	current = path;
	$('uri').value = current;
	history.replaceState(null, '', `?uri=${encodeURIComponent(current)}`);
	const type = header(res, 'content-type') ?? '';
	const text = new TextDecoder().decode(res.body);
	let doc;
	if (type.includes('html')) {
		doc = new DOMParser().parseFromString(text, 'text/html');
	} else {
		// Feeds, plain-text errors: shown as text, never parsed as markup.
		doc = document.implementation.createHTMLDocument('');
		doc.body.append(Object.assign(doc.createElement('pre'), { textContent: text }));
	}
	for (const el of doc.querySelectorAll('link[rel~="stylesheet"][href], img[src], input[type="image"][src]')) {
		const attr = el.hasAttribute('href') ? 'href' : 'src';
		const u = new URL(el.getAttribute(attr), ORIGIN + current);
		if (u.origin === ORIGIN) el.setAttribute(attr, await staticUrl(u.pathname));
	}
	for (const el of doc.querySelectorAll('style')) el.textContent = await rewriteCss(el.textContent, target.pathname);
	const frame = $('page');
	frame.srcdoc = '<!doctype html>' + doc.documentElement.outerHTML;
	frame.onload = () => wire(frame.contentDocument);
	const engine = typeof WebAssembly.Suspending === 'function' ? 'JSPI' : 'asyncify';
	say(
		`HTTP ${res.status}, ${res.body.length} bytes, ${(res.stats.instructions / 1e6).toFixed(2)}M guest instructions, ` +
			`${(res.ms / 1000).toFixed(2)} s, ${res.stats.sqliteQueries} SQLite queries, PHP peak ${res.stats.phpPeakMiB} MiB, ${engine}, boot ${bootMs} ms`,
	);
	window.wpasmResult = { status: res.status, uri: current, bytes: res.body.length, ms: Math.round(res.ms), bootMs, ...res.stats };
}

function wire(doc) {
	doc.addEventListener('click', (e) => {
		const a = e.target.closest('a[href]');
		if (!a || a.getAttribute('href').startsWith('#')) return;
		e.preventDefault();
		navigate('GET', a.getAttribute('href')).catch(fail);
	});
	doc.addEventListener('submit', (e) => {
		e.preventDefault();
		const form = e.target;
		const data = new URLSearchParams(new FormData(form, e.submitter)).toString();
		const action = form.getAttribute('action') || current;
		if ((form.getAttribute('method') || 'get').toLowerCase() === 'post') {
			navigate('POST', action, data, 'application/x-www-form-urlencoded').catch(fail);
		} else {
			const u = new URL(action, ORIGIN + current);
			u.search = data;
			navigate('GET', u.pathname + u.search).catch(fail);
		}
	});
}

function fail(err) {
	say(String(err));
	console.error(err);
}

$('go').onsubmit = (e) => {
	e.preventDefault();
	navigate('GET', $('uri').value || '/').catch(fail);
};
$('reset').hidden = READ_ONLY;
$('reset').onclick = async () => {
	await deleteSavedDb();
	location.reload();
};
$('mode').textContent = READ_ONLY ? 'read-only demo' : saved ? 'database restored from IndexedDB' : 'fresh database';
const startUri = new URLSearchParams(location.search).get('uri') ?? '/';
await navigate('GET', startUri.startsWith('/') && !startUri.startsWith('//') ? startUri : '/').catch(fail);
