// Pack the PHP files, the WPASM binary, its static files and the seeded SQLite database into
// web/public/app.bin + app.json (path, offset, length), which the browser page writes into MEMFS.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const repo = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const sqliteSrc = 'vendor-src/sqlite-database-integration/packages';
const roots = [
	['src', /\.php$/],
	['config.php', null],
	['wasm/bootstrap.php', null],
	['wasm/bench-entry.php', null],
	['wasm/worker-entry.php', null],
	['wasm/sqlite-seed.php', null],
	['wasm/sql-split.php', null],
	['wasm/src', /\.php$/],
	[`${sqliteSrc}/mysql-on-sqlite/src`, /\.php$/],
	[`${sqliteSrc}/mysql-proxy/src`, /\.php$/],
	['guest/wp-fcgi', null],
	['guest/static', null],
	['var/wasm/wordpress.seed.sqlite', null],
];
const files = [];
const walk = (rel, filter) => {
	const abs = path.join(repo, rel);
	if (fs.statSync(abs).isDirectory()) {
		for (const name of fs.readdirSync(abs).sort()) walk(path.join(rel, name), filter);
	} else if (!filter || filter.test(rel)) {
		files.push(rel);
	}
};
for (const [rel, filter] of roots) walk(rel, filter);
const index = [];
const chunks = [];
let offset = 0;
for (const rel of files) {
	const data = fs.readFileSync(path.join(repo, rel));
	index.push({ path: '/app/' + rel, offset, length: data.length });
	chunks.push(data);
	offset += data.length;
}
const out = path.join(repo, 'wasm/web/public');
fs.mkdirSync(out, { recursive: true });
fs.writeFileSync(path.join(out, 'app.bin'), Buffer.concat(chunks));
fs.writeFileSync(path.join(out, 'app.json'), JSON.stringify(index));
console.log(`${files.length} files, ${(offset / 1048576).toFixed(2)} MiB -> wasm/web/public/app.bin`);
