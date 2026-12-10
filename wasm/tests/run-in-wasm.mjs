// Run a PHP script of this repo inside php-wasm 8.3: node wasm/tests/run-in-wasm.mjs wasm/tests/shim-test.php
import { PHP } from '@php-wasm/universal';
import { loadNodeRuntime, createNodeFsMountHandler } from '@php-wasm/node';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const repo = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const php = new PHP(await loadNodeRuntime('8.3', { emscriptenOptions: { processId: 1 } }));
await php.mount('/app', createNodeFsMountHandler(repo));
const res = await php.run({ scriptPath: '/app/' + process.argv[2] });
process.stdout.write(res.text);
if (res.errors) process.stderr.write(res.errors);
php.exit();
process.exitCode = res.exitCode;
