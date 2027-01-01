// DOM helpers shared by plugins (bundled into each plugin at build time; unused helpers are tree-shaken).

// A short, fairly stable CSS selector: stops at the nearest id, skips generated class names.
export function selector(el) {
  const out = [];
  for (let i = 0; el && el.nodeType === 1 && i < 5; i++, el = el.parentElement) {
    if (el.id && /^[A-Za-z][\w-]*$/.test(el.id)) { out.unshift('#' + el.id); break; }
    let s = el.tagName.toLowerCase();
    const cls = (typeof el.className === 'string' ? el.className : '').split(/\s+/)
      .filter((c) => /^[A-Za-z_-][\w-]*$/.test(c) && !/\d{3}|^(css|sc|jsx)-/.test(c)).slice(0, 2);
    if (cls.length) s += '.' + cls.join('.');
    const p = el.parentElement;
    if (p && el !== document.body) {
      const same = [].filter.call(p.children, (c) => c.tagName === el.tagName);
      if (same.length > 1) s += ':nth-of-type(' + (same.indexOf(el) + 1) + ')';
    }
    out.unshift(s);
    if (el === document.body) break;
  }
  return out.join('>');
}

// The nearest ancestor (or self) matching a selector.
export function closest(el, sel) {
  return el && el.closest ? el.closest(sel) : null;
}

// Elements with the ts-no-track class (or inside one) are ignored by the behaviour plugins.
export function noTrack(el) {
  return !!closest(el, '.ts-no-track');
}

// Subtrees whose text is never read: masked, not tracked, typed into (editors), form values, code.
const HIDDEN = '.ts-mask,.ts-no-track,[contenteditable]:not([contenteditable="false"]),[role="textbox"],input,textarea,' +
  'select,script,style,noscript,template';

// Visible text of an element, collapsed and truncated. Never what a visitor typed: no value of a text field,
// textarea or select, nothing from editable or masked (.ts-mask, .ts-no-track) elements or inside them. With
// `own`, only the element's own text nodes (cheap on large containers).
export function text(el, max, own) {
  if (!el || el.nodeType !== 1 || el.isContentEditable || closest(el, '.ts-mask,.ts-no-track,[role="textbox"]')) return;
  const tag = el.tagName, limit = (max || 100) * 4;
  let t = '';
  if (tag === 'INPUT') { if (/^(submit|button|reset)$/i.test(el.type)) t = el.value; } // author-defined labels only
  else if (tag !== 'TEXTAREA' && tag !== 'SELECT') {
    if (own) t = [].map.call(el.childNodes, (n) => (n.nodeType === 3 ? n.nodeValue : '')).join('');
    else { // the text of the subtree, without what HIDDEN covers, and only as much as is needed
      const F = window.NodeFilter, walk = document.createTreeWalker(el, F.SHOW_ELEMENT | F.SHOW_TEXT, {
        acceptNode: (n) => (n.nodeType === 3 ? F.FILTER_ACCEPT : n.matches(HIDDEN) ? F.FILTER_REJECT : F.FILTER_SKIP)
      });
      for (let n = walk.nextNode(); n && t.length < limit; n = walk.nextNode()) t += n.nodeValue;
    }
  }
  t = /\S/.test(t || '') ? t : el.getAttribute('aria-label') || el.getAttribute('alt') || el.getAttribute('title') || '';
  return String(t).replace(/\s+/g, ' ').trim().slice(0, max || 100).replace(/[\ud800-\udbff]$/, '') || undefined; // never half an emoji
}

// addEventListener with the handler wrapped by api.safe, so nothing can throw into the host page.
// Capture and passive unless options are given.
export function listen(api, target, type, fn, opts) {
  try { target.addEventListener(type, api.safe(fn), opts || { capture: true, passive: true }); } catch (e) { /* old browser */ }
}

// Run fn when the browser is idle (at the latest after `ms`).
export function idle(fn, ms) {
  const w = window;
  if (w.requestIdleCallback) w.requestIdleCallback(fn, { timeout: ms || 2000 }); else setTimeout(fn, 1);
}

// Long work without holding up the page: step(ms) does about `ms` of it and answers true when all is done. Each step
// runs when the browser is idle, or after 30 ms on a page that never is.
export function slices(api, step) {
  const w = window, next = () => { if (w.requestIdleCallback) w.requestIdleCallback(run, { timeout: 30 }); else setTimeout(run, 16); };
  const run = api.safe((t) => { if (!step(t && !t.didTimeout ? Math.max(3, Math.min(8, t.timeRemaining() - 2)) : 4)) next(); });
  next();
}

// Run fn just after the browser has drawn a frame: the page is laid out then, and measuring it costs nothing. Hidden
// pages draw no frames: after 200 ms at the latest.
export function afterFrame(api, fn) {
  let done = 0;
  const go = api.safe(() => { if (!done) { done = 1; fn(); } });
  requestAnimationFrame(() => setTimeout(go, 0));
  setTimeout(go, 200);
}

// Run fn at a quiet moment, for work that takes long enough to be felt: for `still` ms the page has been loaded, no
// finger, key or wheel has touched it and it has not been busy itself (a page still building itself holds up the
// timer below), and the browser is idle, or has not been once in 4 s (a page that is always moving). After `max` ms (Infinity: never) it runs all the same.
export function quiet(api, fn, max, still) {
  const w = window, d = document, now = Date.now, end = now() + (max || 5000), gap = still || 700;
  const types = ['pointerdown', 'pointerup', 'touchstart', 'touchend', 'keydown', 'wheel', 'scroll'], o = { capture: true, passive: true };
  let last = now(), down = 0, tick = last, never = 0;
  const seen = api.safe((e) => { last = now(); if (/down$|start$/.test(e.type) && e.type !== 'keydown') down = 1; else if (/up$|end$/.test(e.type)) down = 0; });
  types.forEach((t) => d.addEventListener(t, seen, o));
  const go = () => { types.forEach((t) => d.removeEventListener(t, seen, o)); fn(); };
  const calm = () => !down && now() - last >= gap;
  const look = api.safe(() => {
    const t = now();
    if (t >= end) return go();
    if (d.readyState !== 'complete' || t - tick > 300) last = t;
    tick = t;
    if (!calm()) return setTimeout(look, 200);
    const left = Math.max(1, Math.min(2000, end - now()));
    if (!w.requestIdleCallback) return go();
    w.requestIdleCallback(api.safe((t) => { if (now() >= end || (calm() && (t.didTimeout ? ++never > 1 : now() - tick < 300))) go(); else { tick = now(); look(); } }), { timeout: left });
  });
  look();
}

// Document size [width, height] in CSS pixels.
export function pageSize() {
  const d = document, e = d.documentElement, b = d.body || e;
  return [Math.max(e.scrollWidth, b.scrollWidth), Math.max(e.scrollHeight, b.scrollHeight)];
}

// Register a plugin with the core (works whether the core is already loaded or not). Markup can make
// window.tidesight an element (<a id="tidesight">): only a function is called.
export function register(name, fn) {
  try {
    const w = window;
    if (typeof w.tidesight !== 'function') w.tidesight = function () { (w.tidesight.q = w.tidesight.q || []).push(arguments); };
    w.tidesight('_plugin', name, fn);
  } catch (e) { /* never into the page */ }
}
