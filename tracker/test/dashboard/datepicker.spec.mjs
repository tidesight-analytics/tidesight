// The calendar: one day, or a range.
import { expect, hashParams, open, test } from './helpers.mjs';

test('one day clicked, then Apply: that day', async ({ page }) => {
  await open(page, '#/overview?period=30d');
  await page.locator('.date-btn').click();
  const day = page.locator('.dp-day:not([disabled])').nth(9);
  const label = await day.getAttribute('aria-label');
  await day.click();
  await expect(page.locator('.dp-summary')).toContainText('1 day');
  const iso = await page.getByLabel('First day', { exact: true }).inputValue();
  await expect(page.getByLabel('Last day', { exact: true })).toHaveValue(iso);
  await page.locator('.dp-foot .btn.primary').click();
  await expect.poll(() => hashParams(page).get('from')).toBe(iso);
  expect(hashParams(page).get('to')).toBe(iso);
  expect(new Date(iso + 'T12:00:00Z').toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' })).toBe(label);
});

test('a second day makes a range, in either order; Cancel changes nothing', async ({ page }) => {
  await open(page, '#/overview?period=30d');
  await page.locator('.date-btn').click();
  const days = page.locator('.dp-day:not([disabled])');
  await days.nth(12).click();
  await days.nth(8).click();
  await page.locator('.dp-foot .btn.primary').click();
  await expect.poll(() => hashParams(page).get('period')).toBe('custom');
  const { from, to } = Object.fromEntries(hashParams(page));
  expect((new Date(to) - new Date(from)) / 86400000).toBe(4);
  await page.locator('.date-btn').click();
  await days.nth(2).click();
  await page.locator('.dp-foot .btn', { hasText: 'Cancel' }).click();
  await page.waitForTimeout(300);
  expect(hashParams(page).get('from')).toBe(from);
});
