// The page's head while the reports are computed again.
import { rmSync, writeFileSync } from 'node:fs';
import { DATA_DIR, expect, open, OPEN, test } from './helpers.mjs';

test('says how far the reports are recomputed', async ({ page }) => {
  const now = Date.now();
  writeFileSync(DATA_DIR + 'rebuild.json', JSON.stringify({ started_at: now - 60000, updated_at: now - 1000, done: 6200, total: 10000 }));
  try {
    await open(page, '#/status', OPEN);
    await expect(page.locator('#head-tools .fresh')).toHaveText('Recomputing reports: 62 %');
    await expect(page.locator('dl.kv')).toContainText('6,200 of 10,000 hits');
  } finally {
    rmSync(DATA_DIR + 'rebuild.json', { force: true });
  }
  await page.reload();
  await expect(page.locator('#head-tools .fresh')).toHaveText(/^Updated /);
});
