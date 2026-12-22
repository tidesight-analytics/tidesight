// The search of a report table stays in its report.
import { expect, go, hashParams, open, test } from './helpers.mjs';

test('leaving just after typing a search takes nothing to the next page', async ({ page }) => {
  await open(page, '#/pages?site=demo');
  const box = page.locator('[data-table-search]').first();
  await box.pressSequentially('blog');
  await go(page, '#/devices?site=demo');
  await expect(page.locator('#title')).toHaveText('Technology');
  await page.waitForTimeout(800);
  expect(hashParams(page).get('q')).toBeNull();
  await expect(page.locator('[data-table-search]').first()).toHaveValue('');
});

test('a search is kept in the address of its own report', async ({ page }) => {
  await open(page, '#/pages?site=demo');
  await page.locator('[data-table-search]').first().pressSequentially('blog');
  await expect.poll(() => hashParams(page).get('q')).toBe('blog');
});
