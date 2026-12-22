// The Goals page, when the goals changed since this page read them.
import { api, expect, hashParams, json, open, go, test } from './helpers.mjs';

test('a goal another admin added a moment ago opens, without asking over and over', async ({ page }) => {
  await open(page);
  const before = (await api(page, 'GET', 'property?site=demo'))[1].goals;
  await api(page, 'PUT', 'property?site=demo', { goals: [{ name: 'Fresh goal', type: 'page', match: '/' }] }); // behind the page's back
  try {
    const asked = [];
    page.on('request', (r) => { if (/\/api\/goals\?/.test(r.url())) asked.push(r.url()); });
    await go(page, '#/goals?site=demo');
    await expect(page.locator('.goal-name.on')).toHaveText('Fresh goal');
    await expect.poll(() => hashParams(page).get('goal')).toBe('fresh-goal');
    await expect(page.locator('.card-title', { hasText: 'What converts' })).toBeVisible();
    await page.waitForTimeout(1500);
    expect(asked.length).toBeLessThanOrEqual(3);
  } finally {
    await api(page, 'PUT', 'property?site=demo', { goals: before });
  }
});

test('a goal the list of properties never names does not loop either', async ({ page }) => {
  await page.route('**/api/goals?**', async (r) => {
    const doc = await (await r.fetch()).json();
    await r.fulfill(json({ ...doc, selected: 'not-listed', goals: [{ ...doc.goals[0], id: 'not-listed', name: 'Not listed' }] }));
  });
  let asked = 0;
  page.on('request', (r) => { if (/\/api\/goals\?/.test(r.url())) asked += 1; });
  await open(page, '#/goals?site=demo');
  await expect(page.locator('.goal-name.on')).toHaveText('Not listed');
  await page.waitForTimeout(1000);
  expect(asked).toBe(1);
});
