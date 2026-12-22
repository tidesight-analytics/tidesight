// Runs the dashboard's browser tests in shards side by side, each with its own servers, ports and demo data.
//   npm run test:dashboard                      every test, in 3 shards
//   npm run test:dashboard -- --shards 1        one after the other
//   npm run test:dashboard -- -g "properties"   Playwright's own options go through
import { spawn, spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const TRACKER = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const require = createRequire(import.meta.url);
const cli = resolve(dirname(require.resolve('@playwright/test/package.json')), 'cli.js');
const { chromium } = require('@playwright/test');
const args = process.argv.slice(2);
const at = args.indexOf('--shards');
const shards = at < 0 ? 3 : Math.max(1, Number(args.splice(at, 2)[1]) || 1);
const first = Number(process.env.TIDESIGHT_TEST_PORT || 8795);

const [python, ...pyArgs] = (process.env.TIDESIGHT_PYTHON || (process.platform === 'win32' ? 'py -3' : 'python3')).split(' ');
const demo = mkdtempSync(join(tmpdir(), 'tidesight-test-demo-')); // made once, copied by each shard's server
process.on('exit', () => rmSync(demo, { recursive: true, force: true }));
const made = spawnSync(python, [...pyArgs, 'test/dashboard/serve.py', '--build', demo], { cwd: TRACKER, stdio: ['ignore', 'ignore', 'inherit'] });
if (made.status !== 0) throw new Error('the demo data could not be made');

// One browser for every shard (each test has its own context), killed at the end: on a busy machine closing one can take
// most of a minute, which every shard, and every worker restarted after a failure, would wait for.
const browser = await chromium.launchServer();

const run = (i) => new Promise((done) => {
  let out = '';
  const p = spawn(process.execPath, [cli, 'test', '-c', 'playwright.dashboard.config.mjs', '--shard', (i + 1) + '/' + shards,
    '--pass-with-no-tests', '--output', 'test-results/dashboard-' + (i + 1), ...args],
  { cwd: TRACKER, env: { ...process.env, TIDESIGHT_TEST_PORT: String(first + i * 10), TIDESIGHT_TEST_DEMO: demo,
    TIDESIGHT_TEST_BROWSER: browser.wsEndpoint() }, stdio: ['ignore', 'pipe', 'pipe'] });
  p.stdout.on('data', (d) => { out += d; });
  p.stderr.on('data', (d) => { out += d; });
  p.on('exit', (code) => { // 'exit', not 'close': a server that outlives its shard must not hold the run back
    console.log('---- shard ' + (i + 1) + '/' + shards + (code ? ': FAILED' : '') + '\n' + out.trim());
    done(code || 0);
  });
});
const codes = await Promise.all(Array.from({ length: shards }, (_, i) => run(i)));
browser.process().kill(); // not waited for: on a busy machine its processes take long to go
process.exit(codes.some(Boolean) ? 1 : 0);
