// The dashboard in a page of another program (window.tidesightHost: the WordPress plugin), which has settings of its own.
import { api, AUTH, expect, json, open, signIn, test } from './helpers.mjs';

const inside = (page, more = {}) => page.addInitScript((host) => {
  window.tidesightHost = { ...host, fetch: (url, init) => fetch(url, init), url: (endpoint, query) => 'api/' + endpoint + (query ? '?' + query : '') };
},
  { name: 'WordPress', site: 'demo', tracking: true, settings: '/own-settings', placeless: false, tools: 'Tool One and Tool Two', ...more });
const card = (page, title) => page.locator('section.card', { has: page.locator('h2.card-title', { hasText: title }) });

test('cookies are set where the host sets them, and its settings are one link away', async ({ page }) => {
  await inside(page);
  await open(page, '#/property?site=demo&tab=privacy');
  await expect(card(page, /^Privacy$/).getByRole('link')).toHaveAttribute('href', '/own-settings');
  await expect(page.getByLabel('No cookies')).toHaveCount(0);
  await expect(page.locator('#view a[href="/own-settings"]')).toHaveCount(2); // at the top too
  await expect(page.locator('#view')).not.toContainText('jobs.py');
});

test('without the location databases, the map says why, to each what they can do', async ({ page }) => {
  await inside(page, { placeless: true });
  await open(page, '#/geo?site=demo');
  await expect(page.locator('#view .notice a[href="/own-settings"]')).toBeVisible();
  await page.addInitScript(() => { window.tidesightHost.settings = ''; });
  await page.reload();
  await expect(page.locator('#view .notice')).toContainText('Administrators can change that in WordPress');
  await expect(page.locator('#view .notice a')).toHaveCount(0);
  await page.setViewportSize({ width: 390, height: 800 });
  await open(page, '#/overview?site=demo'); // the same words over the small map there
  expect((await page.locator('#view .notice svg').boundingBox()).width).toBe(17);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
});

test('without cookies, pages say whom they miss: all, or all but those who accept', async ({ page }) => {
  await page.goto('about:blank');
  await open(page, '#/overview?site=demo');
  const before = (await api(page, 'GET', 'property?site=demo'))[1].privacy.cookieless;
  expect((await api(page, 'PUT', 'property?site=demo', { privacy: { cookieless: true } }))[0]).toBe(200);
  try {
    await page.reload();
    await open(page, '#/retention?site=demo');
    await expect(page.locator('#view')).toContainText('Only visitors who accept cookies are recognised');
    await expect(page.getByRole('link', { name: 'Settings, Privacy' })).toBeVisible();
    await inside(page, { consent: false });
    await page.reload();
    await expect(page.locator('#view')).toContainText('Nobody is recognised when they come back another day');
    await expect(page.locator('#view a[href="/own-settings"]')).toBeVisible();
  } finally {
    await api(page, 'PUT', 'property?site=demo', { privacy: { cookieless: !!before } });
  }
});

test('an import with nothing to offer names what it can read', async ({ page }) => {
  await inside(page);
  await open(page, '#/property?site=demo&tab=history');
  await expect(card(page, 'Found in WordPress')).toContainText('The figures of Tool One and Tool Two are offered here');
});

test('those who may only look get no settings there, but keep them in a dashboard of its own', async ({ page }) => {
  const settings = page.locator('#nav a', { hasText: /^Settings$/ });
  await signIn(page, 'viewer', 'view-pass');
  await expect(settings).toHaveCount(1);
  await page.waitForLoadState('networkidle');
  await inside(page);
  await page.reload();
  await expect(page.locator('#view > .grid')).toBeVisible();
  await expect(settings).toHaveCount(0);
  await open(page, '#/properties', AUTH);
  await expect(page.locator('.prop-card').first()).toBeVisible();
  await expect(page.locator('.prop-actions a', { hasText: 'Settings' })).toHaveCount(0);
});

test('recordings and returns say when nothing is kept in the browsers', async ({ page }) => {
  const property = (change) => page.route('**/api/property?**', async (r) => {
    const doc = await (await r.fetch()).json();
    await r.fulfill(json(change(doc)));
  });
  await page.route('**/api/replays?**', async (r) => r.fulfill(json({ ...await (await r.fetch()).json(), rows: [], total: 0 })));
  await property((p) => ({ ...p, features: { ...p.features, replay: false } }));
  await open(page, '#/replays?site=demo');
  await expect(page.locator('#view')).toContainText('Session replay is off. It is switched on in Settings, Data collection.');
  await property((p) => ({ ...p, features: { ...p.features, replay: true }, privacy: { ...p.privacy, cookieless: true } }));
  await page.reload();
  await expect(page.locator('#view')).toContainText('Only visitors who accept cookies are recorded');
  await page.getByRole('link', { name: 'Settings, Privacy' }).click();
  await expect(page.getByRole('tab', { name: 'Privacy', selected: true })).toBeVisible();
});

test('the keyboard goes past the menu to the report in one step', async ({ page }) => {
  await open(page, '#/overview?site=demo');
  await page.keyboard.press('Tab');
  await expect(page.locator('#skip')).toBeFocused();
  await expect(page.locator('#skip')).toBeInViewport();
  await page.keyboard.press('Enter');
  await expect(page.locator('#title')).toBeFocused();
  await expect(page.locator('#skip')).not.toBeInViewport();
});

test('on a phone nothing sticks out, and the bar keeps to icons', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 800 });
  for (const view of ['overview', 'performance', 'funnels', 'retention', 'sessions', 'realtime', 'geo', 'property', 'status']) {
    await open(page, '#/' + view + '?site=demo');
    expect(await page.evaluate(() => document.documentElement.scrollWidth), view).toBeLessThanOrEqual(390);
  }
  await open(page, '#/overview?site=demo');
  await expect(page.getByRole('button', { name: 'Compare' })).toBeVisible();
  await expect(page.locator('.ctl-label', { hasText: 'Compare' })).toBeHidden();
  await expect(page.locator('.search-label')).toBeHidden();
});

test('an address that is not a public page says so in words', async ({ page, errors }) => {
  const answer = await page.goto(AUTH.replace('/dashboard/', '/share/nothing/'));
  expect(answer.status()).toBe(404);
  await expect(page.getByRole('heading')).toHaveText('No statistics page here');
  errors.splice(0, errors.length, ...errors.filter((e) => !/status of 404/.test(e)));
});

test('"Open the page" goes to the address the property is on', async ({ page }) => {
  await page.route('**/api/sites**', async (r) => {
    const doc = await (await r.fetch()).json();
    for (const s of doc.sites) s.origins = s.domains.map((d) => 'http://' + d + ':8080');
    await r.fulfill(json(doc));
  });
  await open(page, '#/pages?site=demo');
  const [, sites] = await api(page, 'GET', 'sites');
  const links = await page.locator('#view a.icon-btn[target="_blank"]').evaluateAll((all) => all.map((a) => a.href));
  expect(links.length).toBeGreaterThan(0);
  expect(links.some((l) => l.startsWith('http://' + sites.sites.find((s) => s.id === 'demo').domains[0] + ':8080/'))).toBe(true);
});
