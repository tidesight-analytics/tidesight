// The "Scheduled jobs" card of the Status page.
import { AUTH, DEMO, expect, json, open, OPEN, signIn, test } from './helpers.mjs';

const MIN = 60000;
const ok = (min) => ({ state: 'ok', at: Date.now() - min * MIN, seconds: 1.4, error: null });

async function withCron(page, cron) { // the server's answer, with this state of the scheduled jobs
  await page.unroute('**/api/status');
  await page.route('**/api/status', async (r) => {
    const doc = await (await r.fetch()).json();
    await r.fulfill(json({ ...doc, state: { ...doc.state, cron } }));
  });
}
const card = (page) => page.locator('.card', { has: page.locator('.card-title', { hasText: 'Scheduled jobs' }) });

test('says how the last run went, job by job', async ({ page }) => {
  const at = Date.now() - 2 * MIN;
  await withCron(page, { state: 'ok', started_at: at - 5000, finished_at: at, steps: {
    update: ok(2), enrich: ok(2), geo_update: ok(3 * 1440), resolved_config: ok(2), history: { ...ok(2), state: 'skipped' } } });
  await open(page, '#/status', OPEN);
  await expect(card(page).locator('.notice')).toHaveText('Every job went well. The last run ended 2 min ago.');
  await expect(card(page).locator('tbody tr td:first-child')).toHaveText(['Reports', 'History imports', 'Location databases', 'Installing updates']);
  await expect(card(page).locator('tbody tr').nth(1)).toContainText('Left to a run already under way');
});

test('a failing job: which one, since when and why', async ({ page }) => {
  const at = Date.now() - MIN;
  await withCron(page, { state: 'failed', started_at: at, finished_at: at, steps: { enrich: { state: 'failed', at, seconds: 0.1,
    since: at - 180 * MIN, error: 'database disk image is malformed' }, history: ok(1) } });
  await signIn(page);
  await open(page, '#/status', AUTH);
  await expect(card(page).locator('.notice.warn')).toContainText(/^Reports: failing since .+ Database disk image is malformed$/);
  await expect(card(page).locator('tbody tr').first()).toContainText('Failed');
});

test('runs that never end, and none at all', async ({ page }) => {
  const at = Date.now() - 40 * MIN;
  await withCron(page, { state: 'interrupted', started_at: at, finished_at: at - 5 * MIN, steps: { enrich: ok(40) } });
  await open(page, '#/status', OPEN);
  await expect(card(page).locator('.notice.warn')).toContainText('Runs start and none ends');
  await withCron(page, { state: 'stopped', started_at: at - 300 * MIN, finished_at: at - 300 * MIN, steps: { enrich: ok(340) } });
  await page.reload();
  await expect(card(page).locator('.notice.warn')).toContainText('They should run every few minutes');
  await page.unroute('**/api/status'); // the demo data: its jobs were run by hand
  await page.reload();
  await expect(card(page).locator('.notice.warn')).toContainText('No run recorded yet');
  await open(page, '#/status', DEMO);
  await expect(card(page)).toHaveCount(0);
});
