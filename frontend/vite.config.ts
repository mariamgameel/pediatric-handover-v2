/// <reference types="vitest/config" />
import path from 'node:path';
import react from '@vitejs/plugin-react';
import { defineConfig, loadEnv } from 'vite';

export default defineConfig(({ command, mode }) => {
  if (command === 'build' && mode === 'production') {
    const loadedEnv = loadEnv(mode, process.cwd(), 'VITE_');
    const apiBaseUrl = (
      process.env.VITE_API_BASE_URL ??
      loadedEnv.VITE_API_BASE_URL ??
      ''
    ).trim();
    const sameOrigin =
      (
        process.env.VITE_SAME_ORIGIN ??
        loadedEnv.VITE_SAME_ORIGIN ??
        ''
      )
        .trim()
        .toLowerCase() === 'true';

    const isAbsoluteUrl = /^https?:\/\//i.test(apiBaseUrl);
    const isAllowedRelative = sameOrigin && apiBaseUrl.startsWith('/');

    if (!apiBaseUrl || (!isAbsoluteUrl && !isAllowedRelative)) {
      throw new Error(
        `[Build blocked] VITE_API_BASE_URL must be an absolute URL in production builds (got "${apiBaseUrl || '(empty)'}"), unless VITE_SAME_ORIGIN=true is set for single-domain deployment.`,
      );
    }
  }

  return {
    plugins: [react()],
    resolve: {
      alias: {
        '@': path.resolve(__dirname, './src'),
      },
    },
    build: {
      rollupOptions: {
        output: {
          manualChunks: {
            'react-vendor': ['react', 'react-dom', 'react-router-dom'],
            'query-vendor': ['@tanstack/react-query'],
            'form-vendor': ['react-hook-form', '@hookform/resolvers', 'zod'],
            'icons-vendor': ['lucide-react'],
          },
        },
      },
    },
    server: {
      port: 5173,
      proxy: {
        '/api': {
          target: 'http://127.0.0.1:8000',
          changeOrigin: true,
        },
      },
    },
    test: {
      globals: true,
      environment: 'jsdom',
      setupFiles: ['./src/test/setup.ts'],
      css: false,
      env: {
        VITE_GOOGLE_CLIENT_ID: '',
      },
    },
  };
});
