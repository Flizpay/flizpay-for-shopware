const { defineConfig } = require('@playwright/test');
module.exports = defineConfig({
  testDir: '.',
  testMatch: '*.spec.cjs',
  workers: 1,
  use: { baseURL: process.env.SHOPWARE_URL || 'http://localhost:18082', viewport: { width: 1440, height: 1100 } },
});
