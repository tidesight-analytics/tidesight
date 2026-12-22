// The text of a field (its name, its help) never presses a button of that field.
import { api, expect, open, test } from './helpers.mjs';

const writes = (page) => {
  const out = [];
  page.on('request', (r) => { if (r.method() !== 'GET') out.push(r.method() + ' ' + r.postData()); });
  return out;
};

test('clicking the text around a list of domains removes none', async ({ page }) => {
  await open(page, '#/property?site=demo&tab=general');
  const field = page.getByRole('group', { name: 'Domains' });
  await expect(field.locator('.tag')).toHaveCount(1);
  await field.locator('.field-help').click();
  await field.locator('.field-label').click();
  await expect(field.locator('.tag')).toHaveCount(1);
  await expect(page.locator('.dirty-note')).toHaveText('');
  await expect(field.getByRole('textbox', { name: 'Domains' })).toBeFocused(); // the name leads to where one types
  await field.getByRole('button', { name: 'Remove tidewater.example' }).click(); // the button itself still works
  await expect(field.locator('.tag')).toHaveCount(0);
});

test('clicking the text around the access token makes no token', async ({ page }) => {
  await open(page, '#/property?site=demo&tab=sharing');
  const sent = writes(page);
  const field = page.getByRole('group', { name: 'Access token' });
  await field.locator('.field-help').click();
  await field.locator('.field-label').click();
  await page.waitForTimeout(400);
  expect(sent).toEqual([]);
  expect((await api(page, 'GET', 'property?site=demo'))[1].share_token).toBeFalsy();
  await expect(field.getByRole('button', { name: 'Require a token' })).toBeVisible(); // buttons are found by their name
});

test('clicking the text around a choice does not change it', async ({ page }) => {
  await open(page, '#/property?site=demo&tab=privacy');
  const field = page.getByRole('group', { name: 'IP addresses' });
  await field.getByRole('radio').nth(1).click();
  await field.locator('.field-help').click();
  await expect(field.getByRole('radio').nth(1)).toHaveAttribute('aria-checked', 'true');
});

test('a plain input keeps its label', async ({ page }) => {
  await open(page, '#/property?site=demo&tab=general');
  await page.locator('.field-label', { hasText: 'Name' }).click();
  await expect(page.getByLabel(/^Name/)).toBeFocused();
});

test('a link with filters in the form of the API opens the filtered report', async ({ page }) => {
  const filters = encodeURIComponent(JSON.stringify([{ dim: 'device', op: 'is', values: ['mobile'] }]));
  await open(page, '#/devices?site=demo&filters=' + filters);
  await expect(page.locator('#filters')).toContainText('Device is Mobile');
});

test('today is compared up to the same time, and its hours to come are not drawn as zero', async ({ page }) => {
  await open(page, '#/overview?site=demo&period=today');
  await expect(page.locator('.overview-main')).toContainText(/vs yesterday up to \d\d:\d\d/);
  const until = (await page.locator('.overview-main .note').first().textContent()).match(/(\d\d):\d\d/)[1];
  await page.locator('.overview-main').getByRole('button', { name: /table/i }).click();
  await expect(page.locator('.overview-main tbody tr')).toHaveCount(Number(until) + 1);
});
