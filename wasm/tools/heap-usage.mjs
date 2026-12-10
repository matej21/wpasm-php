// V8 heap usage of a running workerd isolate via its inspector (wrangler dev):
// node wasm/tools/heap-usage.mjs ws://127.0.0.1:<port>/core:user:<worker>
const ws = new WebSocket(process.argv[2]);
ws.onopen = () => ws.send(JSON.stringify({ id: 1, method: 'Runtime.getHeapUsage' }));
ws.onmessage = (e) => {
	const m = JSON.parse(e.data);
	if (m.id !== 1) return;
	const r = m.result ?? {};
	const mib = (n) => (n === undefined ? null : Math.round((n / 1048576) * 10) / 10);
	console.log(JSON.stringify({ usedMiB: mib(r.usedSize), totalMiB: mib(r.totalSize), embedderMiB: mib(r.embedderHeapUsedSize), backingStorageMiB: mib(r.backingStorageSize), raw: r }));
	ws.close();
};
ws.onerror = (e) => {
	console.error('inspector error', e.message);
	process.exit(1);
};
