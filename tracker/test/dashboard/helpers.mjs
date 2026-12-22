// What the dashboard's tests share: the servers of test/dashboard/serve.py, opening a page, calling the API as the page
// does, signing in. No test may leave an error in the page, except those it expects: test.use({ allowed: /…/ }).
import { fileURLToPath } from 'node:url';
import { expect, test as base } from '@playwright/test';

export { expect };
export const PORT = Number(process.env.TIDESIGHT_TEST_PORT || 8795);
export const at = (n, path = '/dashboard/') => 'http://127.0.0.1:' + (PORT + n) + path;
export const OPEN = at(0);
export const AUTH = at(1);
export const FRESH = at(2); // no user yet (test/dashboard/serve.py)
export const DEMO = at(3); // [dashboard] demo: read-only, open to anyone
export const SETUP_CODE = fileURLToPath(new URL('./.data/' + PORT + '/setup/data/setup-code.txt', import.meta.url));
export const DATA_DIR = fileURLToPath(new URL('./.data/' + PORT + '/data/', import.meta.url)); // the data of 8795 and 8796

export const test = base.extend({
  allowed: [/^$/, { option: true }],
  errors: [async ({ page, allowed }, use) => {
    const errors = [];
    const expected = [/status of 401/, allowed];
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('console', (m) => { if (m.type() === 'error' && !expected.some((re) => re.test(m.text()))) errors.push(m.text()); });
    await use(errors);
    expect(errors, 'errors in the page').toEqual([]);
  }, { auto: true }],
});

// The previous view stays on screen until the next one is ready (main.js, render): mark it, then wait for its
// replacement, so that nothing is read or clicked in the view being left.
export async function open(page, hash = '#/overview', base = OPEN) {
  await page.evaluate((url) => {
    const grid = document.querySelector('#view > .grid');
    if (grid && location.href !== url) grid.dataset.stale = '1';
  }, base + hash).catch(() => {});
  await page.goto(base + hash);
  await expect(page.locator('#view > .grid:not([data-stale])')).toBeVisible();
  await page.waitForLoadState('networkidle');
}
export const hashParams = (page) => new URLSearchParams(new URL(page.url()).hash.split('?')[1] || '');
export const view = (page) => new URL(page.url()).hash.split('?')[0];
// Go to another view as a link does: the page stays loaded.
export const go = (page, hash) => page.evaluate((h) => { location.hash = h; }, hash);

// A call to the API as the page makes it: [status, body].
export const api = (page, method, path, body) => page.evaluate(async ([m, p, b]) => {
  const r = await fetch('api/' + p, { method: m, headers: { 'X-Tidesight': '1', 'Content-Type': 'application/json' }, body: b ? JSON.stringify(b) : undefined });
  return [r.status, await r.json().catch(() => null)];
}, [method, path, body]);

export async function signIn(page, user = 'admin', password = 'test-pass') {
  await page.goto(AUTH);
  await page.getByLabel('User name').fill(user);
  await page.getByLabel('Password', { exact: true }).fill(password);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.locator('#view > .grid')).toBeVisible();
}

export const json = (body, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(body) });
