// Whether and when the tracker starts: this browser's opt-out and its way back, and pages the browser prerenders.
import { test, expect, API, sleep, visitorId, getHits, hidePage, waitForHits, ofType, named } from './helpers.mjs';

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

// A first visit whose visitor leaves before /config.js has answered.
const slowConfig = async (page) => { let answer; const until = new Promise((r) => { answer = r; }); await page.route(/:8787\/config\.js/, async (r) => { await until; await r.continue().catch(() => {}); }); return answer; };
const running = (page) => page.waitForFunction(() => window.tidesight && window.tidesight.v);
const marked = (hits, mark) => hits.filter((h) => String(h.data.url).includes(mark));
const kept = (page) => page.evaluate(() => [...Object.keys(localStorage), ...document.cookie.split('; ')].filter((k) => k.startsWith('ts_')));

test('leaving before the configuration came: the visit is counted, nothing is written in the browser', async ({ page, request }) => {
  await before(page, { commands: [['track', 'queued']] });
  const answer = await slowConfig(page), mark = 'early-' + Date.now();
  await page.goto('/index.html?site=core&utm_campaign=' + mark, { waitUntil: 'commit' });
  await running(page);
  await page.goto('/page2.html?site=none', { waitUntil: 'commit' });
  await expect.poll(async () => types(marked(await getHits(request, { site: 'core' }), mark))).toEqual(['pageview', 'queued']);
  expect(marked(await getHits(request, { site: 'core' }), mark).every((h) => h.visitor_id === null && h.session_id === null)).toBe(true);
  expect(await page.evaluate(() => localStorage.getItem('ts_vid'))).toBeNull();
  answer();
});

test('leaving before the configuration came: a known visitor keeps their id', async ({ page, request }) => {
  await page.goto('/index.html?site=core');
  const vid = await visitorId(page);
  await waitForHits(request, { vid }, (h) => ofType(h, 'pageview').length === 1);
  await page.evaluate(() => localStorage.removeItem('ts_cfg_core'));
  const answer = await slowConfig(page), mark = 'known-' + Date.now();
  await page.goto('/index.html?site=core&utm_campaign=' + mark, { waitUntil: 'commit' });
  await running(page);
  await page.goto('/page2.html?site=none', { waitUntil: 'commit' });
  await waitForHits(request, { vid }, (h) => marked(ofType(h, 'pageview'), mark).length === 1);
  answer();
});

test('leaving before the configuration came: not counted when the browser asks not to be tracked', async ({ page }) => {
  await page.addInitScript(() => Object.defineProperty(Navigator.prototype, 'doNotTrack', { get: () => '1' }));
  const answer = await slowConfig(page), sent = posts(page);
  await page.goto('/index.html?site=private', { waitUntil: 'commit' });
  await running(page);
  await page.goto('/page2.html?site=none', { waitUntil: 'commit' });
  await sleep(800);
  expect(sent).toEqual([]);
  answer();
});

test('hidden before the configuration came, then shown again: one page, and the visit goes on with ids', async ({ page, request }) => {
  const answer = await slowConfig(page), mark = 'back-' + Date.now();
  await page.goto('/index.html?site=core&utm_campaign=' + mark, { waitUntil: 'commit' });
  await running(page);
  await hidePage(page);
  await expect.poll(async () => types(marked(await getHits(request, { site: 'core' }), mark))).toEqual(['pageview']);
  expect(await kept(page)).toEqual([]);
  await page.evaluate(() => { Object.defineProperty(Document.prototype, 'visibilityState', { get: () => 'visible', configurable: true }); document.dispatchEvent(new Event('visibilitychange')); });
  answer();
  const vid = await visitorId(page);
  await page.evaluate(() => tidesight('track', 'later'));
  const hits = await waitForHits(request, { vid }, (h) => named(h, 'later').length === 1 && ofType(h, 'consent').length === 1);
  expect(named(hits, 'later')[0].session_id).toMatch(/^c-/);
  expect(types(marked(await getHits(request, { site: 'core' }), mark))).toEqual(['later', 'pageview']);
});
