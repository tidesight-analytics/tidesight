// A property linked to another site of a search engine: whose figures the reports hold until it has answered.
import { expect, json, open, test } from './helpers.mjs';

test('a new link that does not work says that the earlier figures are kept', async ({ page }) => {
  let error = 'This account may not read https://other.example/.';
  await page.route('**/api/search_engines?**', async (r) => {
    const doc = await (await r.fetch()).json();
    doc.imports.google = { ...doc.imports.google, target: 'https://other.example/', figures_of: 'sc-domain:tidewater.example', error, retry_at: Date.now() + 3600000 };
    await r.fulfill(json(doc));
  });
  await open(page, '#/property?site=demo&tab=search');
  await expect(page.locator('.import-status .notice.warn')).toContainText('the reports keep the figures of sc-domain:tidewater.example');
  error = null;
  await page.reload();
  await expect(page.locator('.import-status .notice').first()).toContainText('they replace those of sc-domain:tidewater.example');
});
