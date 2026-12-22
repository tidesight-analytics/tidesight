// A download that failed once is asked for again.
import { expect, go, json, open, test } from './helpers.mjs';

test.use({ allowed: /ERR_FAILED|status of 503|Failed to fetch|world map could not/ });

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
