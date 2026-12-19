import { defineConfig } from 'vite';
import { resolve } from 'node:path';

export default defineConfig({
  // The manifest keys entries relative to the root, so the views keep looking up `resources/...`.
  root: resolve(import.meta.dirname, 'packages/core'),
  publicDir: false,
  build: {
    emptyOutDir: true,
    manifest: 'manifest.json',
    outDir: resolve(import.meta.dirname, 'packages/core/public/vendor/elastic-audit'),
    rollupOptions: {
      input: {
        styles: resolve(import.meta.dirname, 'packages/core/resources/css/elastic-audit.css'),
        alpine: resolve(import.meta.dirname, 'packages/core/resources/js/alpine.js'),
        chart: resolve(import.meta.dirname, 'packages/core/resources/js/chart.js'),
      },
      output: {
        assetFileNames: '[name]-[hash][extname]',
        entryFileNames: '[name]-[hash].js',
      },
    },
  },
});
