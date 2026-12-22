// Whether and when the tracker starts: this browser's opt-out and its way back, and pages the browser prerenders.
import { test, expect, API, sleep, visitorId, waitForHits, ofType, named } from './helpers.mjs';

const types = (hits) => hits.filter((h) => h.type === 'pageview' || h.type === 'event').map((h) => h.name || h.type).sort();
const posts = (page) => { const seen = []; page.on('request', (r) => { if (r.url().startsWith(API + '/collect')) seen.push(r.url()); }); return seen; };
// Before the page's own scripts: a flag of localStorage (set once), and the usual stub with commands waiting in it.
const before = (page, { ignored = false, commands = [], prerendering = false } = {}) => page.addInitScript((o) => {
  if (o.ignored && !sessionStorage.getItem('was')) { sessionStorage.setItem('was', '1'); localStorage.setItem('ts_ignore', '1'); }
  if (o.prerendering) Object.defineProperty(Document.prototype, 'prerendering', { get: () => !window.shown, configurable: true });
  window.tidesight = window.tidesight || function () { (window.tidesight.q = window.tidesight.q || []).push(arguments); };
  for (const c of o.commands) window.tidesight(...c);
}, { ignored, commands, prerendering });
const activate = (page) => page.evaluate(() => { window.shown = 1; document.dispatchEvent(new Event('prerenderingchange')); });

test('opting back in counts the page at once', async ({ page, request }) => {
  await before(page, { ignored: true });
  const sent = posts(page);
  await page.goto('/index.html?site=core');
  await page.waitForFunction(() => !!localStorage.getItem('ts_cfg_core'));
  await page.evaluate(() => tidesight('track', 'while_out'));
  await sleep(1500);
  expect(sent).toEqual([]);
  await page.evaluate(() => { tidesight('ignore', false); tidesight('track', 'back_in'); });
  const vid = await visitorId(page);
  const hits = await waitForHits(request, { vid }, (h) => named(h, 'back_in').length === 1 && ofType(h, 'pageview').length === 1);
  expect(types(hits)).toEqual(['back_in', 'pageview']);
  expect(await page.evaluate(() => localStorage.getItem('ts_ignore'))).toBeNull();
  // Out and in again on the same page: one page, one set of listeners.
  await page.evaluate(() => { tidesight('ignore'); tidesight('track', 'out_again'); tidesight('ignore', false); tidesight('track', 'in_again'); });
  const more = await waitForHits(request, { vid }, (h) => named(h, 'in_again').length === 1);
  expect(types(more)).toEqual(['back_in', 'in_again', 'pageview']);
});

test('opting back in before the tracker has started works too', async ({ page, request }) => {
  await before(page, { ignored: true, commands: [['ignore', false], ['track', 'queued']] });
  await page.goto('/index.html?site=core');
  const vid = await visitorId(page);
  const hits = await waitForHits(request, { vid }, (h) => named(h, 'queued').length === 1);
  expect(types(hits)).toEqual(['pageview', 'queued']);
});

test('opting out before the tracker has started sends nothing', async ({ page }) => {
  await before(page, { commands: [['track', 'queued'], ['ignore']] });
  const sent = posts(page);
  await page.goto('/index.html?site=core');
  await page.waitForFunction(() => !!localStorage.getItem('ts_cfg_core'));
  await sleep(1800);
  expect(sent).toEqual([]);
  expect(await page.evaluate(() => localStorage.getItem('ts_vid'))).toBeNull();
});

test('opting in does not override Do Not Track', async ({ page }) => {
  await page.addInitScript(() => Object.defineProperty(Navigator.prototype, 'doNotTrack', { get: () => '1' }));
  const sent = posts(page);
  await page.goto('/index.html?site=private');
  await page.waitForFunction(() => !!localStorage.getItem('ts_cfg_private'));
  await page.evaluate(() => { tidesight('ignore', false); tidesight('track', 'x'); });
  await sleep(1800);
  expect(sent).toEqual([]);
});

test('a prerendered page that is never shown sends nothing', async ({ page }) => {
  await before(page, { prerendering: true, commands: [['track', 'seen_early']] });
  const sent = posts(page);
  await page.goto('/index.html?site=core');
  await page.waitForFunction(() => !!localStorage.getItem('ts_cfg_core'));
  await page.evaluate(() => tidesight('track', 'seen_late'));
  await sleep(1800);
  await page.goto('about:blank');
  await sleep(300);
  expect(sent).toEqual([]);
});

test('a prerendered page counts when it is shown, its pageview first', async ({ page, request }) => {
  await before(page, { prerendering: true, commands: [['track', 'seen_early']] });
  await page.goto('/index.html?site=core');
  await page.waitForFunction(() => !!localStorage.getItem('ts_cfg_core'));
  await page.evaluate(() => tidesight('track', 'seen_late'));
  await sleep(400);
  await activate(page);
  const vid = await visitorId(page);
  const hits = await waitForHits(request, { vid }, (h) => named(h, 'seen_late').length === 1);
  expect(types(hits)).toEqual(['pageview', 'seen_early', 'seen_late']);
  const pv = ofType(hits, 'pageview')[0];
  expect(pv.data.nav).toBe('prerender');
  expect(named(hits, 'seen_early')[0].data.pid).toBe(pv.data.pid);
});
