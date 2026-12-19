import { defineConfig } from 'vitest/config';
import react from '@vitejs/plugin-react';
import path from 'node:path';

process.env.TZ = 'Asia/Jakarta';

export default defineConfig({
    plugins: [react()],
    resolve: {
        tsconfigPaths: true,
        alias: {
            // Test-only: the brand generators are the source of truth for the
            // derived token set, and are pinned from Vitest. They are never
            // aliased in vite.config.ts, so none of this reaches a bundle.
            '@brand': path.resolve(import.meta.dirname, 'resources/brand'),
            // Test-only, same reasoning: source-guard scripts export their
            // rule tables for direct testing. Never aliased in vite.config.ts.
            '@scripts': path.resolve(import.meta.dirname, 'scripts'),
        },
    },
    test: {
        environment: 'jsdom',
        pool: 'vmThreads',
        fsModuleCache: !process.env.CI,
        globals: true,
        testTimeout: 15_000,
        env: { TZ: 'Asia/Jakarta' },
        expect: { requireAssertions: true },
        setupFiles: ['./resources/js/test/setup.ts'],
        include: ['resources/js/**/*.test.{ts,tsx}'],
        coverage: {
            provider: 'v8',
            reporter: ['text', 'html', 'json-summary'],
            include: ['resources/js/**/*.{ts,tsx}'],
            exclude: [
                'resources/js/**/*.test.{ts,tsx}',
                'resources/js/**/*.examples.tsx',
                'resources/js/test/**',
                'resources/js/types/**',
                'resources/js/app.tsx',
            ],
            thresholds: {
                lines: 95,
                functions: 95,
                branches: 93,
            },
        },
    },
});
