// The dashboard's browser tests: demo data (tools/demo.py) served by test/dashboard/serve.py without signing in
// (8795), with it (8796), as a new installation (8797) and as a read-only demo (8798). `npm run test:dashboard` runs
// them in shards side by side (test/dashboard/run.mjs), each with its own servers and data: TIDESIGHT_TEST_PORT is
// the first of a shard's four ports.
import { defineConfig } from '@playwright/test';

const python = process.env.TIDESIGHT_PYTHON || (process.platform === 'win32' ? 'py -3' : 'python3');

const port = Number(process.env.TIDESIGHT_TEST_PORT || 8795);

export default defineConfig({
  testDir: './test/dashboard',
  timeout: 90000, // a busy computer takes long to open a page
  expect: { timeout: 10000 },
  fullyParallel: true, // a shard is made of tests, not of files
  workers: 1, // the tests change properties and segments of one shared data directory
  reporter: [['list']],
  use: { baseURL: 'http://127.0.0.1:' + port, browserName: 'chromium',
    ...(process.env.TIDESIGHT_TEST_BROWSER ? { connectOptions: { wsEndpoint: process.env.TIDESIGHT_TEST_BROWSER } } : {}), trace: 'retain-on-failure', viewport: { width: 1400, height: 950 } },
  webServer: {
    command: `${python} test/dashboard/serve.py`,
    url: 'http://127.0.0.1:' + (port + 1) + '/health',
    reuseExistingServer: false,
    timeout: 120000,
    stdout: 'ignore',
    stderr: 'pipe',
  },
});
