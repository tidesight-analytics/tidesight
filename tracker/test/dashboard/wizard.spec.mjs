// Adding a property: once it is created, nothing creates it again.
import { api, expect, json, open, test } from './helpers.mjs';

test.use({ allowed: /status of 503/ });

const made = async (page, domain) => (await api(page, 'GET', 'properties'))[1].properties.filter((p) => p.domains.includes(domain)).map((p) => p.id);
const fill = async (page, domain) => {
  await page.getByRole('button', { name: 'Add property' }).click();
  await page.getByRole('textbox', { name: 'Website address' }).fill(domain);
  await page.getByRole('button', { name: 'Continue' }).click();
};
const remove = async (page, ids) => { for (const id of ids) await api(page, 'DELETE', 'property?site=' + id, { confirm: id }); };

test('a property created while the list cannot be read is created once', async ({ page }) => {
  await open(page, '#/properties');
  await fill(page, 'once.example');
  let down = true;
  await page.route('**/api/sites**', (r) => (down ? r.fulfill(json({ error: 'busy' }, 503)) : r.continue()));
  await page.getByRole('button', { name: 'Create property' }).click();
  await expect(page.locator('.wizard')).toContainText('Waiting for the first visit'); // the last step, not an error
  await expect(page.locator('.toast')).toContainText('Property created');
  down = false;
  await page.getByRole('button', { name: 'Open its reports' }).click();
  await expect(page.locator('#site-picker')).toContainText('once.example');
  expect(await made(page, 'once.example')).toEqual(['once-example']);
  await remove(page, ['once-example']);
});

test('closing the dialog while the property is being created still lists it', async ({ page }) => {
  await open(page, '#/properties');
  await fill(page, 'closed.example');
  await page.route('**/api/properties', async (r) => {
    if (r.request().method() === 'POST') await new Promise((done) => setTimeout(done, 800));
    await r.continue();
  });
  await page.getByRole('button', { name: 'Create property' }).click();
  await page.keyboard.press('Escape');
  await expect(page.locator('.dialog')).toHaveCount(0);
  await expect(page.locator('.prop-card', { hasText: 'closed.example' })).toBeVisible();
  await expect(page.locator('.dialog')).toHaveCount(0);
  await remove(page, ['closed-example']);
});
