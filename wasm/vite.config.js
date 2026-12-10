import { defineConfig } from 'vite';

// Output goes to dist-web/browser/, which the Worker serves as static assets at /browser/.
export default defineConfig({
	root: 'web',
	base: './',
	assetsInclude: [/\.dat$/, /\.so$/, /\.la$/],
	optimizeDeps: { exclude: ['@php-wasm/web-8-3'] },
	build: { outDir: '../dist-web/browser', emptyOutDir: true, target: 'esnext' },
});
