// The answer that counts is the one to the last question: a slow one that comes after it is dropped, on screen and in
// the exports.
import { expect, go, open, test } from './helpers.mjs';

// Hold the calls whose query matches, until released.
async function hold(page, path, matches) {
  let release;
  const gate = new Promise((done) => { release = done; });
  await page.route(path, async (r) => { if (matches(new URL(r.request().url()).searchParams)) await gate; await r.continue().catch(() => {}); });
  return release;
}
const card = (page, title) => page.locator('.card', { has: page.locator('.card-title', { hasText: title }) }).first();
const rows = async (c) => (await c.locator('.card-body').innerText()).split('\n').slice(0, 5);

test('a card shows the rows of its selected tab', async ({ page }) => {
  await open(page, '#/overview?site=demo');
  const c = card(page, 'Acquisition');
  const channels = await rows(c);
  const release = await hold(page, '**/api/breakdown?**', (q) => q.get('dim') === 'source');
  await c.getByRole('tab', { name: 'Sources' }).click();
  await c.getByRole('tab', { name: 'Channels' }).click();
  await expect(c).not.toHaveClass(/loading/);
  const answer = page.waitForResponse((r) => r.url().includes('dim=source'));
  release();
  await answer;
  await page.waitForTimeout(300);
  await expect(c.getByRole('tab', { name: 'Channels' })).toHaveAttribute('aria-selected', 'true');
  expect(await rows(c)).toEqual(channels);
});

test('the map does not come back over the list of countries', async ({ page }) => {
  await open(page, '#/overview?site=demo');
  const c = card(page, 'Locations');
  await c.getByRole('tab', { name: 'Countries' }).click();
  await expect(c.getByRole('img', { name: /^World map/ })).toHaveCount(0);
  const release = await hold(page, '**/api/breakdown?**', (q) => q.get('limit') === '300');
  await c.getByRole('tab', { name: 'Map' }).click();
  await c.getByRole('tab', { name: 'Regions' }).click();
  await expect(c).not.toHaveClass(/loading/);
  const regions = await rows(c);
  const answer = page.waitForResponse((r) => r.url().includes('limit=300'));
  release();
  await answer;
  await page.waitForTimeout(300);
  expect(await rows(c)).toEqual(regions);
  await expect(c.getByRole('img', { name: /^World map/ })).toHaveCount(0);
});

test('an export covers the period on screen', async ({ page }) => {
  await open(page, '#/overview?site=demo&period=7d');
  const wide = (q) => q.get('from') < new Date(Date.now() - 20 * 86400000).toISOString().slice(0, 10);
  const release = await hold(page, '**/api/breakdown?**', wide);
  await go(page, '#/overview?site=demo&period=all');
  await expect(page.locator('#view .card.loading').first()).toBeVisible();
  await go(page, '#/overview?site=demo&period=7d');
  await expect(page.locator('#view .grid.loading, #view .card.loading')).toHaveCount(0);
  release();
  await page.waitForTimeout(1200);
  await page.getByRole('button', { name: 'Export', exact: true }).first().click();
  const row = page.locator('.export-row', { hasText: 'Channel' }).first();
  const [download] = await Promise.all([page.waitForEvent('download'), row.getByRole('button').click()]);
  expect(wide(new URL(download.url()).searchParams)).toBe(false);
});
