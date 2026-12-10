import { defineConfig } from 'vite';

export default defineConfig({
	root: 'web',
	base: './',
	assetsInclude: [/\.dat$/, /\.so$/, /\.la$/],
	optimizeDeps: { exclude: ['@php-wasm/web'] },
	build: { outDir: '../dist-web', emptyOutDir: true, target: 'esnext' },
});
