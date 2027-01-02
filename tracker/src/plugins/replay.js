// Session replay (feature replay, sampled per session) and DOM snapshots for heatmap backgrounds (dom_snapshots),
// both recorded with rrweb (MIT), lazy-loaded from ts/rrweb-record.js next to this file.
//
// Replay: one recording per page load, id `rec`; SPA route changes continue it (same rec, seq keeps counting) and
// add an rrweb custom event "pageview" {pid, url}. Chunks of rrweb events (kind "replay", JSON array, gzip) go to
// /chunk every 10 s, at 200 events or 500 KB, and ~1 s after a full snapshot; when the page is hidden or left the
// rest goes out at once, uncompressed, in pieces of at most 48 KB: the first by sendBeacon, the others by fetch
// (browsers allow ~64 KB of beacons in flight per page, and the core's own events must fit too).
// Only the page's own thread can read the page, so the copy of the whole page a recording starts with is read, redacted
// and written a few milliseconds at a time (read(), pump()), from the moment the page's HTML is there. So is the full
// copy taken again every 5 minutes, and the DOM snapshot.
// Recording stops after opts.replay.max_minutes or max_mb (of events, before compression), and on an excluded path (restarting, as a new recording, on the
// next tracked page). Inputs are masked (all by default, passwords always), and so is the text of rich-text editors
// (contenteditable, role=textbox) unless mask_all_inputs is off; .ts-mask text is masked, .ts-block elements are
// blocked. URLs in the recorded page (links, images, form actions…) get the same redaction as every URL the
// tracker sends.
//
// DOM snapshots: once per page (path, plus the hash for #/ routes) per session, ~1.5 s after load or route, a
// chunk of kind "snapshot" holding [Meta, FullSnapshot] rrweb events. Taken with a short rrweb recording that stops
// at once, or, while a replay is recording, from a full snapshot taken in that recording (rrweb cannot run two
// recordings). Pages already snapshotted are remembered in sessionStorage (ts_snap).
import { register, listen, slices, afterFrame } from '../lib/dom.js';
import { chunker, excluded } from '../lib/chunk.js';
import { scrubText } from '../lib/scrub.js';

// Attributes holding URLs, redacted in full snapshots and mutations.
const AGAIN = 3e5, LONGEST = 15000;
const URL_ATTRS = { href: 1, src: 1, action: 1, formaction: 1, poster: 1, data: 1, cite: 1, background: 1, ping: 1, longdesc: 1, 'xlink:href': 1 };
// Inside a masked subtree (an editor, .ts-mask), what a visitor put there can also be in attributes: links they
// pasted, image data, mentions. These are blanked; the elements themselves stay, for the layout.
const PRIVATE_ATTR = /^(?:href|src|srcset|alt|title|value|placeholder|xlink:href|aria-.*|data-.*)$/;

register('replay', (api) => {
  const w = window, d = document, rp = api.enabled('replay'), sn = api.enabled('dom_snapshots');
  // rrweb loads from the collector, through the core (api.load: core 0.3+), never from a URL read off the page.
  if ((!rp && !sn) || !api.load || !api.base) return;
  const o = (k, v) => api.opt('replay', k, v);
  const maskAll = o('mask_all_inputs', true) !== false, maskClass = String(o('mask_text_class', 'ts-mask'));
  const EDITORS = '[contenteditable]:not([contenteditable="false"]),[role="textbox"]';
  const config = () => ({
    emit: api.safe(emit), maskAllInputs: maskAll, maskInputOptions: { password: true },
    maskTextClass: maskClass, blockClass: o('block_class', 'ts-block'),
    // What visitors type into rich-text editors is text, not an input value: masked like inputs. mask_all_text
    // masks every text node (code editors that draw what is typed outside any input).
    maskTextSelector: o('mask_all_text', false) ? '*' : maskAll ? EDITORS : undefined,
    blockSelector: 'input[type=hidden]', // rrweb's input masking skips hidden fields (tokens): leave them out
    recordCanvas: !!o('record_canvas', false), sampling: { mousemove: 50, scroll: 150, input: 'last' },
    slimDOMOptions: 'all', errorHandler: (e) => { api.log(e); return true; }
  });

  // rrweb: a UMD file setting the global rrwebRecord (the build makes it ignore AMD loaders on the page).
  const rr = () => { const r = w.rrwebRecord; return r && typeof r.record === 'function' ? r : null; };
  let R = rr(), waiting = null;
  const load = (cb) => {
    if (R) return cb(R);
    if (waiting) return waiting.push(cb);
    waiting = [cb];
    api.load(api.base + '/ts/rrweb-record.js?v=' + api.v, () => {
      R = rr();
      if (R) waiting.splice(0).forEach((f) => api.safe(f)(R));
    });
  };

  // URLs in the recorded DOM: the redaction of every URL the tracker sends (a reset link on the page, a form
  // posting to ?session_id=…, a signed image in a style). srcset holds several URLs, each with a descriptor.
  const css = (v) => v.replace(/url\(\s*(['"]?)([^'")]*)\1\s*\)/gi, (m, q, u) => 'url(' + q + api.scrub(u) + q + ')');
  const scrubValue = (n, v) => {
    if (n === 'srcset' || n === 'imagesrcset') return v.split(',').map((p) => p.replace(/^(\s*)(\S+)/, (m, s, u) => s + api.scrub(u))).join(',');
    if (URL_ATTRS[n] || n.slice(0, 5) === 'data-') return api.scrub(v);
    if (n === 'style' || n === '_csstext') return css(v);
    if (n === 'srcdoc') return css(scrubText(api, v));
    return v;
  };
  // Elements whose content the visitor typed (editors, when inputs are masked) or the site masked (.ts-mask):
  // inside them, private attributes go too.
  const masking = (a) => !!a && ((maskAll && (('contenteditable' in a && a.contenteditable !== 'false') || a.role === 'textbox')) ||
    (typeof a.class === 'string' && (' ' + a.class + ' ').indexOf(' ' + maskClass + ' ') >= 0));
  const scrubAttrs = (a, masked) => {
    if (!a || typeof a !== 'object') return;
    Object.keys(a).forEach((k) => {
      const v = a[k], n = k.toLowerCase();
      if (masked && PRIVATE_ATTR.test(n)) a[k] = '';
      else if (typeof v === 'string') a[k] = scrubValue(n, v);
      else if (n === 'style' && v && typeof v === 'object') { // a style mutation: {property: value | [value, priority]}
        Object.keys(v).forEach((p) => {
          if (typeof v[p] === 'string') v[p] = css(v[p]);
          else if (Array.isArray(v[p]) && typeof v[p][0] === 'string') v[p][0] = css(v[p][0]);
        });
      }
    });
  };
  // node id -> 1 for an element whose content is masked, 2 for a node inside one (from snapshots and mutations)
  let masks = new Map();
  // Redacts a tree of nodes and writes it as JSON into `parts`: answers a function that does it for about `ms`, true
  // when all is done. JSON.stringify alone would be one block, and as long as the page is large.
  const writer = (root, inside, parts) => {
    const todo = [[root, inside]];
    return (ms) => {
      const until = performance.now() + ms;
      while (todo.length) {
        const x = todo.pop();
        if (typeof x === 'string') { parts.push(x); continue; }
        const n = x[0], m = scrubNode(n, x[1]), kids = n && n.childNodes;
        if (!Array.isArray(kids)) parts.push(JSON.stringify(n));
        else {
          parts.push(JSON.stringify(Object.assign({}, n, { childNodes: undefined })).slice(0, -1) + ',"childNodes":[');
          todo.push(']}');
          for (let i = kids.length; i--;) { todo.push([kids[i], m]); if (i) todo.push(','); }
        }
        if (performance.now() > until) break;
      }
      return !todo.length;
    };
  };
  const scrubNode = (n, inMask) => {
    if (!n || typeof n !== 'object') return inMask;
    const m = inMask || masking(n.attributes);
    if (m && n.id != null) masks.set(n.id, inMask ? 2 : 1);
    if (api.scrub) scrubAttrs(n.attributes, inMask);
    return m;
  };
  const scrubTree = (root, inside) => {
    const stack = [[root, inside]];
    while (stack.length) {
      const [n, inMask] = stack.pop(), m = scrubNode(n, inMask);
      if (n && Array.isArray(n.childNodes)) for (let i = 0; i < n.childNodes.length; i++) stack.push([n.childNodes[i], m]);
    }
  };
  const scrubEvent = (e) => { // a FullSnapshot goes through writer()
    const x = e.data;
    if (!x || !api.scrub) return;
    if (e.type === 4) x.href = api.scrub(x.href); // Meta: the page URL
    else if (e.type === 3 && x.source === 0) { // IncrementalSnapshot, Mutation
      (x.adds || []).forEach((m) => m && scrubTree(m.node, masks.has(m.parentId)));
      (x.attributes || []).forEach((m) => {
        if (!m) return;
        if (m.id != null && !masks.has(m.id) && masking(m.attributes)) masks.set(m.id, 1);
        scrubAttrs(m.attributes, masks.get(m.id) === 2);
      });
    }
  };

  const out = chunker(api, 'replay'), snaps = chunker(api, 'snapshot');
  let rec = '', stop = null, seq = 0, all = 0, buf = [], size = 0, timer = 0, due = 0, maxT = 0, ended = 0, grab = null, te, again = 0, asked = 0;
  const tag = () => '&rec=' + rec;

  const flush = () => {
    clearTimeout(timer);
    timer = 0;
    if (buf.length) out.send(seq++, buf[0][0], '[' + buf.map((b) => b[1]).join() + ']', tag());
    buf = [];
    size = 0;
  };
  const schedule = (ms) => {
    const t = Date.now() + ms;
    if (timer && due <= t) return;
    clearTimeout(timer);
    due = t;
    timer = setTimeout(api.safe(flush), ms);
  };
  const halt = () => { const s = stop; stop = null; clearTimeout(maxT); clearTimeout(again); if (s) s(); };
  const end = () => { pump(Infinity); flush(); rec = ''; setTimeout(api.safe(halt), 0); }; // never stop rrweb from inside its emit

  // Events in the order they came: [event, for the recording, for the DOM snapshot]. All but a full snapshot are
  // written at once; those that come while one is being written wait behind it.
  const line = [];
  let writing = null, parts = [], pumping = 0;
  const pump = (ms) => {
    const until = performance.now() + ms;
    while (line.length) {
      const [e, r, g] = line[0];
      let s;
      try {
        if (e.type === 2) {
          if (!writing) { masks = new Map(); parts = []; writing = writer(e.data.node, false, parts); }
          if (!writing(Math.max(1, until - performance.now()))) return false;
          const data = Object.assign({}, e.data, { node: 0 });
          s = JSON.stringify(Object.assign({}, e, { data: 0 })).replace('"data":0', () =>
            '"data":' + JSON.stringify(data).replace('"node":0', () => '"node":' + parts.join('')));
        } else { scrubEvent(e); s = JSON.stringify(e); }
      } catch (x) { api.log(x); s = ''; } // this one is lost, not those behind it
      if (e.type === 2) { writing = null; parts = []; }
      line.shift();
      if (!s) continue;
      if (r) keep(e, s);
      if (g) g(e, s);
      if (performance.now() > until) return !line.length;
    }
    return true;
  };
  function emit(e) {
    const g = grab && (e.type === 4 || e.type === 2) ? grab : null; // Meta, FullSnapshot
    if (rec && excluded(api)) return end(); // an SPA route into an excluded path: nothing from it is kept
    if (!rec && !g) return;
    line.push([e, !!rec, g]);
    if (pumping) return;
    if (e.type !== 2) return void pump(Infinity);
    pumping = 1;
    slices(api, (ms) => { const done = pump(ms); if (done) pumping = 0; return done; });
  }
  const keep = (e, s) => {
    buf.push([e.timestamp, s]);
    size += s.length;
    if ((all += s.length) > (+o('max_mb', 50) || 50) * 1e6 && !ended) { ended = 1; setTimeout(api.safe(end), 0); } // not from inside pump()
    if (buf.length >= 200 || size >= 5e5) flush();
    else schedule(e.type === 2 ? 1000 : 10000); // the large full snapshot goes out soon, compressed
  };

  // Reads the page in slices, then calls fn at once: the full snapshot fn asks rrweb for finds nearly all of it ready.
  // One at a time: a full snapshot uses up what was read.
  const readers = [];
  const read = (fn) => {
    readers.push(fn);
    if (readers.length > 1) return;
    const go = () => {
      const t = Date.now();
      const prepare = (ms) => {
        if (!R.record.prepare) return true; // the page put a function of its own around rrweb's
        try { return R.record.prepare(config(), ms) || Date.now() - t > LONGEST; } catch (e) { api.log(e); return true; } // rrweb then reads it in one block
      };
      const use = () => {
        if (!prepare(8)) return slices(api, step); // it changed a lot in the meantime
        api.safe(readers[0])();
        if (R.record.unprepare) R.record.unprepare();
        readers.shift();
        if (readers.length) go();
      };
      const step = (ms) => { const ready = prepare(ms); if (ready) afterFrame(api, use); return ready; };
      slices(api, step);
    };
    if (d.readyState === 'loading') listen(api, d, 'DOMContentLoaded', go, { once: true }); else go();
  };

  const refresh = () => {
    again = setTimeout(api.safe(() => read(() => {
      if (!stop) return;
      R.record.takeFullSnapshot(true);
      refresh();
    })), AGAIN);
  };
  const start = () => {
    if (!rp || rec || ended || asked || excluded(api)) return;
    asked = 1;
    load(() => read(() => {
      asked = 0;
      if (rec || stop || excluded(api)) return;
      rec = api.rid(12);
      seq = all = 0;
      try { stop = R.record(config()) || null; } catch (e) { api.log(e); }
      if (!stop) { rec = ''; buf = []; size = 0; return; }
      maxT = setTimeout(api.safe(() => { ended = 1; end(); }), (+o('max_minutes', 30) || 30) * 6e4);
      refresh();
    }));
  };

  // Unload: everything at once, uncompressed; beacons within a byte budget, fetch for the rest.
  const unload = () => {
    pump(Infinity);
    clearTimeout(timer);
    timer = 0;
    let used = 0, piece = [], first = 0, n = 0;
    const bytes = (s) => { try { return (te = te || new TextEncoder()).encode(s).length; } catch (e) { return s.length * 3; } };
    const budget = (s) => { const k = bytes(s); return used + k <= 48e3 ? !!(used += k) : false; };
    out.drain(budget);
    snaps.drain(budget);
    const ship = () => {
      if (!piece.length) return;
      const body = '[' + piece.join() + ']';
      api.chunk('replay', seq++, first, body, budget(body), tag());
      piece = [];
      n = 0;
    };
    buf.forEach((b) => {
      const k = bytes(b[1]) + 1;
      if (n + k > 48e3) ship();
      if (!piece.length) first = b[0];
      piece.push(b[1]);
      n += k;
    });
    ship();
    buf = [];
    size = 0;
  };

  // DOM snapshot of the current page, once per page per session.
  let snapT = 0;
  const snap = () => {
    if (excluded(api)) return;
    const sid = api.sid();
    if (!sid && Math.random() > 0.1) return; // without ids, a visit is not known to have sent this page already
    const key = () => api.hash(location.pathname + (/^#[!/]/.test(location.hash) ? location.hash : '')), k = key();
    const sent = () => {
      let st = null;
      try { st = JSON.parse(api.tab().getItem('ts_snap')); } catch (e) { /* none */ }
      return !st || st.s !== sid || !st.p ? { s: sid, p: [] } : st;
    };
    if (sent().p.indexOf(k) >= 0) return;
    load(() => read(() => {
      if (key() !== k || excluded(api) || sent().p.indexOf(k) >= 0) return; // the next page asks for its own
      const evs = [];
      let t0 = 0;
      grab = (e, s) => {
        t0 = t0 || e.timestamp;
        if (evs.push(s) < 2 || e.type !== 2) return;
        const st = sent();
        st.p.push(k);
        try { api.tab().setItem('ts_snap', JSON.stringify(st)); } catch (x) { /* storage blocked */ }
        snaps.send(0, t0, '[' + evs.join() + ']');
      };
      try {
        if (stop) R.record.takeFullSnapshot(true);
        else if (!rec) { const s = R.record(config()); if (s) s(); }
      } catch (e) { api.log(e); }
      grab = null;
    }));
  };
  const wantSnap = () => {
    if (!sn) return;
    clearTimeout(snapT);
    const later = () => { snapT = setTimeout(api.safe(snap), 1500); };
    if (d.readyState === 'complete') later(); else listen(api, w, 'load', later, { once: true, passive: true });
  };

  api.on('pageview', () => {
    try {
      if (stop) R.record.addCustomEvent('pageview', { pid: api.pid(), url: api.scrub ? api.scrub(api.url()) : api.url() });
    } catch (e) { /* not recording */ }
    start();
    wantSnap();
  });
  api.on('route', () => { pump(Infinity); snaps.drain(0); });
  api.on('hide', unload);
  api.on('leave', unload);
  start();
  wantSnap();
});
