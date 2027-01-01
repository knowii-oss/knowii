import { defineConfig } from 'vitest/config';

// The same zone for every machine, as in apps/knowii/vitest.config.mts. Before the workers start
process.env['TZ'] = 'UTC';

export default defineConfig({
  resolve: {
    tsconfigPaths: true,
  },
  root: import.meta.dirname,
  cacheDir: '../../node_modules/.vite/libs/common',

  plugins: [],

  test: {
    watch: false,
    globals: true,
    environment: 'node',
    include: ['src/**/*.{test,spec}.{js,mjs,cjs,ts,mts,cts,jsx,tsx}'],
    reporters: ['default'],
    coverage: {
      reportsDirectory: '../../coverage/libs/common',
      provider: 'v8',
    },
  },
});
