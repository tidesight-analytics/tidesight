#!/usr/bin/env node
/* What a website's owner does with the plugin in wp-admin, in a real browser: links into the reports, Back, a phone, a new
 * tab, and a session that ends.
 *
 *   node wordpress/tests/browser.mjs --url http://localhost:8080 --user admin --password secret
 *
 * The website needs a post that was read. Playwright comes from tracker/ (npm ci there). It changes nothing.
 */
import { createRequire } from 'node:module';

const { chromium, expect } = createRequire(new URL('../../tracker/package.json', import.meta.url))('@playwright/test');
const arg = (name) => { const i = process.argv.indexOf('--' + name); return i < 0 ? '' : process.argv[i + 1]; };
const URL_ = arg('url').replace(/\/$/, ''), only = arg('only'), ADMIN = URL_ + '/wp-admin/', PAGE = ADMIN + 'admin.php?page=tidesight';
const browser = await chromium.launch();
const slow = { timeout: 60000 };

async function signIn(page, to = ADMIN) {
  await page.goto(to);
  await page.fill('#user_login', arg('user'));
  await page.fill('#user_pass', arg('password'));
  await page.click('#wp-submit');
  await page.waitForURL(/wp-admin/, slow);
}
const frame = (page) => page.frameLocator('#tidesight');
const drawn = (page) => expect(frame(page).locator('#view .card').first()).toBeVisible(slow);

const checks = {
  async 'a post\'s number of views leads to that page\'s report'(page) {
    await page.goto(ADMIN + 'edit.php?orderby=tidesight&order=desc');
    await page.locator('td.column-tidesight a').first().click();
    await drawn(page);
    await expect(frame(page).locator('#filters')).toContainText(/Page/, slow);
    expect(page.url()).toContain('filters=');
  },
  async 'the dashboard is there again after Back and Forward'(page) {
    await page.goto(PAGE);
    await drawn(page);
    for (const back of [true, true, false]) {
      if (back) { await page.goto(ADMIN + 'edit.php'); await page.goBack(); } else { await page.goBack(); await page.goForward(); }
      if (page.url().includes('page=tidesight')) await drawn(page);
    }
    await page.goto(PAGE + '#/sources?period=7d');
    await expect(frame(page).locator('#title')).toHaveText('Acquisition', slow);
    await page.goto(ADMIN + 'edit.php');
    await page.goBack();
    await expect(frame(page).locator('#title')).toHaveText('Acquisition', slow);
  },
  async 'on a phone, the menu of the dashboard can be reached'(page) {
    for (const size of [{ width: 390, height: 844 }, { width: 700, height: 900 }, { width: 844, height: 390 }]) {
      await page.setViewportSize(size);
      await page.goto(PAGE);
      await drawn(page);
      await page.waitForTimeout(300);
      const box = await page.locator('#tidesight').boundingBox(), bar = await page.locator('#wpadminbar').boundingBox();
      const beside = await page.evaluate(() => Math.max(0, document.getElementById('adminmenuback').getBoundingClientRect().right));
      expect([box.x, box.x + box.width], JSON.stringify(size)).toEqual([beside, size.width]);
      expect(box.y, JSON.stringify(size)).toBeGreaterThanOrEqual(bar.y + bar.height - 1);
      // Only the frame scrolls, unless WordPress's own menu needs more room than the screen has.
      const over = await page.evaluate(() => [Math.max(innerHeight, document.getElementById('adminmenuwrap').getBoundingClientRect().bottom) - document.documentElement.scrollHeight, document.documentElement.scrollWidth - innerWidth]);
      expect(over[0], JSON.stringify(size)).toBeGreaterThanOrEqual(-1);
      expect(over[1], JSON.stringify(size)).toBe(0);
      const menu = frame(page).locator('.menu-btn');
      if (await menu.isVisible()) { await menu.click({ timeout: 3000 }); await expect(frame(page).locator('#nav a', { hasText: 'Locations' })).toBeVisible(); }
    }
  },
  async 'a report opened in a new tab is in wp-admin too'(page) {
    await page.goto(PAGE);
    await drawn(page);
    const [tab] = await Promise.all([page.context().waitForEvent('page'), frame(page).locator('#nav a', { hasText: 'Acquisition' }).click({ modifiers: ['ControlOrMeta'] })]);
    await tab.waitForURL(/wp-admin\/admin\.php\?page=tidesight#\/sources/, slow);
    await expect(frame(tab).locator('#title')).toHaveText('Acquisition', slow);
    await tab.close();
  },
  async 'a session that ended is WordPress\'s to renew, and the page goes on by itself'(page) {
    await page.goto(PAGE + '#/pages');
    await drawn(page);
    await page.context().clearCookies();
    await frame(page).locator('#nav a', { hasText: 'Acquisition' }).click();
    await expect(frame(page).locator('#login')).toContainText('signed out of WordPress', slow);
    await expect(frame(page).locator('#login input')).toHaveCount(0);
    const other = await page.context().newPage();
    await signIn(other);
    await other.close();
    await page.bringToFront();
    await drawn(page);
    await expect(frame(page).locator('#title')).toHaveText('Acquisition');
  },
  async 'the widget says today, yesterday, the period, and pages by their titles'(page) {
    await page.goto(ADMIN);
    const box = page.locator('#tidesight');
    await expect(box).toContainText('Visitors today', slow);
    for (const text of ['Yesterday', 'here now', 'Last 30 days', 'Home page']) await expect(box).toContainText(text);
  },
  async 'the settings fit a phone, refuse a wrong address and send a report'(page) {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(ADMIN + 'admin.php?page=tidesight-settings');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(390);
    const to = page.locator('[name="tidesight[report_to]"]'), before = await to.inputValue();
    await to.fill('someone@example.com, not an address');
    await page.click('#submit');
    await expect(page.locator('.notice-error, .error').first()).toContainText('not an address', slow);
    expect(await to.inputValue()).toContain('someone@example.com, not'); // to be corrected
    await page.reload();
    expect(await to.inputValue()).toBe(before); // what is saved
    await page.click('#tidesight-send');
    await expect(page.locator('#tidesight-sent')).toContainText(/Sent to|could not send/, slow);
  },
  async 'one\'s own visit does not count, unless asked from the statistics'(page) {
    const tag = page.locator('script[data-pagespeed-no-defer]');
    await page.goto(URL_ + '/');
    await expect(tag).toHaveCount(0);
    await page.goto(URL_ + '/?count-this-visit=1');
    await expect(tag).not.toHaveCount(0);
  },
  async 'the block of popular posts offers the content types'(page) { // nothing is saved
    await page.goto(ADMIN + 'post-new.php');
    await page.waitForFunction(() => window.wp && wp.blocks && wp.blocks.getBlockType('tidesight/popular') && wp.data.select('core/editor').getCurrentPostId(), null, slow);
    const type = () => page.evaluate(() => wp.data.select('core/block-editor').getBlocks()[0].attributes.type);
    await page.evaluate(() => {
      const block = wp.blocks.createBlock('tidesight/popular');
      wp.data.dispatch('core/block-editor').resetBlocks([block]);
      wp.data.dispatch('core/block-editor').selectBlock(block.clientId);
      wp.data.dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false);
      wp.data.dispatch('core/edit-post').openGeneralSidebar('edit-post/block');
    });
    const box = (name) => page.getByRole('checkbox', { name, exact: true });
    await expect(box('Posts')).toBeChecked(slow);
    await expect(box('Posts')).toBeDisabled(); // one at least
    await box('Pages').check();
    expect(await type()).toBe('post,page');
    await box('Posts').uncheck();
    expect(await type()).toBe('page');
  },
  async 'a link to a report leads there after signing in'(page) {
    await page.context().clearCookies();
    await signIn(page, PAGE + '#/sources?period=7d');
    await expect(frame(page).locator('#title')).toHaveText('Acquisition', slow);
    expect(page.url()).toContain('#/sources');
  }
};

let failed = 0;
for (const [name, check] of Object.entries(checks)) {
  if (only && !name.includes(only)) continue;
  const context = await browser.newContext({ viewport: { width: 1280, height: 800 }, locale: 'en-GB' }), page = await context.newPage();
  try {
    await signIn(page);
    await check(page);
    console.log('  ok   ' + name);
  } catch (e) {
    failed++;
    console.log('  FAIL ' + name + '\n       ' + String(e.message || e).replace(/\n/g, '\n       ').slice(0, 1500));
    if (arg('pictures')) await page.screenshot({ path: arg('pictures') + '/fail-' + failed + '.png' }).catch(() => {});
  }
  await context.close();
}
await browser.close();
console.log(failed ? failed + ' failed' : 'all passed');
process.exit(failed ? 1 : 0);
