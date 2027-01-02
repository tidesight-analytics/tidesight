// Disk space by property, and deleting old history: the Storage page (from the Status page) and a property's Storage tab.
import { api, AUTH, DEMO, expect, json, open, OPEN, signIn, test } from './helpers.mjs';

const MB = 1e6, DAY = 86400000;
const month = (ago) => { const d = new Date(); return new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() - ago, 1)).toISOString().slice(0, 7); };
const property = (id, label, parts, configured = true) => {
  const months = { [month(3)]: {}, [month(0)]: {} }, row = { id, label, configured, months, total: 0 };
  for (const [k, n] of Object.entries(parts)) {
    row[k] = n * MB; row.total += n * MB;
    months[month(3)][k] = n * MB * 0.75; months[month(0)][k] = n * MB * 0.25;
  }
  return row;
};
const DONE = { state: 'done', measured_at: Date.now() - 2 * DAY, prunes: [], shared: { backups: 300 * MB, locations: 187 * MB, imports: 0, unused: 0 }, properties: [
  property('sounds', 'Soundboard', { visits: 17, reports: 9, replays: 100, trails: 0.4 }), property('demo', 'Demo site', { visits: 80, reports: 40, replays: 20, trails: 1 }),
  property('gone', 'gone', { visits: 0.02, reports: 0, replays: 0, trails: 0 }, false)] };

test('opening the page measures nothing; asked to, it measures and shows each property', async ({ page }) => {
  const calls = [];
  page.on('request', (r) => { if (/api\/space/.test(r.url())) calls.push(r.method()); });
  await open(page, '#/status', OPEN);
  expect(calls).toEqual([]);
  await page.getByRole('link', { name: 'By property, and delete old history' }).click();
  await expect(page.getByText('Not measured yet.')).toBeVisible();
  expect(calls).toEqual(['GET']);
  await page.getByRole('button', { name: 'Measure', exact: true }).click();
  await expect(page.getByText('Measured', { exact: false }).first()).toBeVisible();
  await expect(page.locator('table.data tbody tr').first()).toContainText('MB');
  await expect(page.getByText('Besides, for all of them together')).toBeVisible();
  await page.locator('table.data tbody tr a').first().click();
  await expect(page.locator('.prop-settings-head [aria-selected="true"]')).toHaveText('Storage');
  await expect(page.locator('.space-parts')).toContainText('Session replays.');
  await expect(page.locator('.space-sum')).toHaveText(/^Before .+ · (about .+|under 0\.1 MB|nothing that old)$/);
});

test('a measure in several goes', async ({ page }) => {
  let n = 0;
  const asked = [];
  await page.route('**/api/space', (r) => {
    if (r.request().method() === 'GET') return r.fulfill(json({ state: 'none', prunes: [] }));
    asked.push(r.request().postDataJSON());
    return r.fulfill(json(++n < 3 ? { state: 'measuring', progress: n * 0.4, prunes: [] } : DONE));
  });
  await open(page, '#/space', OPEN);
  await page.getByRole('button', { name: 'Measure', exact: true }).click();
  await expect(page.getByText('Measuring… 40%')).toBeVisible();
  await expect(page.locator('table.data tbody tr')).toHaveCount(3);
  expect(asked).toEqual([{ restart: false }, {}, {}]);
  await expect(page.locator('table.data tbody tr')).toContainText([/Demo site.*141 MB/, /Soundboard17 MB9 MB100 MB0\.4 MB126 MB/, /gone/]);
  await expect(page.locator('table.data tbody tr').last()).toContainText('gone (no such property now)');
  await expect(page.getByText('backups 300 MB · location databases 187 MB.')).toBeVisible();
});

test('several properties at once: replays only, then everything', async ({ page }) => {
  const asked = [];
  await page.route('**/api/space', (r) => r.fulfill(json(DONE)));
  await page.route('**/api/prunes', (r) => { asked.push(r.request().postDataJSON()); return r.fulfill(json({ prunes: asked[asked.length - 1].sites.map((s, i) => ({ id: i + 1, site_id: s, what: asked[asked.length - 1].what,
    before: Date.now() - 30 * DAY, requested_at: Date.now(), requested_by: 'admin', rows: 0, bytes: 0 })) })); });
  await open(page, '#/space', OPEN);
  const del = page.getByRole('button', { name: 'Delete…' });
  await expect(del).toBeDisabled();
  await page.getByLabel('Choose Soundboard').check();
  await expect(page.locator('.space-sum')).toContainText(/^1 property · before .+ · about 7\d(\.\d)? MB$/);
  await page.getByLabel('Choose every property').check();
  await expect(page.locator('.space-sum')).toContainText('3 properties');
  await page.getByLabel('Choose gone').uncheck();
  await expect(page.getByLabel('Choose every property')).not.toBeChecked();
  await del.click();
  const dialog = page.getByRole('dialog');
  await expect(dialog).toContainText('Visits, reports, heatmaps and mouse trails stay as they are.');
  await dialog.getByRole('button', { name: 'Delete', exact: true }).click();
  await expect(page.locator('.card', { hasText: 'Deletions' }).locator('tbody tr')).toHaveCount(2);
  const day = (n) => new Date(Date.now() - n * DAY).toISOString().slice(0, 10);
  expect(asked).toEqual([{ sites: expect.arrayContaining(['sounds', 'demo']), what: 'replays', before: day(30) }]);
  await page.getByRole('radio', { name: 'Everything' }).click();
  await page.getByRole('combobox', { name: 'Older than' }).selectOption({ label: 'a day of your choice' });
  await page.getByLabel('Day', { exact: true }).fill(day(200));
  await expect(page.locator('.space-sum')).toContainText('nothing that old');
  await page.getByLabel('Day', { exact: true }).fill(day(0));
  await del.click();
  await expect(dialog.getByRole('button', { name: 'Delete', exact: true })).toBeDisabled(); // it must be typed
  await dialog.getByLabel('Type delete to confirm').fill('delete');
  await dialog.getByRole('button', { name: 'Delete', exact: true }).click();
  await expect.poll(() => asked.length).toBe(2);
  expect(asked[1]).toEqual({ sites: expect.arrayContaining(['sounds', 'demo']), what: 'all', before: day(0) });
});

test('in a property’s settings: asked for, then cancelled', async ({ page }) => {
  await signIn(page);
  await open(page, '#/property?site=demo&tab=storage', AUTH);
  await page.getByRole('button', { name: /^Measure/ }).click();
  await expect(page.locator('.space-parts')).toBeVisible();
  await page.getByRole('radio', { name: 'All recordings' }).click();
  await page.getByRole('button', { name: 'Delete…' }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Delete', exact: true }).click();
  const row = page.locator('.card', { hasText: 'Deletions' }).locator('tbody tr');
  await expect(row).toContainText(/All recordings.*by admin.*Starts within a few minutes/);
  await row.getByRole('button', { name: 'Cancel' }).click();
  await expect(row).toHaveCount(0);
});

test.describe('for others', () => {
  test.use({ allowed: /status of 403/ });

  test('for admins only', async ({ page }) => {
    await signIn(page, 'viewer', 'view-pass');
    await open(page, '#/status', AUTH);
    await expect(page.getByRole('link', { name: 'By property, and delete old history' })).toHaveCount(0);
    await open(page, '#/property?site=demo&tab=storage', AUTH);
    await expect(page.getByRole('tab', { name: 'Storage' })).toHaveCount(0);
    expect((await api(page, 'GET', 'space'))[0]).toBe(403);
    await page.goto(DEMO);
    expect((await api(page, 'POST', 'prunes', { sites: ['demo'], what: 'all', before: '2026-01-01' }))[0]).toBeGreaterThanOrEqual(400);
  });
});
