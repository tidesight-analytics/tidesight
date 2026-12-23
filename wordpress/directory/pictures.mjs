// The pictures of the plugin's page on wordpress.org, which are not part of the plugin: its SVN repository has them in
// assets/ (README.md here).
//
//   node wordpress/directory/pictures.mjs                             # the icon and the banner
//   node wordpress/directory/pictures.mjs --site http://localhost:8080  # the screenshots too, from a WordPress with the plugin
//
// --site: made for tests, with statistics in it; signs in as admin / admin-test (--user, --password). --page /a-post/: the
// page to show under the toolbar, instead of the home page. Needs the tracker's Playwright (cd tracker && npm install &&
// npx playwright install chromium).
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url)), REPO = resolve(HERE, '..', '..');
const { chromium } = createRequire(join(REPO, 'tracker', 'package.json'))('@playwright/test');
const arg = (name, fallback) => { const i = process.argv.indexOf(name); return i > 0 ? process.argv[i + 1] : fallback; };
const SITE = arg('--site', '');

const browser = await chromium.launch();
const picture = async (name, html, width, height, scale) => {
  const page = await browser.newPage({ viewport: { width, height }, deviceScaleFactor: scale });
  const folder = mkdtempSync(join(tmpdir(), 'tidesight-directory-')), file = join(folder, 'page.html');
  writeFileSync(file, '<!doctype html><meta charset="utf-8">' + html);
  await page.goto(pathToFileURL(file).href);
  await page.evaluate(() => document.fonts.ready);
  await page.screenshot({ path: join(HERE, name), omitBackground: true });
  await page.close();
  rmSync(folder, { recursive: true });
  console.log('  ' + name);
};

// The dashboard's icon, its waves going from edge to edge: at this size their ends would show.
const icon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 34 34"><rect width="34" height="34" fill="#0f2236"/><circle cx="17" cy="13.5" r="4.6" fill="#9fd1ff"/><g fill="none" stroke-linecap="round">'
  + '<path d="M-7.5 20.5c4-3.4 8-3.4 12.2 0s8.2 3.4 12.3 0 8.2-3.4 12.3 0 8.2 3.4 12.3 0" stroke="#e9eef3" stroke-width="2.3"/><path d="M-9 26.5c4-3 8-3 12.2 0s8.2 3 12.3 0 8.2-3 12.3 0 8.2 3 12.3 0" stroke="#9fd1ff" stroke-width="1.7" opacity=".7"/></g></svg>';
for (const size of [128, 256]) await picture(`icon-${size}x${size}.png`, `<style>body { margin: 0 } svg { display: block; width: ${size}px; height: ${size}px }</style>${icon}`, size, size, 1);

const at = (...p) => pathToFileURL(join(REPO, ...p)).href;
const banner = `<style>
  @font-face { font-family: Fraunces; src: url("${at('dashboard', 'vendor', 'fonts', 'fraunces-latin-italic.woff2')}"); font-style: italic; font-weight: 100 900; }
  @font-face { font-family: Plex; src: url("${at('dashboard', 'vendor', 'fonts', 'plex-sans-latin.woff2')}"); font-weight: 100 700; }
  body { margin: 0; width: 772px; height: 250px; overflow: hidden; color: #e9eef3; font-family: Plex, sans-serif;
    background: radial-gradient(480px 260px at 92% -10%, #1d4b72 0%, transparent 60%), radial-gradient(420px 300px at -10% 110%, #14395a 0%, transparent 60%), #0f2236; }
  svg.tides { position: absolute; inset: 0; width: 100%; height: 100%; opacity: .14; }
  .copy { position: absolute; left: 38px; top: 38px; width: 370px; }
  .brand { display: flex; align-items: center; gap: 9px; font: italic 600 24px Fraunces, serif; }
  .brand svg { width: 32px; height: 32px; }
  h1 { margin: 20px 0 0; font: italic 600 39px/1.05 Fraunces, serif; letter-spacing: -.02em; color: #fff; }
  h1 em { color: #9fd1ff; font-weight: 500; }
  p { margin: 14px 0 0; font-size: 15px; line-height: 1.45; color: #b9cadb; }
  .shot { position: absolute; left: 430px; top: 30px; width: 520px; border-radius: 9px; overflow: hidden; border: 1px solid rgba(255,255,255,.15);
    box-shadow: 0 24px 60px -18px rgba(0,0,0,.8), 0 0 50px -14px rgba(106,183,255,.35); transform: perspective(1000px) rotateY(-13deg) rotateX(3deg); transform-origin: 0 50%; }
  .shot img { display: block; width: 100%; }
</style>
<svg class="tides" viewBox="0 0 772 250" preserveAspectRatio="none"><g fill="none" stroke="#9fd1ff">
  <path d="M0 190 C 120 170, 240 210, 386 190 S 650 170, 772 190"/><path d="M0 212 C 130 192, 250 232, 400 212 S 660 192, 772 212"/><path d="M0 234 C 110 214, 230 254, 372 234 S 640 214, 772 234"/></g></svg>
<div class="copy">
  <div class="brand"><svg viewBox="0 0 34 34"><circle cx="17" cy="17" r="15.5" fill="none" stroke="#9fd1ff" stroke-opacity=".5"/><circle cx="17" cy="17" r="4" fill="#9fd1ff"/><path d="M3 22c3.5-3 7-3 10.5 0s7 3 10.5 0 7-3 7 0" fill="none" stroke="#e9eef3" stroke-width="1.6" stroke-linecap="round"/><path d="M5 26.5c3-2.4 6-2.4 9 0s6 2.4 9 0 4.5-2 6 0" fill="none" stroke="#9fd1ff" stroke-width="1.2" stroke-linecap="round" opacity=".7"/></svg>Tidesight</div>
  <h1>Your visitors,<br><em>on your own site</em>.</h1>
  <p>Complete web analytics inside WordPress.<br>No cookies needed, no account, no other company.</p>
</div>
<div class="shot"><img src="${at('docs', 'images', 'overview.png')}"></div>`;
await picture('banner-772x250.png', banner, 772, 250, 1);
await picture('banner-1544x500.png', banner, 772, 250, 2);

if (SITE) { // in the order of "Screenshots" in readme.txt
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 }, locale: 'en-US' });
  await page.addInitScript(() => addEventListener('DOMContentLoaded', () => document.head.append(Object.assign(document.createElement('style'), { textContent: '#wp-admin-bar-sqlite-db-integration { display: none !important; }' }))));
  await page.goto(SITE + '/wp-login.php');
  await page.fill('#user_login', arg('--user', 'admin'));
  await page.fill('#user_pass', arg('--password', 'admin-test'));
  await page.click('#wp-submit');
  await page.waitForURL(/wp-admin/, { timeout: 60000 });
  const shot = async (n, whole) => { await page.mouse.move(1439, 899); await page.waitForTimeout(1500); await page.screenshot({ path: join(HERE, `screenshot-${n}.png`), fullPage: !!whole }); console.log(`  screenshot-${n}.png`); };
  await page.goto(SITE + '/wp-admin/admin.php?page=tidesight');
  await page.frameLocator('#tidesight').locator('#view svg').first().waitFor({ timeout: 60000 });
  await shot(1);
  await page.goto(SITE + '/wp-admin/index.php');
  await page.locator('[data-tidesight] svg').first().waitFor({ timeout: 60000 });
  await shot(2);
  await page.goto(SITE + arg('--page', '/'));
  await page.hover('#wp-admin-bar-tidesight');
  await page.locator('#wp-admin-bar-tidesight svg').first().waitFor({ timeout: 60000 });
  await page.waitForTimeout(1500);
  await page.screenshot({ path: join(HERE, 'screenshot-3.png') });
  console.log('  screenshot-3.png');
  await page.setViewportSize({ width: 1440, height: 1360 }); // all of it, with the menu to the bottom
  await page.goto(SITE + '/wp-admin/admin.php?page=tidesight-settings');
  await shot(4, true);
}
await browser.close();
