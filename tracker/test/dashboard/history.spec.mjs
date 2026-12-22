// The list of history imports says where each one stands.
import { expect, json, open, test } from './helpers.mjs';

test('an import that waits to try again says why and when; one that replaces another says so', async ({ page }) => {
  const now = Date.now();
  const job = { source: 'matomo', label: 'Matomo', params: { name: 'Shop', id_site: '1' }, created_at: now - 3600000, created_by: 'admin', rows: 10,
    first_day: '2025-01-01', last_day: '2025-03-31', days_kept: 0, error: null, retry_at: null, progress: {} };
  const jobs = [
    { ...job, id: 4, status: 'running', state: 'retrying', error: 'Matomo answered HTTP 503', retry_at: now + 8 * 60000, progress: { first: '2025-01-01', last: '2025-03-31', done: ['pages', 'referrers'], staged: true } },
    { ...job, id: 3, status: 'failed', state: 'failed', error: 'Matomo refused: token revoked' },
    { ...job, id: 2, status: 'done', state: 'done', days_kept: 90, kept_from: '2025-01-01', kept_to: '2025-03-31' }];
  await page.route('**/api/history?**', async (r) => r.fulfill(json({ ...await (await r.fetch()).json(), jobs })));
  await open(page, '#/property?site=demo&tab=history');
  const row = (n) => page.locator('#view table.data tbody tr').nth(n);
  await expect(row(0)).toContainText('Waiting to try again');
  await expect(row(0)).toContainText('Matomo answered HTTP 503');
  await expect(row(0)).toContainText(/Next try in [78]/);
  await expect(row(0)).toContainText('2 of its parts done');
  await expect(row(0)).toContainText('Takes the place of the earlier import when it is complete.');
  await expect(row(1)).toContainText('Failed');
  await expect(row(1).locator('td').nth(2)).toHaveText('—'); // nothing of it is in the reports
  await expect(row(2)).toContainText('90 days');
});
