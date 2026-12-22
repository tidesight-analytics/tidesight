// Leaving a page while something of it is open, or still being saved: the page chosen last is the one shown.
import { api, expect, go, hashParams, open, test, view } from './helpers.mjs';

const DAY = new Date().toISOString().slice(0, 10);
const slow = (page, path, method) => page.route(path, async (r) => {
  if (r.request().method() === method) await new Promise((done) => setTimeout(done, 900));
  await r.continue();
});

test('Back closes the segments dialog and goes back, once', async ({ page }) => {
  await open(page, '#/pages?site=demo');
  await api(page, 'POST', 'segments', { site: 'demo', name: 'French visits', filters: [{ dim: 'country', op: 'is', values: ['FR'] }] });
  await page.reload();
  await open(page, '#/pages?site=demo');
  await go(page, '#/events?site=demo');
  await expect(page.locator('#title')).toHaveText('Events');
  await page.locator('#filters button', { hasText: /segment/i }).first().click();
  await page.getByText('Manage segments').first().click();
  await expect(page.locator('.dialog')).toContainText('French visits');
  await page.goBack();
  await expect(page.locator('.dialog')).toHaveCount(0);
  await expect(page.locator('#title')).toHaveText('Content');
  expect(view(page)).toBe('#/pages');
  for (const s of (await api(page, 'GET', 'segments?site=demo'))[1].segments) await api(page, 'DELETE', 'segment?id=' + s.id, {});
});

test('Back leaves the annotations dialog even after a change', async ({ page }) => {
  await open(page, '#/pages?site=demo');
  await go(page, '#/overview?site=demo');
  await page.getByRole('button', { name: /annotat/i }).first().click();
  await page.locator('.dialog').getByRole('textbox', { name: 'Note' }).fill('Newsletter sent');
  await page.locator('.dialog').getByRole('button', { name: 'Add', exact: true }).click();
  await expect(page.locator('.ann-row', { hasText: 'Newsletter sent' })).toBeVisible();
  await page.goBack();
  await expect(page.locator('#title')).toHaveText('Content');
  expect(view(page)).toBe('#/pages');
  const notes = (await api(page, 'GET', 'annotations?site=demo&from=' + DAY + '&to=' + DAY))[1];
  for (const a of notes.annotations || []) await api(page, 'DELETE', 'annotation?site=demo&id=' + a.id, {});
});

test('saving, then leaving at once, does not pull you back', async ({ page }) => {
  await open(page, '#/property?site=demo');
  const name = page.getByRole('textbox', { name: /^Name/ });
  const before = await name.inputValue();
  await name.fill('Renamed shop');
  await slow(page, '**/api/property?**', 'PUT');
  const saved = page.waitForResponse((r) => r.request().method() === 'PUT');
  await page.getByRole('button', { name: 'Save changes' }).click();
  await go(page, '#/overview?site=demo');
  await saved;
  await expect(page.locator('.toast', { hasText: 'Saved' })).toBeVisible();
  await expect(page.locator('#title')).toHaveText('Renamed shop'); // the overview, under the new name
  await page.waitForTimeout(600);
  expect(view(page)).toBe('#/overview');
  // Another tab of the same settings is another page.
  await open(page, '#/property?site=demo');
  await name.fill(before);
  const again = page.waitForResponse((r) => r.request().method() === 'PUT');
  await page.getByRole('button', { name: 'Save changes' }).click();
  await go(page, '#/property?site=demo&tab=privacy');
  await again;
  await page.waitForTimeout(900);
  expect(hashParams(page).get('tab')).toBe('privacy');
  await expect(page.getByRole('tab', { name: 'Privacy' })).toHaveAttribute('aria-selected', 'true');
});

test('saving and staying shows the saved page', async ({ page }) => {
  await open(page, '#/property?site=demo');
  const name = page.getByRole('textbox', { name: /^Name/ });
  const before = await name.inputValue();
  for (const text of ['Renamed shop', before]) {
    await name.fill(text);
    await page.getByRole('button', { name: 'Save changes' }).click();
    await expect(page.locator('.prop-title h2')).toHaveText(text);
    await expect(page.getByRole('button', { name: 'Save changes' })).toBeDisabled();
  }
});
