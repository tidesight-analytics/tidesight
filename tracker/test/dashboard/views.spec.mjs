// The menu and the command palette offer the same pages.
import { AUTH, expect, open, signIn, test } from './helpers.mjs';

const menu = (page) => page.locator('#nav a > span:not(.nav-count)').allTextContents();
async function palette(page) {
  await page.keyboard.press('Control+k');
  const box = page.locator('.palette-input');
  await expect(box).toBeFocused();
  const names = await page.locator('.palette-item .pi-label').allTextContents();
  await page.keyboard.press('Escape');
  return names;
}

test('without signing in, nobody is offered the Users page', async ({ page }) => {
  await open(page);
  expect(await menu(page)).not.toContain('Users');
  expect(await palette(page)).not.toContain('Users');
});

test('an admin is offered it in both, a viewer in neither', async ({ page }) => {
  await signIn(page);
  expect(await menu(page)).toContain('Users');
  expect(await palette(page)).toContain('Users');
  await page.evaluate(() => fetch('api/logout', { method: 'POST', headers: { 'X-Tidesight': '1' } }));
  await page.goto('about:blank');
  await signIn(page, 'viewer', 'view-pass');
  expect(await menu(page)).not.toContain('Users');
  const offered = await palette(page);
  expect(offered).not.toContain('Users');
  expect(offered).toContain('Status');
});
