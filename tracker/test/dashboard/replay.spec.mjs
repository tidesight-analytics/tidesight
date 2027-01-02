// Session replays: the recording comes in parts, plays from the first one, and has controls of its own.
import { api, expect, hashParams, json, open, test } from './helpers.mjs';

// The recorded page is in a frame that runs no script: Playwright's tracing tries to, and the browser says so.
const FRAME = /Blocked script execution in '/;
test.use({ allowed: FRAME });

// A page with a counter, recorded for `seconds`: one pointer move and one change a second, but for a pause in the middle.
const START = 1790000000000;
function recording(seconds, quiet = [20, 50]) {
  const text = (id, t) => ({ type: 3, id, textContent: t });
  const events = [{ type: 4, timestamp: START, data: { href: 'https://example.com/', width: 800, height: 600 } },
    { type: 2, timestamp: START + 10, data: { initialOffset: { left: 0, top: 0 }, node: { type: 0, id: 1, childNodes: [{ type: 2, id: 2, tagName: 'html', attributes: {}, childNodes: [
      { type: 2, id: 3, tagName: 'head', attributes: {}, childNodes: [] },
      { type: 2, id: 4, tagName: 'body', attributes: {}, childNodes: [{ type: 2, id: 5, tagName: 'h1', attributes: {}, childNodes: [text(6, 'second 0')] }] }] }] } } }];
  for (let s = 1; s <= seconds; s++) {
    if (s > quiet[0] && s < quiet[1]) continue;
    events.push({ type: 3, timestamp: START + s * 1000, data: { source: 1, positions: [{ x: 10 * (s % 60), y: 50, id: 5, timeOffset: 0 }] } },
      { type: 3, timestamp: START + s * 1000 + 5, data: { source: 0, texts: [{ id: 6, value: 'second ' + s }], attributes: [], removes: [], adds: [] } });
  }
  return events;
}
// Serves it in `cuts` parts; hold: a promise a part waits for; asked: the parts that were asked for.
async function serve(page, events, { parts = 4, hold = () => null, asked = [], fail = () => false } = {}) {
  const size = Math.ceil(events.length / parts);
  await page.route('**/api/replay?**', async (route) => {
    const n = +new URL(route.request().url()).searchParams.get('chunk');
    asked.push(n);
    await hold(n);
    if (fail(n)) return route.fulfill(json({ error: 'busy' }, 503));
    const mine = events.slice(n * size, (n + 1) * size), last = n + 1 >= parts;
    return route.fulfill(json({ session: 'x', events: mine, chunks: parts, truncated: false, bytes: 1000, next: last ? null : n + 1, started_at: START,
      last_chunk_at: events[(parts - 1) * size].timestamp, loaded_to: last ? null : events[(n + 1) * size].timestamp }));
  });
}
async function first(page) {
  await open(page, '#/replays?site=demo');
  const [, list] = await api(page, 'GET', 'replays?site=demo&limit=50&period=30d');
  return list.rows.map((r) => r.session_key);
}
const show = (page, key) => page.evaluate((k) => { location.hash = '#/replays?' + new URLSearchParams({ site: 'demo', session: k }); }, key);
const time = async (page) => { const [m, s] = (await page.locator('.rp-time').textContent()).split(' / ')[0].split(':').map(Number); return m * 60 + s; };
const picture = (page) => page.frameLocator('.rp-page iframe').locator('h1');

test('says at once that it loads, plays from the first part, and fetches the rest meanwhile', async ({ page }) => {
  const [key] = await first(page), asked = [];
  let go, more;
  const gate = new Promise((r) => { go = r; }), later = new Promise((r) => { more = r; });
  await serve(page, recording(80), { asked, hold: (n) => (n === 0 ? gate : n === 2 ? later : null) });
  await show(page, key);
  await expect(page.locator('.rp-ring')).toBeVisible();
  await expect(page.getByText('Loading the recording…')).toBeVisible();
  await expect(page.locator('.rp-side .kv')).toContainText('Landing'); // the visit's details do not wait for it
  go();
  await expect(page.locator('.rp-loading')).toBeHidden();
  await expect(page.getByRole('button', { name: 'Pause' })).toBeVisible();
  await expect(picture(page)).toHaveText(/second [1-9]/);
  await expect(page.locator('.rp-time')).toHaveText(/ \/ 1:/); // the length is known before all of it is there
  await expect.poll(() => asked).toEqual([0, 1, 2]);
  // Further than what is there: it waits, and says so.
  await page.locator('.rp-track').focus();
  await page.keyboard.press('End');
  await expect(page.getByText('Loading the next part…')).toBeVisible();
  more();
  await expect(page.locator('.rp-loading')).toBeHidden();
  await expect(picture(page)).toHaveText('second 80');
  expect(asked).toEqual([0, 1, 2, 3]);
});

test('the track, the keys, the speed and the pauses', async ({ page }) => {
  const [key] = await first(page);
  await serve(page, recording(80));
  await show(page, key);
  await expect(page.locator('.rp-loaded')).toHaveAttribute('style', /width: 100%/);
  await expect(page.locator('.rp-idles i')).toHaveCount(1);
  await page.keyboard.press('Space');
  await expect(page.getByRole('button', { name: 'Play', exact: true })).toBeVisible();
  const box = await page.locator('.rp-track').boundingBox();
  await page.mouse.click(box.x + box.width * 0.75, box.y + box.height / 2);
  await expect.poll(() => time(page)).toBe(60);
  await expect(picture(page)).toHaveText(/second (59|60)/);
  const period = new URL(page.url()).hash;
  await page.keyboard.press('ArrowLeft'); // and not the previous period
  await expect.poll(() => time(page)).toBe(55);
  await page.keyboard.press('ArrowRight');
  await expect.poll(() => time(page)).toBe(60);
  expect(new URL(page.url()).hash).toBe(period);
  // Half a minute without anyone is skipped; asked not to, it is not.
  await page.mouse.click(box.x + box.width * 0.245, box.y + box.height / 2);
  await page.getByRole('radio', { name: '2×' }).click();
  await page.locator('.rp-stage').click();
  await expect.poll(() => time(page), { timeout: 9000 }).toBeGreaterThan(50);
  await page.getByLabel('Skip pauses').uncheck();
  await expect(page.locator('.rp-idles')).toBeHidden();
  await page.reload(); // remembered
  await expect(page.getByLabel('Skip pauses')).not.toBeChecked();
  await expect(page.getByRole('radio', { name: '2×' })).toHaveAttribute('aria-checked', 'true');
});

test.describe('a connection that fails', () => {
  test.use({ allowed: /503|Blocked script execution in '/ });
  test('what is there plays, and the rest can be asked for again', async ({ page }) => {
    test.setTimeout(60000);
    const [key] = await first(page);
    let broken = true;
    await serve(page, recording(80), { fail: (n) => n === 2 && broken });
    await show(page, key);
    await expect(picture(page)).toHaveText(/second [1-9]/);
    await expect(page.getByText('The rest of the recording could not be loaded.')).toBeVisible({ timeout: 20000 });
    broken = false;
    await page.getByRole('button', { name: 'Try again' }).click();
    await expect(page.locator('.rp-loaded')).toHaveAttribute('style', /width: 100%/);
    await expect(page.getByText('The rest of the recording could not be loaded.')).toBeHidden();
  });
});

test('a real recording: what happened beside it, the next one, and those already watched', async ({ page }) => {
  const keys = await first(page);
  await page.locator('#view tbody tr').first().click();
  await expect(page.locator('.rp-loading')).toBeHidden();
  const one = hashParams(page).get('session');
  await expect(page.locator('.rp-list li').first()).toContainText('Page');
  await expect(page.locator('#filters')).toBeHidden(); // one recording has no period
  await page.locator('.rp-list button').last().click();
  await expect(page.locator('.rp-list li[aria-current]')).toHaveCount(1);
  await page.getByRole('button', { name: 'Next recording' }).click();
  await expect.poll(() => hashParams(page).get('session')).not.toBe(one);
  await expect(page.locator('.rp-loading')).toBeHidden();
  await page.getByRole('link', { name: '← All recordings' }).click();
  await expect(page.getByText('Watched', { exact: true })).toHaveCount(2);
  await page.getByRole('radio', { name: 'Not watched' }).click();
  await expect(page.getByText('Watched', { exact: true })).toHaveCount(0);
  expect(keys.length).toBeGreaterThan(2);
});

test('on a phone nothing is wider than the screen', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const [key] = await first(page);
  await serve(page, recording(80));
  await show(page, key);
  await expect(page.locator('.rp-loading')).toBeHidden();
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
  const bar = await page.locator('.rp-bar').boundingBox();
  expect(bar.y + bar.height).toBeLessThanOrEqual(844);
});
