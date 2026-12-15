import { defineConfig } from 'vitest/config';

// Pinned here so vitest never walks up to the Laravel app's vite.config.ts.
export default defineConfig({ test: { include: ['src/**/*.test.ts'] } });
