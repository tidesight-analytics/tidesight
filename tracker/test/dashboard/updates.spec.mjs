// What an admin sees of new versions that install themselves, and of a server whose PHP or Python is not the one that
// Tidesight is made for. The tests run from a git checkout, which never updates itself: the API's answers are changed.
import { AUTH, expect, json, open, signIn, test } from './helpers.mjs';

const DAY = 86400000;
const card = (page) => page.locator('section.card', { has: page.locator('h2.card-title', { hasText: /^Updates$/ }) });

// The server of an installation: `more` over what `GET update` answers; what is sent is kept in `sent`.
async function installation(page, more, sent = []) {
  const doc = { current: '', repository: 'https://example.net/tidesight', latest: null, available: false, release_url: null, checked_at: Date.now(), error: null, request: null,
    last_update: null, git: false, managed_by: null, rollback: 'jobs.py update --rollback', state: 'idle', automatic: { on: true, fixed: false, at: null, why: null }, ...more };
  await page.route('**/api/update', async (r) => {
    if (!doc.current) doc.current = (await (await r.fetch({ method: 'GET', postData: null })).json()).current;
    if (r.request().method() === 'PUT') {
      const body = r.request().postDataJSON();
      sent.push(body);
      doc.automatic = { ...doc.automatic, on: body.automatic, at: null, why: body.automatic ? null : 'off' };
    }
    await r.fulfill(json(doc));
  });
  return sent;
}

test('a new version says when it installs itself, and the switch leaves it to the admin', async ({ page }) => {
  const sent = await installation(page, { latest: '0.99.0', available: true, state: 'available', release_url: 'https://example.net/notes', automatic: { on: true, fixed: false, at: Date.now() + 2 * DAY, why: null } });
  await signIn(page);
  await open(page, '#/status', AUTH);
  await expect(card(page).locator('.notice')).toContainText(/Tidesight 0\.99\.0 is available: you run [\d.]+\. What is new\. It installs itself after .+\d\./);
  await expect(card(page).getByRole('button', { name: 'Update to 0.99.0' })).toBeEnabled(); // nobody has to wait
  await expect(page.locator('#version .update-badge')).toHaveCount(0); // nothing to do for anybody
  const auto = card(page).getByRole('switch', { name: 'Install new versions automatically' });
  await expect(auto).toBeChecked();
  await auto.click();
  await expect(page.locator('.toast')).toContainText('New versions wait for an admin.');
  await expect(auto).not.toBeChecked();
  await expect(card(page).locator('.notice')).not.toContainText('installs itself');
  expect(sent).toEqual([{ automatic: false }]);
  await page.reload();
  await expect(page.locator('#version .update-badge')).toBeVisible();
});

test('a version that waits for an admin says why', async ({ page }) => {
  const waits = { latest: '9.0.0', available: true, state: 'available', automatic: { on: true, fixed: false, at: null, why: 'major' } };
  await installation(page, waits);
  await signIn(page);
  await open(page, '#/status', AUTH);
  await expect(page.locator('#version .update-badge')).toBeVisible();
  await expect(card(page).locator('.notice.warn')).toContainText('Its first number is new: read what changes, then install it.');
  await page.unroute('**/api/update');
  await installation(page, { latest: '0.99.0', available: true, state: 'failed', automatic: { on: false, fixed: true, at: null, why: 'off' },
    last_update: { to: '0.99.0', at: Date.now() - DAY, automatic: true, error: 'it needs PHP 9.1 or later, and this website runs PHP 8.4.1' } });
  await page.reload();
  await expect(card(page)).toContainText('The update to 0.99.0 failed (1 d ago): it needs PHP 9.1 or later, and this website runs PHP 8.4.1. Nothing was changed.');
  await expect(card(page).getByRole('switch')).toBeDisabled();
  await expect(card(page)).toContainText('The configuration file says no: [server] auto_update.');
});

test('an old PHP or Python is said above every page, and a new one on the Status page', async ({ page }) => {
  const warning = 'This website runs PHP 8.1, which gets no more security fixes and is older than this version of Tidesight is made for.';
  await page.route('**/api/sites', async (r) => r.fulfill(json({ ...(await (await r.fetch()).json()), warning })));
  await signIn(page);
  for (const hash of ['#/overview', '#/properties']) {
    await open(page, hash, AUTH);
    await expect(page.getByRole('alert')).toHaveText(warning);
  }
  await page.unroute('**/api/sites');
  await page.route('**/api/status', async (r) => {
    const doc = await (await r.fetch()).json();
    await r.fulfill(json({ ...doc, state: { ...doc.state, runtime: { state: 'new', name: 'PHP', version: '9.0.1', needs: '8.2', tested: '8.6', warning: null } } }));
  });
  await page.goto('about:blank');
  await open(page, '#/status', AUTH);
  await expect(page.getByRole('alert')).toHaveCount(0);
  await expect(page.locator('.card', { hasText: 'Storage mode' })).toContainText('PHP 9.0.1 is newer than any this version of Tidesight was tried with (8.6).');
});
