// Adding a property: once it is created, nothing creates it again.
import { api, at, expect, json, open, test } from './helpers.mjs';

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

// A website that is being made: http:// on this computer. It moved to another port meanwhile.
test('visits from an address the property does not list are named, and allowed with a click', async ({ page, request }) => {
  const visit = async (origin) => {
    const now = Date.now();
    const r = await request.post(at(0, '/collect'), { headers: { Origin: origin, 'Content-Type': 'text/plain' },
      data: JSON.stringify({ v: 1, site: 'localhost', events: [{ t: 'pageview', id: 'v' + now, ts: now, pid: 'p' + now, url: origin + '/' }] }) });
    expect(r.status()).toBe(204);
  };
  await open(page, '#/properties');
  await fill(page, 'localhost:4321');
  await page.getByRole('button', { name: 'Create property' }).click();
  await expect(page.locator('.wizard')).toContainText('Waiting for the first visit');
  await visit('http://localhost:9999');
  await expect(page.locator('.wizard .notice')).toContainText('http://localhost:9999');
  await page.locator('.wizard').getByRole('button', { name: 'Allow' }).click();
  await expect(page.locator('.wizard .notice')).toHaveCount(0);
  await expect(page.locator('.wizard')).toContainText('Waiting for the first visit');
  await visit('http://localhost:9999');
  await expect(page.locator('.wizard .wait-box.ok')).toContainText('Data is arriving');
  expect((await api(page, 'GET', 'property?site=localhost'))[1].origins).toEqual(['http://localhost:4321', 'http://localhost:9999']);
  await page.getByRole('button', { name: 'Open its reports' }).click();
  await expect(page.locator('#view')).toContainText('The first visit has arrived');
  await open(page, '#/property?site=localhost&tab=general');
  await expect(page.locator('.field', { hasText: 'Domains' })).toContainText('http://localhost:4321');
  await remove(page, ['localhost']);
});

// The page was open before the first visit, with a filter that this visit does not pass.
test('the first visit draws the overview again once, whatever the filter', async ({ page }) => {
  let asked = 0;
  await page.route('**/api/sites*', async (route) => {
    const r = await route.fetch(), d = await r.json();
    for (const s of d.sites) if (s.id === 'demo') s.first_day = null;
    await route.fulfill({ response: r, json: d });
  }, { times: 1 });
  page.on('request', (r) => { if (/api\/(overview|sites)/.test(r.url())) asked++; });
  await open(page, '#/overview?site=demo&filters=' + encodeURIComponent('[["country","is",["ZZ"]]]'));
  await expect(page.locator('.tile').first()).toBeVisible();
  await page.waitForTimeout(3000);
  expect(asked).toBeLessThan(8);
  await expect(page.locator('#view .wait-box')).toHaveCount(0);
});

test('a period without visits is not a property without visits', async ({ page }) => {
  await open(page, '#/overview?site=demo&from=2020-01-01&to=2020-01-31');
  await expect(page.locator('.tile').first()).toBeVisible();
  await page.waitForTimeout(500);
  await expect(page.locator('#view .wait-box')).toHaveCount(0);
});

test('the tracking code\'s page turns green by itself', async ({ page, request }) => {
  await open(page, '#/properties');
  await fill(page, 'http://soon.example');
  await page.getByRole('button', { name: 'Create property' }).click();
  await expect(page.locator('.wizard')).toContainText('Waiting for the first visit');
  await page.keyboard.press('Escape');
  await open(page, '#/overview?site=soon-example');
  await expect(page.locator('#view')).toContainText('No visit yet');
  await page.locator('#view').getByRole('link', { name: 'Tracking code' }).click();
  await expect(page.locator('.card', { hasText: 'What arrives' })).toContainText('No hit received yet');
  const now = Date.now();
  await request.post(at(0, '/collect'), { headers: { Origin: 'http://soon.example', 'Content-Type': 'text/plain' },
    data: JSON.stringify({ v: 1, site: 'soon-example', events: [{ t: 'pageview', id: 'v' + now, ts: now, pid: 'p1', url: 'http://soon.example/' }] }) });
  await expect(page.locator('.card', { hasText: 'What arrives' })).toContainText('Receiving data', { timeout: 15000 });
  await remove(page, ['soon-example']);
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
