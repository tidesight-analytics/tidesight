// The edits of a property's settings: none is lost without a word, and a save that failed can be made again.
import { api, expect, go, hashParams, json, open, test, view } from './helpers.mjs';

test.use({ allowed: /status of 503/ });

const NAME = 'Tidewater Supply Co.';
const name = (page) => page.getByRole('textbox', { name: /^Name/ });
const bar = (page) => page.locator('.save-bar');
const saved = async (page) => (await api(page, 'GET', 'property?site=demo'))[1];
const put = (page, changes) => api(page, 'PUT', 'property?site=demo', changes);

test('a save that failed keeps the edits and can be tried again', async ({ page }) => {
  await open(page, '#/property?site=demo');
  await expect(bar(page)).toHaveAttribute('data-state', 'clean');
  let down = true;
  await page.route('**/api/property?**', (r) => (down && r.request().method() === 'PUT' ? r.fulfill(json({ error: 'properties.json is locked: try again' }, 503)) : r.continue()));
  await name(page).fill('Edited once');
  await expect(bar(page)).toHaveAttribute('data-state', 'dirty');
  await page.getByRole('button', { name: 'Save changes' }).click();
  await expect(bar(page)).toHaveAttribute('data-state', 'failed');
  await expect(bar(page)).toContainText('Not saved: properties.json is locked');
  await expect(name(page)).toHaveValue('Edited once');
  down = false;
  await page.getByRole('button', { name: 'Save changes' }).click();
  await expect(bar(page)).toHaveAttribute('data-state', 'clean');
  expect((await saved(page)).name).toBe('Edited once');
  await put(page, { name: NAME });
});

test('leaving with edits asks first; staying keeps them, leaving drops them', async ({ page }) => {
  await open(page, '#/overview?site=demo');
  await go(page, '#/property?site=demo');
  await name(page).fill('Half-way');
  // A link.
  await page.locator('nav a', { hasText: 'Realtime' }).first().click();
  await expect(page.locator('.dialog')).toContainText('Leave without saving?');
  await page.getByRole('button', { name: 'Keep editing' }).click();
  expect(view(page)).toBe('#/property');
  await expect(name(page)).toHaveValue('Half-way');
  // Another tab of the same settings, then Escape.
  await page.getByRole('tab', { name: 'Sharing' }).click();
  await expect(page.locator('.dialog')).toContainText('Leave without saving?');
  await page.keyboard.press('Escape');
  await expect(page.locator('.dialog')).toHaveCount(0);
  await expect.poll(() => hashParams(page).get('tab')).toBeNull();
  await expect(name(page)).toHaveValue('Half-way');
  // Back.
  await page.goBack();
  await expect(page.locator('.dialog')).toContainText('Leave without saving?');
  await page.getByRole('button', { name: 'Leave without saving' }).click();
  await expect(name(page)).toHaveCount(0);
  await go(page, '#/property?site=demo');
  await expect(name(page)).toHaveValue(NAME);
  await expect(page.locator('.dialog')).toHaveCount(0);
});

test('nothing is asked once saved or discarded, nor by the theme button, which keeps the edits', async ({ page }) => {
  await open(page, '#/property?site=demo');
  await name(page).fill('Shop');
  await page.locator('#theme').click();
  await page.waitForTimeout(500);
  await expect(name(page)).toHaveValue('Shop');
  await page.locator('#theme').click();
  await page.getByRole('button', { name: 'Discard' }).click();
  await expect(name(page)).toHaveValue(NAME);
  await expect(bar(page)).toHaveAttribute('data-state', 'clean');
  await name(page).fill('Shop');
  await page.getByRole('button', { name: 'Save changes' }).click();
  await expect(page.locator('.prop-title h2')).toHaveText('Shop');
  await go(page, '#/realtime?site=demo');
  await expect(page.locator('#title')).toHaveText('Realtime');
  await expect(page.locator('.dialog')).toHaveCount(0);
  await put(page, { name: NAME });
});

test('without any domain, the page says why it cannot be saved', async ({ page }) => {
  await open(page, '#/property?site=demo');
  await name(page).fill('Named');
  const domains = (await saved(page)).origins;
  for (let i = 0; i < domains.length; i++) await page.locator('.tag-input .tag button').first().click();
  await expect(bar(page)).toContainText('Keep at least one domain to save.');
  await expect(page.getByRole('button', { name: 'Save changes' })).toBeDisabled();
  await name(page).fill('Named again');
  await expect(page.getByRole('button', { name: 'Save changes' })).toBeDisabled();
  await page.locator('.tag-input input').first().fill('new.example');
  await page.locator('.tag-input input').first().press('Enter');
  await expect(bar(page)).toContainText('Unsaved changes');
  await expect(page.getByRole('button', { name: 'Save changes' })).toBeEnabled();
  await page.getByRole('button', { name: 'Discard' }).click();
});

test('a button that saves by itself takes the other edits along', async ({ page }) => {
  await open(page, '#/overview?site=demo');
  await put(page, { public: false, share_token: '' });
  await open(page, '#/property?site=demo&tab=sharing');
  await page.getByRole('switch').first().click();
  await expect(bar(page)).toHaveAttribute('data-state', 'dirty');
  await page.getByRole('button', { name: 'Require a token' }).click();
  await expect(page.locator('.toast', { hasText: 'Your other changes are saved too' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Remove the token' })).toBeVisible();
  const p = await saved(page);
  expect([p.public, !!p.share_token]).toEqual([true, true]);
  await put(page, { public: true, share_token: '' });
});

test('what is changed during a save is kept for the next one', async ({ page }) => {
  await open(page, '#/property?site=demo');
  await page.route('**/api/property?**', async (r) => { if (r.request().method() === 'PUT') await new Promise((done) => setTimeout(done, 800)); await r.continue(); });
  await name(page).fill('First');
  await page.getByRole('button', { name: 'Save changes' }).click();
  await expect(bar(page)).toHaveAttribute('data-state', 'saving');
  await name(page).fill('Second');
  await expect(page.locator('.toast', { hasText: 'Saved' })).toBeVisible();
  await expect(bar(page)).toHaveAttribute('data-state', 'dirty');
  await expect(name(page)).toHaveValue('Second');
  await page.getByRole('button', { name: 'Save changes' }).click();
  await expect(bar(page)).toHaveAttribute('data-state', 'clean');
  expect((await saved(page)).name).toBe('Second');
  await put(page, { name: NAME });
});

test('a failure after the page was left does not hold the next page', async ({ page }) => {
  await open(page, '#/property?site=demo');
  await page.route('**/api/property?**', async (r) => {
    if (r.request().method() !== 'PUT') return r.continue();
    await new Promise((done) => setTimeout(done, 800));
    return r.fulfill(json({ error: 'busy' }, 503));
  });
  await name(page).fill('Lost');
  await page.getByRole('button', { name: 'Save changes' }).click();
  await go(page, '#/realtime?site=demo');
  await expect(page.locator('.toast', { hasText: 'busy' })).toBeVisible();
  await go(page, '#/devices?site=demo');
  await expect(page.locator('#title')).toHaveText('Technology');
  await expect(page.locator('.dialog')).toHaveCount(0);
});
