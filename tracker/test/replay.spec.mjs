// Heavy data sent to /chunk: mouse movement, session replay (rrweb) and DOM snapshots.
import { test, expect, sleep, visitorId, getHits, waitForHits, ofType, hidePage } from './helpers.mjs';
import { pluginsReady, getChunks, waitForChunks, captureChunks, chunkBodies } from './plugin-helpers.mjs';

async function open(page, request, url, ...plugins) {
  await page.goto(url);
  const vid = await visitorId(page);
  const hits = await waitForHits(request, { vid }, (h) => ofType(h, 'pageview').length >= 1);
  if (plugins.length) await pluginsReady(page, ...plugins);
  return { vid, pid: ofType(hits, 'pageview')[0].page_id };
}

test.describe('mouse movement', () => {
  test('pointer positions are sampled and sent as chunks, per page', async ({ page, request }) => {
    await captureChunks(page);
    const { vid, pid } = await open(page, request, '/plugins.html?site=test', 'mouse');
    await page.mouse.move(20, 20);
    await page.mouse.move(400, 300, { steps: 20 });
    await sleep(120);
    await page.mouse.move(600, 100, { steps: 10 });
    await sleep(120);
    await hidePage(page); // sent at once, uncompressed, by a keepalive fetch
    const rows = await waitForChunks(request, vid, (c) => c.some((x) => x.kind === 'mouse'));
    const mouse = rows.filter((c) => c.kind === 'mouse');
    expect(mouse.map((c) => [c.seq, c.page_id])).toEqual([[0, pid]]);
    expect(mouse[0].meta).toMatchObject({ site: 'test', k: 'mouse', sent_encoding: 'identity' });
    const body = (await chunkBodies(page)).filter((b) => b.k === 'mouse');
    expect(body.length).toBe(1);
    expect([body[0].how, body[0].keepalive, body[0].referrerPolicy]).toEqual(['fetch', true, 'origin']);
    const data = JSON.parse(body[0].text);
    expect(data).toMatchObject({ pw: expect.any(Number), ph: expect.any(Number), vw: 1280, vh: 720 });
    expect(data.pts.length).toBeGreaterThanOrEqual(3);
    let prev = -1;
    for (const [x, y, dt] of data.pts) {
      expect(x).toBeGreaterThanOrEqual(0);
      expect(y).toBeGreaterThanOrEqual(0);
      expect(dt).toBeGreaterThanOrEqual(prev); // ms since the chunk's ts
      prev = dt;
    }
    expect(data.pts[0][2]).toBe(0);
    expect(data.pts[data.pts.length - 1].slice(0, 2)).toEqual([600, 100]); // the resting position is kept
    // Sampled at most every interval_ms (50 ms on this site), however many move events there were.
    expect(data.pts.length).toBeLessThan(31);
    expect(body[0].ts).toBe(mouse[0].client_ts);
  });

  test('a SPA route ends the page\'s chunks; the next page starts again at seq 0', async ({ page, request }) => {
    await captureChunks(page);
    const { vid, pid } = await open(page, request, '/spa/index.html?site=test', 'mouse');
    await page.mouse.move(10, 200);
    await page.mouse.move(300, 220, { steps: 8 });
    await sleep(100);
    await page.click('#go-about');
    const hits = await waitForHits(request, { vid }, (h) => ofType(h, 'pageview').length === 2);
    const pid2 = ofType(hits, 'pageview')[1].page_id;
    await page.mouse.move(500, 300, { steps: 8 });
    await sleep(100);
    await hidePage(page);
    const rows = await waitForChunks(request, vid, (c) => c.filter((x) => x.kind === 'mouse').length === 2);
    expect(rows.filter((c) => c.kind === 'mouse').map((c) => [c.page_id, c.seq])).toEqual([[pid, 0], [pid2, 0]]);
  });
});

test.describe('session replay', () => {
  test('a chunk that a firewall refuses goes out again as a form', async ({ page, request }) => {
    const seen = [];
    await page.route(/\/chunk\?/, (r) => {
      const form = (r.request().headers()['content-type'] || '').startsWith('application/x-www-form-urlencoded');
      seen.push(form ? 'form' : 'refused');
      return form ? r.continue() : r.fulfill({ status: 403, contentType: 'text/html', body: 'Forbidden' });
    });
    const { vid } = await open(page, request, '/replay.html?site=replay', 'replay');
    // The first chunk holds the page itself: without it, the rest of the recording shows nothing.
    const rows = await waitForChunks(request, vid, (c) => c.some((x) => x.kind === 'replay'));
    expect(rows[0].seq).toBe(0);
    expect(seen.slice(0, 2)).toEqual(['refused', 'form']);
    await expect.poll(async () => +(await page.evaluate(() => localStorage.getItem('ts_form')))).toBeGreaterThan(Date.now());
  });

  test('rrweb chunks: one recording, ordered, compressed, masked', async ({ page, request }) => {
    const SECRET = 'hunter2-Secret';
    await captureChunks(page);
    const files = [];
    page.on('request', (r) => { if (r.url().includes('/ts/')) files.push(new URL(r.url()).pathname); });
    const { vid, pid } = await open(page, request, '/replay.html?site=replay', 'replay');
    // The first chunk (meta + full snapshot) goes out about a second after recording starts, gzip-compressed.
    let rows = await waitForChunks(request, vid, (c) => c.some((x) => x.kind === 'replay'));
    await page.click('#user');
    await page.keyboard.type('alice');
    await page.click('#pw');
    await page.keyboard.type(SECRET);
    await page.click('#add');
    await page.mouse.move(200, 200, { steps: 5 });
    await sleep(300);
    await hidePage(page); // the rest at once, uncompressed
    rows = await waitForChunks(request, vid, (c) => c.filter((x) => x.kind === 'replay').length >= 2);
    await sleep(500);
    rows = (await getChunks(request, vid)).filter((c) => c.kind === 'replay');
    expect(files).toContain('/ts/rrweb-record.js');
    const rec = rows[0].meta.rec;
    expect(rec).toMatch(/^[a-z0-9]{12}$/);
    expect(rows.map((c) => c.seq)).toEqual(rows.map((c, i) => i));
    for (const c of rows) {
      expect(c.meta.rec).toBe(rec);
      expect(c.page_id).toBe(pid);
      expect(c.session_id).toBeTruthy();
    }
    expect(rows[0].meta.sent_encoding).toBe('gzip');
    expect(rows[rows.length - 1].meta.sent_encoding).toBe('identity');

    const bodies = (await chunkBodies(page)).filter((b) => b.k === 'replay');
    expect(bodies.map((b) => b.seq)).toEqual(rows.map((c) => c.seq));
    const events = [];
    for (const b of bodies) {
      const evs = JSON.parse(b.text);
      expect(Array.isArray(evs)).toBe(true);
      expect(b.ts).toBe(evs[0].timestamp); // ts = the first event's time
      events.push(...evs);
    }
    expect(events[0].type).toBe(4); // Meta
    expect(events[0].data.href).toContain('/replay.html');
    expect(events[1].type).toBe(2); // FullSnapshot
    expect(events.some((e) => e.type === 3)).toBe(true); // incremental: input, mutation, mouse
    for (let i = 1; i < events.length; i++) expect(events[i].timestamp).toBeGreaterThanOrEqual(events[i - 1].timestamp - 50);
    const all = bodies.map((b) => b.text).join('\n');
    expect(all).not.toContain(SECRET); // passwords always masked
    expect(all).not.toContain('alice'); // all inputs masked by default
    expect(all).not.toContain('account 4242'); // .ts-mask text
    expect(all).not.toContain('Blocked widget'); // .ts-block element
    expect(all).toContain('Session replay'); // ordinary text is recorded
  });

  test('a SPA route continues the recording and marks the new page', async ({ page, request }) => {
    await captureChunks(page);
    const { vid } = await open(page, request, '/spa/index.html?site=replay', 'replay');
    await waitForChunks(request, vid, (c) => c.some((x) => x.kind === 'replay'));
    await page.click('#go-about');
    const hits = await waitForHits(request, { vid }, (h) => ofType(h, 'pageview').length === 2);
    const pid2 = ofType(hits, 'pageview')[1].page_id;
    await sleep(200);
    await hidePage(page);
    await waitForChunks(request, vid, (c) => c.filter((x) => x.kind === 'replay').length >= 2);
    const bodies = (await chunkBodies(page)).filter((b) => b.k === 'replay');
    expect(new Set(bodies.map((b) => b.rec)).size).toBe(1);
    expect(bodies.map((b) => b.seq)).toEqual(bodies.map((b, i) => i));
    const events = bodies.flatMap((b) => JSON.parse(b.text));
    const mark = events.find((e) => e.type === 5 && e.data.tag === 'pageview');
    expect(mark.data.payload).toEqual({ pid: pid2, url: 'http://127.0.0.1:8788/spa/about?site=replay' });
    expect(events.filter((e) => e.type === 2).length).toBe(1); // still one recording, no new full snapshot
  });

  test('rich-text editors are masked and URLs in the page are redacted', async ({ page, request }) => {
    await captureChunks(page);
    const { vid } = await open(page, request, '/replay-secrets.html?site=replay', 'replay');
    await waitForChunks(request, vid, (c) => c.some((x) => x.kind === 'replay'));
    await page.click('#editor');
    await page.keyboard.type('My private note');
    await page.click('#aria');
    await page.click('#add-link'); // a new link and a changed href: mutations
    await sleep(300);
    await hidePage(page);
    await waitForChunks(request, vid, (c) => c.filter((x) => x.kind === 'replay').length >= 2);
    await sleep(300);
    const all = (await chunkBodies(page)).filter((b) => b.k === 'replay').map((b) => b.text).join('\n');
    expect(all).toContain('Account settings'); // ordinary text is recorded
    for (const secret of ['DOMSECRET', 'SESSIONSECRET', 'SIGSECRET', 'MUTSECRET', 'ATTRSECRET', 'My private note',
      'Draft', 'Private ARIA draft', 'PRIVATE-DOC-ID', 'PRIVATEIMG', 'bank statement', 'jane.doe', 'MASKEDLINKSECRET',
      'PASTED-SECRET', 'STYLESECRET', 'DATASRCSECRET', 'SRCDOCSECRET']) expect(all).not.toContain(secret);
    expect(all).toContain('/account/reset?token=redacted&lang=en'); // redacted, not removed
    expect(all).toContain('/pay?session_id=redacted');
    expect(all).toContain('/pixel.png?sig=redacted 2x');
    expect(all).toContain('/invite?ticket=redacted');
  });

  test('rrweb loads as a global even on a page with an AMD loader', async ({ page, request }) => {
    await page.addInitScript(() => {
      window.define = function (name) { window.__amdDefined = name; };
      window.define.amd = {};
    });
    const { vid } = await open(page, request, '/replay.html?site=replay', 'replay');
    await waitForChunks(request, vid, (c) => c.some((x) => x.kind === 'replay'));
    expect(await page.evaluate(() => [typeof window.rrwebRecord, window.__amdDefined])).toEqual(['object', undefined]);
  });

  test('the recording starts at once, on a busy page under the visitor\'s fingers too', async ({ page, request }) => {
    await page.addInitScript(() => {
      setInterval(() => document.dispatchEvent(new KeyboardEvent('keydown', { key: 'a' })), 100);
      const spin = () => { const t = performance.now(); while (performance.now() - t < 12); requestAnimationFrame(spin); };
      requestAnimationFrame(spin);
    });
    await page.goto('/replay.html?site=replay');
    const vid = await visitorId(page);
    await waitForChunks(request, vid, (c) => c.some((x) => x.kind === 'replay'));
  });

  test('the page is read in short slices, and a page that changes meanwhile comes out as in one block', async ({ page, request }) => {
    await open(page, request, '/replay.html?site=none');
    await page.addScriptTag({ path: 'build/ts/rrweb-record.js' });
    const r = await page.evaluate(async () => {
      let seed = 7;
      const rnd = (n) => { seed = (seed * 1103515245 + 12345) % 2147483648; return Math.floor(seed / 65536) % n; };
      const box = document.body.appendChild(document.createElement('div'));
      const make = (depth) => {
        const e = document.createElement(['div', 'p', 'a', 'input', 'textarea', 'style', 'section', 'audio', 'x-box', 'select'][rnd(10)]);
        e.setAttribute('data-n', rnd(1000));
        if (e.nodeName === 'STYLE') { e.textContent = '.a' + rnd(99) + '{color:red}'; return e; }
        if (e.nodeName === 'SELECT') { e.innerHTML = '<option>a</option><option>b</option>'; return e; }
        if (/INPUT|TEXTAREA|AUDIO/.test(e.nodeName)) return e;
        if (e.nodeName === 'X-BOX' && rnd(2)) e.attachShadow({ mode: 'open' }).appendChild(make(depth + 1));
        for (let i = rnd(5); i >= 0; i--) e.appendChild(depth < 4 && rnd(3) ? make(depth + 1) : document.createTextNode('t' + rnd(1000)));
        return e;
      };
      for (let i = 0; i < 15; i++) box.appendChild(make(0));
      const scroller = document.body.appendChild(document.createElement('div'));
      scroller.style.cssText = 'height:50px;overflow:auto';
      scroller.innerHTML = '<div style="height:900px"></div>';
      scroller.scrollTop = 77;
      const all = () => [...box.querySelectorAll('*')].flatMap((e) => (e.shadowRoot ? [e, ...e.shadowRoot.querySelectorAll('*')] : [e]));
      const away = [];
      const change = () => {
        const l = all(), e = l[rnd(l.length)];
        if (!e) return box.append(make(0));
        switch (rnd(12)) {
          case 0: e.setAttribute('data-c', rnd(1000)); break;
          case 1: e.className = rnd(2) ? 'ts-mask' : rnd(2) ? 'ts-block' : 'x'; break;
          case 2: if (e.parentNode) { away.push(e); e.remove(); } break;
          case 3: if (away.length) { const b = away.pop(); b.setAttribute('data-away', rnd(1000)); if (b.firstChild) b.firstChild.textContent = 'away' + rnd(99); box.insertBefore(b, box.childNodes[rnd(box.childNodes.length)]); } break;
          case 4: l.filter((x) => /INPUT|TEXTAREA/.test(x.nodeName)).slice(rnd(9)).slice(0, 1).forEach((x) => { x.value = 'typed' + rnd(1000); }); break;
          case 5: l.filter((x) => x.nodeName === 'SELECT').slice(rnd(9)).slice(0, 1).forEach((x) => { x.selectedIndex = rnd(2); }); break;
          case 6: l.filter((x) => x.sheet).slice(rnd(9)).slice(0, 1).forEach((x) => x.sheet.insertRule('.z' + rnd(99) + '{top:0}')); break;
          case 7: l.filter((x) => x.nodeName === 'X-BOX' && !x.shadowRoot).slice(0, 1).forEach((x) => { x.attachShadow({ mode: 'open' }).append('shadow'); }); break;
          case 8: for (const c of e.childNodes) if (c.nodeType === 3) { c.data = 'new' + rnd(1000); break; } break;
          case 9: box.appendChild(e.cloneNode(true)); break;
          default: box.insertBefore(make(1), box.childNodes[rnd(box.childNodes.length)]);
        }
      };
      const R = window.rrwebRecord.record, out = { slices: [], equal: [], live: [] };
      const opts = (evs) => ({ emit: (e) => evs.push(JSON.parse(JSON.stringify(e))), maskInputOptions: { password: true }, maskTextClass: 'ts-mask', blockClass: 'ts-block', slimDOMOptions: 'all', maskTextSelector: '[role=textbox]' });
      const tree = (evs) => JSON.stringify(evs.filter((e) => e.type === 2).pop().data.node, (k, v) => (k === 'id' || k === 'rootId' ? undefined : v));
      const ch = new MessageChannel(), wait = () => new Promise((f) => { ch.port1.onmessage = f; ch.port2.postMessage(0); });
      const slow = async (o) => { let n = 1; while (!R.prepare(o, n < 400 ? 0 : 5)) { if (++n % 3 === 0 && n < 300) change(); await wait(); } change(); change(); scroller.scrollTop = 70 + n % 9; return n; };
      for (let round = 0; round < 6; round++) {
        const a = [], b = [];
        out.slices.push(await slow(opts(a)));
        R(opts(a))();
        R(opts(b))(); // in one block
        out.equal.push(tree(a) === tree(b) && tree(a).includes('"rr_scrollTop":' + scroller.scrollTop));
      }
      // while a recording runs: node ids stay the recording's own
      const live = [], stop = R(opts(live));
      await slow(opts(live));
      const ids = () => JSON.stringify(live.filter((e) => e.type === 2).pop().data.node);
      R.takeFullSnapshot(true);
      const one = ids();
      R.takeFullSnapshot(true);
      out.live.push(one === ids());
      stop();
      return out;
    });
    expect(Math.min(...r.slices)).toBeGreaterThan(50);
    expect(r.equal).toEqual([true, true, true, true, true, true]);
    expect(r.live).toEqual([true]);
  });

  test('a recording stops after max_mb: a page that rebuilds itself all the time', async ({ page, request }) => {
    await page.route('**/config.js?**', async (route) => {
      const r = await route.fetch(), body = (await r.text()).replace(/"max_mb":\s*50/, '"max_mb":1');
      expect(body).toContain('"max_mb":1');
      await route.fulfill({ response: r, body });
    });
    const { vid } = await open(page, request, '/replay.html?site=replay');
    await waitForChunks(request, vid, (c) => c.some((x) => x.kind === 'replay'));
    const rebuild = (n) => page.evaluate(async (times) => {
      const box = document.body.appendChild(document.createElement('div'));
      for (let i = 0; i < times; i++) { box.innerHTML = '<p>' + ('<b>' + 'word '.repeat(20) + '</b>').repeat(700) + '</p>'; await new Promise((r) => { setTimeout(r, 20); }); }
    }, n);
    await rebuild(15);
    await sleep(500);
    const size = async () => (await getChunks(request, vid)).filter((c) => c.kind === 'replay').length;
    const before = await size();
    expect(before).toBeGreaterThan(1);
    await rebuild(15); // nothing more is recorded
    await hidePage(page);
    await sleep(500);
    expect(await size()).toBe(before);
  });

  test('a recording stops after max_minutes', async ({ page, request }) => {
    await page.clock.install(); // (its fake `performance` hides resource timing: wait for the first chunk instead)
    const { vid } = await open(page, request, '/replay.html?site=replay');
    await waitForChunks(request, vid, (c) => c.some((x) => x.kind === 'replay'));
    await page.clock.runFor('30:05'); // replay.max_minutes = 30
    await sleep(300);
    const before = (await getChunks(request, vid)).filter((c) => c.kind === 'replay').length;
    await page.click('#add'); // a DOM change and a click: nothing more is recorded
    await page.click('#add');
    await page.clock.runFor(15000);
    await hidePage(page);
    await sleep(1000);
    expect((await getChunks(request, vid)).filter((c) => c.kind === 'replay').length).toBe(before);
  });

  test('nothing is recorded on excluded paths', async ({ page, request }) => {
    const files = [];
    page.on('request', (r) => { if (r.url().includes('/ts/')) files.push(r.url()); });
    await page.goto('/excluded/page.html?site=replay');
    const vid = await visitorId(page);
    await page.click('#track');
    await sleep(2500);
    await hidePage(page);
    await sleep(800);
    expect(await getChunks(request, vid)).toEqual([]);
    expect(await getHits(request, { vid })).toEqual([]);
    expect(files.some((f) => f.includes('rrweb-record'))).toBe(false);
  });
});

test.describe('DOM snapshots', () => {
  test('one snapshot per page per session', async ({ page, request }) => {
    await captureChunks(page);
    const { vid, pid } = await open(page, request, '/plugins.html?site=snap', 'replay');
    let rows = await waitForChunks(request, vid, (c) => c.some((x) => x.kind === 'snapshot'));
    const snap = rows.find((c) => c.kind === 'snapshot');
    expect(snap).toMatchObject({ seq: 0, page_id: pid });
    expect(rows.some((c) => c.kind === 'replay')).toBe(false); // replay is off on this site
    const body = (await chunkBodies(page)).find((b) => b.k === 'snapshot');
    const evs = JSON.parse(body.text);
    expect(evs.map((e) => e.type)).toEqual([4, 2]); // Meta (href, width, height), FullSnapshot
    expect(evs[0].data).toMatchObject({ href: expect.stringContaining('/plugins.html'), width: 1280, height: 720 });
    expect(body.text).toContain('Behaviour plugins');
    expect(body.text).not.toContain('hidden-token-value'); // input values are masked
    // The same page again in this session: no new snapshot. Another page: one.
    await page.reload();
    await waitForHits(request, { vid }, (h) => ofType(h, 'pageview').length === 2);
    await sleep(3000);
    expect((await getChunks(request, vid)).filter((c) => c.kind === 'snapshot').length).toBe(1);
    await page.goto('/page2.html?site=snap');
    rows = await waitForChunks(request, vid, (c) => c.filter((x) => x.kind === 'snapshot').length === 2);
  });

  test('a page that wraps rrweb\'s record() gets its replay and its snapshot', async ({ page, request }) => {
    await page.addInitScript(() => {
      let r;
      Object.defineProperty(window, 'rrwebRecord', { get: () => r, set: (v) => {
        const record = (o) => v.record(o);
        record.takeFullSnapshot = (c) => v.record.takeFullSnapshot(c);
        record.addCustomEvent = (t, p) => v.record.addCustomEvent(t, p);
        r = { record };
      } });
    });
    const { vid } = await open(page, request, '/replay.html?site=replaysnap', 'replay');
    await waitForChunks(request, vid, (c) => c.some((x) => x.kind === 'snapshot') && c.some((x) => x.kind === 'replay'));
  });

  test('taken from the running recording when replay is on', async ({ page, request }) => {
    await captureChunks(page);
    const { vid, pid } = await open(page, request, '/replay.html?site=replaysnap', 'replay');
    await waitForChunks(request, vid, (c) => c.some((x) => x.kind === 'snapshot') && c.some((x) => x.kind === 'replay'));
    await sleep(1500); // the replay's next chunk holds the extra full snapshot
    await hidePage(page);
    await sleep(800);
    const rows = await getChunks(request, vid);
    expect(rows.filter((c) => c.kind === 'snapshot').map((c) => c.page_id)).toEqual([pid]);
    const bodies = await chunkBodies(page);
    const snap = JSON.parse(bodies.find((b) => b.k === 'snapshot').text);
    expect(snap.map((e) => e.type)).toEqual([4, 2]);
    const replay = bodies.filter((b) => b.k === 'replay').flatMap((b) => JSON.parse(b.text));
    expect(replay.filter((e) => e.type === 2).length).toBe(2); // the recording's own, plus the snapshot's
    expect(new Set(bodies.filter((b) => b.k === 'replay').map((b) => b.rec)).size).toBe(1);
  });
});
