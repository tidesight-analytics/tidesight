// Where the page is (data-shell), and what a session that ends does to it.
import { AUTH, expect, FRESH, go, json, open, signIn, test } from './helpers.mjs';

test.use({ allowed: /status of (401|503)/ });

const shell = (page) => page.locator('body');
const user = (page) => page.locator('#login input[name=username]');

test('a session that ends while a page refreshes itself never empties the sign-in form', async ({ page }) => {
  await page.clock.install();
  await signIn(page);
  await go(page, '#/realtime?site=demo');
  await expect(page.locator('#title')).toHaveText('Realtime');
  await expect(page.locator('.hero')).toBeVisible();
  await page.context().clearCookies(); // the session ended elsewhere
  await page.clock.fastForward(11000);
  await expect(shell(page)).toHaveAttribute('data-shell', 'signed-out');
  await expect(page.locator('#login .login-error')).toHaveText('Your session ended: sign in again.');
  await user(page).fill('admin');
  await page.locator('#login input[name=password]').fill('test-pass');
  await page.clock.fastForward(35000);
  await page.evaluate(() => import('./js/api.js').then((m) => m.api('sites')).catch(() => {})); // one more answer 401
  await expect(user(page)).toHaveValue('admin');
  await page.keyboard.press('Control+k');
  await expect(page.locator('.palette-input')).toHaveCount(0); // no shortcut while signed out
  await page.locator('#login button[type=submit]').click();
  await expect(page.locator('#title')).toHaveText('Realtime'); // signed in again, at the same place
  await expect(shell(page)).toHaveAttribute('data-shell', 'ready');
});

test('on a phone the menu is folded behind a button that names the page', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 800 });
  await open(page, '#/overview?site=demo');
  const menu = page.locator('.menu-btn'), content = page.locator('#nav a', { hasText: 'Content' });
  await expect(menu).toHaveText('Overview');
  await expect(content).toBeHidden();
  expect((await page.locator('#title').boundingBox()).y).toBeLessThan(180); // the page itself is on the first screen
  await menu.click();
  await expect(menu).toHaveAttribute('aria-expanded', 'true');
  await expect(page.locator('#theme')).toBeVisible();
  await content.click();
  await expect(page.locator('#title')).toHaveText('Content');
  await expect(menu).toHaveText('Content');
  await expect(content).toBeHidden();
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
  await page.setViewportSize({ width: 1280, height: 800 });
  await expect(content).toBeVisible();
  await expect(menu).toBeHidden();
});

test('a dialog does not stay over the sign-in form', async ({ page }) => {
  await signIn(page);
  await go(page, '#/properties?add=1');
  await page.locator('.dialog input').first().fill('ended.example');
  await page.getByRole('button', { name: 'Continue' }).click();
  await page.context().clearCookies();
  await page.getByRole('button', { name: 'Create property' }).click();
  await expect(user(page)).toBeFocused();
  await expect(page.locator('.dialog')).toHaveCount(0);
  await expect(shell(page)).not.toHaveClass(/modal-open/);
});

test('a file sent after the session ended leads to the sign-in form too', async ({ page }) => {
  await signIn(page);
  await page.context().clearCookies();
  const status = await page.evaluate(() => import('./js/api.js').then((m) => m.upload('history_upload', new File(['x'], 'a.zip'), { site: 'demo' }))
    .then(() => 200, (e) => e.status));
  expect(status).toBe(401);
  await expect(shell(page)).toHaveAttribute('data-shell', 'signed-out');
});

test('an API that does not answer can be tried again', async ({ page }) => {
  await page.route('**/api/sites', (r) => r.fulfill(json({ error: 'The disk is full.' }, 503)));
  await page.goto('/dashboard/');
  await expect(page.locator('.error-box')).toContainText('The dashboard API is not reachable. The disk is full.');
  await expect(shell(page)).toHaveAttribute('data-shell', 'unreachable');
  await page.keyboard.press('Control+k');
  await expect(page.locator('.palette-input')).toHaveCount(0);
  await page.unroute('**/api/sites');
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(shell(page)).toHaveAttribute('data-shell', 'ready');
  await expect(page.locator('#view > .grid')).toBeVisible();
});

test('the first account and the password links', async ({ page }) => {
  await page.goto(FRESH);
  await expect(shell(page)).toHaveAttribute('data-shell', 'first-account');
  await expect(page.getByLabel('Setup code')).toBeFocused();
  await page.goto('about:blank');
  await page.goto(AUTH); // a first visit: nobody's session ended
  await expect(shell(page)).toHaveAttribute('data-shell', 'signed-out');
  await expect(page.locator('#login .login-error')).toBeHidden();
  await page.route('**/api/password_link', (r) => r.fulfill(json({ error: 'Busy: try again.' }, 503)));
  await page.goto('about:blank');
  await page.goto(AUTH + '#password=abcdefghijklmnopqrstuvwxyz012345');
  await expect(page.locator('#login h1')).toHaveText('This link could not be checked'); // not "it was used"
  await page.unroute('**/api/password_link');
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.locator('#login h1')).toHaveText('This link does not work');
  await expect(shell(page)).toHaveAttribute('data-shell', 'password-link');
});
