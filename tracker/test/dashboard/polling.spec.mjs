// Pages that refresh themselves: one timer each, only while they are shown, and a failed call does not end it.
import { api, AUTH, expect, go, json, open, signIn, test } from './helpers.mjs';

test.use({ allowed: /status of 50[0-9]/ });

// What the page asks for from now on.
const calls = (page, re) => { const seen = []; page.on('request', (r) => { if (re.test(r.url())) seen.push(r.url()); }); return seen; };
// Move the page's clock on, then let what that started come to its end.
const later = async (page, ms) => {
  let open = 0;
  const started = () => { open++; }, ended = () => { open--; };
  page.on('request', started).on('requestfinished', ended).on('requestfailed', ended);
  await page.clock.runFor(ms);
  await page.waitForTimeout(200);
  await expect.poll(() => open).toBeLessThan(1);
  await page.waitForTimeout(100);
  page.off('request', started).off('requestfinished', ended).off('requestfailed', ended);
};

test('realtime: switching property leaves one refresh, for the property shown', async ({ page }) => {
  await page.clock.install();
  await open(page, '#/overview?site=demo');
  expect((await api(page, 'POST', 'properties', { domains: ['second.example'] }))[1]).toMatchObject({ id: 'second-example' });
  await page.reload();
  await open(page, '#/overview?site=demo');
  let slow = 2;
  await page.route('**/api/realtime**', async (r) => { if (slow-- > 0) await new Promise((done) => setTimeout(done, 600)); await r.continue(); });
  await go(page, '#/realtime?site=demo');
  await go(page, '#/realtime?site=second-example');
  await expect(page.locator('#view')).toContainText('Visitors right now');
  const seen = calls(page, /api\/realtime/);
  for (let i = 0; i < 3; i++) await later(page, 10050);
  expect(seen.length).toBeGreaterThan(1);
  expect(seen.filter((u) => !u.includes('site=second-example'))).toEqual([]);
  expect(seen.length).toBeLessThan(5);
  await go(page, '#/overview?site=second-example');
  await expect(page.locator('#view')).toContainText('Channels');
  seen.length = 0;
  await later(page, 30000);
  expect(seen).toEqual([]);
  await api(page, 'DELETE', 'property?site=second-example', { confirm: 'second-example' });
});

test('import history: goes on refreshing after a failed request', async ({ page }) => {
  await page.clock.install();
  let down = false, days = 1;
  await page.route('**/api/history?**', async (r) => {
    if (down) return r.fulfill(json({ error: 'x' }, 502));
    const answer = await (await r.fetch()).json();
    return r.fulfill(json({ ...answer, jobs: [{ id: 1, source: 'matomo', label: 'Matomo', status: 'running', params: {}, created_at: Date.now(), days_kept: days, progress: {}, rows: 0 }] }));
  });
  await open(page, '#/property?site=demo&tab=history');
  await expect(page.locator('#view')).toContainText('this list refreshes by itself');
  const seen = calls(page, /api\/history/);
  down = true;
  await later(page, 15100);
  expect(seen).toHaveLength(1);
  down = false; days = 77;
  await later(page, 15100);
  expect(seen).toHaveLength(2);
  await expect(page.locator('#view')).toContainText('77');
});

test('add a property: a closed dialog asks for nothing more', async ({ page }) => {
  await page.clock.install();
  await open(page, '#/properties');
  await page.getByRole('button', { name: 'Add property' }).click();
  await page.getByRole('textbox', { name: 'Website address' }).fill('quiet.example');
  await page.getByRole('button', { name: 'Continue' }).click();
  const seen = calls(page, /api\/property\?/);
  await page.getByRole('button', { name: 'Create property' }).click();
  await expect(page.locator('.wizard')).toContainText('Waiting for the first visit');
  await later(page, 4100);
  expect(seen).toHaveLength(1);
  await page.keyboard.press('Escape');
  await expect(page.locator('.dialog')).toHaveCount(0);
  seen.length = 0;
  await later(page, 20000);
  expect(seen).toEqual([]);
  await api(page, 'DELETE', 'property?site=quiet-example', { confirm: 'quiet-example' });
});

test('status: stays on screen while the server restarts, then shows how the update went', async ({ page }) => {
  await page.clock.install();
  const now = Date.now();
  const base = { current: '0.3.7', repository: 'https://example.invalid/x', latest: '9.9.9', available: true, checked_at: now, error: null, git: false };
  const under = { ...base, state: 'installing', last_update: null, request: { version: '9.9.9', requested_at: now, started_at: now } };
  const failed = { ...base, state: 'failed', request: null, last_update: { from: '0.3.7', to: '9.9.9', at: now + 5000, error: 'the download was cut' } };
  let up = under, down = false;
  await page.route('**/api/update', (r) => r.fulfill(json(up)));
  await page.route('**/api/status**', (r) => (down ? r.fulfill({ status: 500, contentType: 'text/plain', body: 'starting' }) : r.continue()));
  await page.route(/\/api\/\?r=/, (r) => r.fulfill({ status: 500, contentType: 'text/plain', body: 'starting' })); // asked again as behind a firewall: no better
  await signIn(page);
  await open(page, '#/status', AUTH);
  await expect(page.locator('#view')).toContainText('Installing Tidesight 9.9.9');
  up = failed; down = true;
  await later(page, 4100);
  await later(page, 4100);
  await expect(page.locator('#view')).toContainText('Installing Tidesight 9.9.9');
  await expect(page.locator('#view')).toContainText('Storage');
  down = false;
  await later(page, 4100);
  await expect(page.locator('#view')).toContainText('the download was cut');
  await expect(page.locator('#view .card', { hasText: 'Free disk space' })).toHaveCount(1);
});

test('users: a change that cannot be shown yet leaves the list on screen', async ({ page }) => {
  await signIn(page);
  await open(page, '#/users', AUTH);
  let down = false;
  await page.route('**/api/users', (r) => (down && r.request().method() === 'GET' ? r.fulfill(json({ error: 'busy' }, 503)) : r.continue()));
  await page.getByRole('button', { name: 'Invite someone' }).click();
  down = true;
  await page.getByRole('textbox', { name: 'User name' }).fill('late-guest');
  await page.locator('.dialog').getByRole('button', { name: /invit/i }).click();
  await expect(page.locator('.toast', { hasText: 'could not be read again' })).toBeVisible();
  await expect(page.locator('#view table.data tbody tr').first()).toBeVisible();
  down = false;
  await page.reload();
  await expect(page.locator('#view')).toContainText('late-guest');
  await api(page, 'DELETE', 'user?name=late-guest');
});

test('endless animations rest while nobody uses the page', async ({ page }) => {
  await page.clock.install();
  await open(page, '#/overview?site=demo');
  const wave = () => page.locator('.brand-mark .wave').first().evaluate((n) => getComputedStyle(n).animationPlayState);
  await page.mouse.move(200, 200);
  expect(await wave()).toBe('running');
  await page.clock.runFor(20000);
  await page.mouse.move(220, 220);
  await page.clock.runFor(20000);
  expect(await wave()).toBe('running');
  await page.clock.runFor(20000);
  expect(await wave()).toBe('paused');
  await page.mouse.move(240, 240);
  expect(await wave()).toBe('running');
  await page.evaluate(() => window.dispatchEvent(new Event('blur')));
  expect(await wave()).toBe('paused');
});
