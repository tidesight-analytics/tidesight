// Added to the rrweb recorder by build.mjs (inside its module, before it is minified): a full snapshot taken in slices.
//
// rrweb copies the whole page in one block of work, which a visitor can feel on a large page. record.prepare(options,
// ms) does that work beforehand, at most about `ms` at a time, and keeps what it has for each finished part of the
// page. Between two slices the page goes on: whatever it changes is forgotten again (by a MutationObserver, and by
// comparing what no observer tells: values of fields, style sheets changed by scripts). When prepare() answers true,
// the next full snapshot (record() or record.takeFullSnapshot(), called in the same task) takes those parts as they
// are and reads only what is missing, so it is as exact as one made in one block. record.unprepare() drops it all.
//
// Not noticed between two slices: a rule of a style sheet edited in place, and a shadow root attached to an ordinary
// element that was already read.
let slicer = null;

function serializeNodeWithId(n, options) {
  const s = slicer;
  if (!s || !s.on) return serializeWhole(n, options);
  const c = s.cache.get(n);
  if (c && c[1] === options.needsMask && c[2] === options.preserveWhiteSpace && c[3] === options.cssCaptured) return c[0];
  // Out of time: back to prepare(). Each slice finishes one part at least, so it always ends.
  if (s.until && s.fresh && performance.now() > s.until) throw s;
  const sn = serializeWhole(n, options);
  if (s.until) {
    s.cache.set(n, [sn, options.needsMask, options.preserveWhiteSpace, options.cssCaptured]);
    s.fresh++;
    if (n.nodeType === 1) s.scan.push(n);
    const v = unseen(n, sn, options);
    if (v !== undefined) s.unseen.set(n, v);
  }
  return sn;
}

// What an element shows that no observer tells when it changes, to compare. NaN (never equal): read again at the end,
// for what rrweb has to follow from the snapshot on (frames, shadow roots, style sheets of other websites).
function unseen(n, sn, options) {
  if (n.nodeType !== 1) return;
  if (sn && (index.shadowRoot(n) || sn.attributes.rr_width)) return NaN; // rr_width: a blocked element, by its size
  const t = n.nodeName.toUpperCase();
  if (t === 'INPUT' || t === 'TEXTAREA' || t === 'SELECT') return n.value + '|' + n.checked;
  if (t === 'OPTION') return n.selected;
  if (t === 'STYLE' || t === 'LINK') {
    if (t === 'LINK' && sn && sn.attributes.rel && /stylesheet|preload/.test(sn.attributes.rel)) return NaN;
    try { return n.sheet ? n.sheet.cssRules.length : -1; } catch (e) { return -2; }
  }
  if (t === 'IFRAME' || t === 'AUDIO' || t === 'VIDEO' || t === 'DIALOG' || (t === 'CANVAS' && options.recordCanvas)) return NaN;
  if (t.indexOf('-') > 0) return 0; // a custom element: it may get its shadow root later
}

// n has changed: it and everything around it is read again.
function forget(s, n) {
  for (; n; n = n.nodeType === 11 ? index.host(n) : index.parentNode(n)) s.cache.delete(n); // 11: a shadow root
}
function forgetAll(s, n) {
  s.cache.delete(n);
  index.childNodes(n).forEach((c) => forgetAll(s, c));
}
function changed(s, records) {
  records.forEach((m) => {
    forget(s, m.target);
    m.addedNodes.forEach((n) => forgetAll(s, n)); // it may have changed while it was out of the page
  });
}

// Which elements are scrolled, once all is read: on a page that keeps changing, asking for a scroll position makes the
// browser lay out the whole page, so it is not asked while reading. Those scrolled from then on say so themselves.
function scanScrolls(s, until) {
  while (s.scan.length) {
    const el = s.scan.pop();
    if (el.scrollTop || el.scrollLeft) s.scrolled.add(el);
    if (performance.now() > until) break;
  }
  return !s.scan.length;
}

function dropSlices() {
  const s = slicer;
  slicer = null;
  if (!s) return;
  s.observer.disconnect();
  s.undo.forEach((f) => f());
}

function prepareSlice(o, ms) {
  if (!slicer) {
    if (!recording) mirror.reset();
    const s = slicer = { cache: new Map(), unseen: new Map(), roots: new Set(), scan: [], scrolled: new Set(), undo: [], on: 0, until: 0, fresh: 0 };
    s.observer = new (mutationObserverCtor()[0])((r) => changed(s, r));
    const scrolled = (e) => s.scrolled.add(e.target);
    s.watch = (root) => {
      s.observer.observe(root, { attributes: true, characterData: true, childList: true, subtree: true });
      root.addEventListener('scroll', scrolled, { capture: true, passive: true });
      s.undo.push(() => root.removeEventListener('scroll', scrolled, true));
    };
    s.watch(document);
  }
  const s = slicer;
  changed(s, s.observer.takeRecords());
  s.on = 1;
  s.fresh = 0;
  const until = s.until = performance.now() + ms;
  try {
    snapshot(document, {
      mirror, blockClass: o.blockClass, blockSelector: o.blockSelector, maskTextClass: o.maskTextClass,
      maskTextSelector: o.maskTextSelector, inlineStylesheet: o.inlineStylesheet,
      maskAllInputs: o.maskAllInputs === true ? true : o.maskInputOptions || { password: true },
      maskTextFn: o.maskTextFn, maskInputFn: o.maskInputFn, slimDOM: slimDOMDefaults(o.slimDOMOptions),
      dataURLOptions: o.dataURLOptions || {}, recordCanvas: o.recordCanvas, inlineImages: o.inlineImages,
      keepIframeSrcFn: o.keepIframeSrcFn,
      // a shadow root's content is watched from before it is read
      onSerialize: (n) => { const r = index.shadowRoot(n); if (r && !s.roots.has(r)) { s.roots.add(r); s.watch(r); } }
    });
    return performance.now() < until && scanScrolls(s, until);
  } catch (e) {
    if (e === s) return false;
    dropSlices();
    throw e;
  } finally {
    s.on = s.until = 0;
  }
}

// The full snapshot itself, in place of rrweb's snapshot(): with what was prepared, if anything.
function snapshotPrepared(n, options) {
  const s = slicer;
  if (!s) return snapshot(n, options);
  changed(s, s.observer.takeRecords());
  s.unseen.forEach((v, el) => { const c = s.cache.get(el); if (c && unseen(el, c[0], options) !== v) forget(s, el); });
  scanScrolls(s, Infinity);
  s.scrolled.forEach((el) => {
    const c = s.cache.get(el), a = c && c[0] && c[0].attributes;
    if (!a) return;
    delete a.rr_scrollLeft;
    delete a.rr_scrollTop;
    if (el.scrollLeft) a.rr_scrollLeft = el.scrollLeft;
    if (el.scrollTop) a.rr_scrollTop = el.scrollTop;
  });
  s.on = 1;
  try { return snapshot(n, options); } finally { dropSlices(); }
}
record.prepare = prepareSlice;
record.unprepare = dropSlices;
