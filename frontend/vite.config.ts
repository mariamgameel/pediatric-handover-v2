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

    if (!apiBaseUrl || !/^https?:\/\//i.test(apiBaseUrl)) {
      throw new Error(
        `[Build blocked] VITE_API_BASE_URL must be an absolute URL (e.g. https://API_ORIGIN/api/v1) in production builds, got "${apiBaseUrl || '(empty)'}". Create frontend/.env.production from .env.production.example or set VITE_API_BASE_URL in the environment.`,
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
    },
  };
});
