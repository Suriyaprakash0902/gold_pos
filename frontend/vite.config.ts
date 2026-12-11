import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import path from 'node:path';

const backend = process.env.VITE_BACKEND_URL ?? 'http://127.0.0.1:8000';
// App is served under this sub-path (e.g. http://host/gold_pos/). Override with VITE_BASE_PATH=/ to serve at the root.
const basePath = `/${(process.env.VITE_BASE_PATH ?? '/gold_pos').replace(/^\/+|\/+$/g, '')}`.replace(/^\/$/, '');
const stripBase = (p: string) => p.slice(basePath.length) || '/';
const proxyTo = { target: backend, changeOrigin: false, rewrite: stripBase };

export default defineConfig({
  base: `${basePath}/`,
  plugins: [react(), tailwindcss()],
  resolve: { alias: { '@': path.resolve(__dirname, 'src') } },
  server: {
    port: 5173,
    // Same-origin proxy: Sanctum cookies stay first-party, no CORS needed in development.
    // /gold_pos/api/... is forwarded to the backend as /api/...
    proxy: {
      [`${basePath}/api`]: proxyTo,
      [`${basePath}/sanctum`]: proxyTo,
      [`${basePath}/storage`]: proxyTo,
    },
  },
  build: {
    sourcemap: false,
    chunkSizeWarningLimit: 700,
    rollupOptions: {
      output: {
        manualChunks: {
          react: ['react', 'react-dom', 'react-router-dom'],
          query: ['@tanstack/react-query', '@tanstack/react-table'],
          charts: ['recharts'],
        },
      },
    },
  },
  test: { environment: 'node' },
} as never);
