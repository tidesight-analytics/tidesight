// What fails on the way: a download is asked for again, a request that a firewall refused goes in another form.
import { api, expect, go, json, open, test } from './helpers.mjs';

test.use({ allowed: /ERR_FAILED|status of (403|418|500|503)|Failed to fetch|world map could not/ });

for (const [how, answer] of [['cut off', (r) => r.abort()], ['refused', (r) => r.fulfill(json({}, 503))]]) {
  test('the world map comes back after a failed download (' + how + ')', async ({ page }) => {
    let down = true;
    await page.route('**/vendor/world.json', (r) => (down ? answer(r) : r.continue()));
    await page.goto('/dashboard/#/geo?site=demo');
    await expect(page.locator('.error-box')).toContainText('Could not load this view');
    down = false;
    await page.getByRole('button', { name: 'Try again' }).click();
    await expect(page.locator('.map svg path').nth(50)).toBeAttached();
  });
}

test('saved segments come back after a failed request', async ({ page }) => {
  let down = true;
  await page.route('**/api/segments?**', (r) => (down ? r.fulfill(json({ error: 'busy' }, 503))
    : r.fulfill(json({ segments: [{ id: 1, site_id: 'demo', name: 'French visits', filters: [{ dim: 'country', op: 'is', values: ['FR'] }] }] }))));
  await open(page, '#/pages?site=demo');
  down = false;
  await go(page, '#/devices?site=demo');
  await expect(page.locator('#title')).toHaveText('Technology');
  await page.locator('#filters button', { hasText: 'Segments' }).click();
  await expect(page.locator('.popover')).toContainText('French visits');
});

test('a change during which the server broke is not sent again, though a firewall stands before it', async ({ page }) => {
  await open(page, '#/property?site=demo');
  let changes = 0;
  await page.route('**/dashboard/api/**', async (route) => {
    const r = route.request();
    if (r.method() === 'POST') { changes += 1; await route.fulfill({ status: 500, contentType: 'text/html', body: '<h1>Internal Server Error</h1>' }); }
    else if (r.url().includes('script')) await route.fulfill({ status: 403, contentType: 'text/html', body: '<h1>Forbidden</h1>' });
    else await route.continue();
  });
  expect(await page.evaluate(async () => (await import('./js/api.js')).send('POST', 'annotations', { site: 'demo', day: '2026-06-01', text: 'x' }).catch((e) => e.status))).toBe(500);
  expect(changes).toBe(1);
});

// ModSecurity with the OWASP rules, on many shared hosts: PUT and DELETE are refused, and texts that look like an attack.
test('a firewall that refuses changes and filters gets them wrapped, from then on', async ({ page }) => {
  const seen = [];
  await page.route('**/dashboard/api/**', async (route) => {
    const r = route.request(), url = new URL(r.url()), text = decodeURIComponent(url.search.replace(/\+/g, ' ')) + (r.postData() || '');
    const bad = !['GET', 'POST'].includes(r.method()) || /select .* from|<script|' or /i.test(text);
    seen.push([r.method(), url.pathname.replace(/^.*\/api\//, ''), bad]);
    if (bad) await route.fulfill({ status: 403, contentType: 'text/html', body: '<h1>Forbidden</h1>' });
    else await route.continue();
  });
  const NAME = 'Tidewater Supply Co.', note = "Moved: select everything from <script>shop</script> & it's fine";
  await open(page, '#/property?site=demo');
  expect(seen.filter(([, name]) => name === '')).toEqual([]); // plain requests as long as they pass
  const name = page.getByRole('textbox', { name: /^Name/ });
  await name.fill(note);
  await page.getByRole('button', { name: 'Save changes' }).click();
  await expect(page.locator('.save-bar')).toHaveAttribute('data-state', 'clean');
  expect(seen.filter(([, , bad]) => bad).length).toBe(1);
  expect(seen.filter(([method, name]) => method === 'POST' && name === '').length).toBe(1);
  await page.reload();
  await expect(name).toHaveValue(note);
  await name.fill(NAME);
  await page.getByRole('button', { name: 'Save changes' }).click();
  await expect(page.locator('.save-bar')).toHaveAttribute('data-state', 'clean');
  await open(page, '#/pages?site=demo&filters=' + encodeURIComponent(JSON.stringify([['page', 'contains', ["' or 1=1 select a from b"]]])));
  expect(seen.filter(([, , bad]) => bad).length).toBe(1); // nothing else was sent in the way that is refused
  await page.unroute('**/dashboard/api/**');
  expect((await api(page, 'GET', 'property?site=demo'))[1].name).toBe(NAME);
});
