// Fills the plugin's panels ([data-tidesight]): the summary on WordPress's dashboard, and one page's statistics, next to a
// post's editor and in the toolbar. Nothing is asked before the page has loaded, and the toolbar's only once it is opened or idle.
(() => {
  'use strict';
  const access = window.tidesightAccess, T = access.text, api = window.tidesightApi(access);
  const num = (n) => new Intl.NumberFormat(access.locale, n >= 1e4 ? { notation: 'compact', maximumFractionDigits: 1 } : {}).format(n || 0);
  const time = (ms) => { const s = Math.round((ms || 0) / 1000); return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); };
  const day = (iso) => new Intl.DateTimeFormat(access.locale, { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(iso + 'T00:00:00Z'));
  const back = (n) => { const d = new Date(access.today + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() - n); return d.toISOString().slice(0, 10); };
  const range = { site: access.site, from: back(29), to: access.today };
  const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; };
  const link = (text, view, filters) => {
    const a = el('a', '', text), q = new URLSearchParams({ site: access.site, period: '30d' });
    if (filters) q.set('filters', JSON.stringify(filters));
    a.href = access.page + '#/' + view + '?' + q;
    return a;
  };
  const tile = (value, label, now, before) => {
    const t = el('div', 'tsp-tile');
    t.append(el('b', '', value), el('span', '', label));
    if (before > 0) {
      const p = Math.round((now - before) / before * 100), c = el('span', p >= 0 ? 'up' : 'down', ' ' + (p >= 0 ? '+' : '−') + Math.abs(p) + '%');
      c.title = c.textContent.trim() + ' ' + T.before;
      t.append(c);
    }
    return t;
  };
  const chart = (days, values, unit) => {
    const box = el('div', 'tsp-chart'), max = Math.max(1, ...values), n = Math.max(1, values.length - 1), NS = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(NS, 'svg'), at = values.map((v, i) => [i / n * 300, 78 - v / max * 72]);
    svg.setAttribute('viewBox', '0 0 300 80');
    svg.setAttribute('preserveAspectRatio', 'none');
    svg.setAttribute('role', 'img');
    svg.setAttribute('aria-label', T.days + ': ' + num(values.reduce((a, b) => a + b, 0)) + ' ' + unit);
    const line = 'M' + at.map((p) => p.map((x) => x.toFixed(1)).join(' ')).join('L');
    for (const [cls, d] of [['area', line + 'L300 80L0 80Z'], ['line', line]]) {
      const p = document.createElementNS(NS, 'path');
      p.setAttribute('class', cls);
      p.setAttribute('d', d);
      svg.append(p);
    }
    const tip = el('div', 'tsp-tip');
    tip.hidden = true;
    box.append(svg, tip);
    box.addEventListener('pointermove', (e) => {
      const r = box.getBoundingClientRect(), i = Math.max(0, Math.min(values.length - 1, Math.round((e.clientX - r.left) / r.width * n)));
      tip.textContent = day(days[i]) + ': ' + num(values[i]) + ' ' + unit;
      tip.hidden = false;
      tip.style.left = Math.max(60, Math.min(r.width - 60, i / n * r.width)) + 'px';
    });
    box.addEventListener('pointerleave', () => { tip.hidden = true; });
    const wrap = el('div'), dates = el('div', 'tsp-dates');
    dates.append(el('span', '', day(days[0])), el('span', '', day(days[days.length - 1])));
    wrap.append(box, dates);
    return wrap;
  };
  const list = (title, unit, rows, metric, view, dim) => {
    const box = el('div'), ol = el('ol'), head = el('h3', '', title);
    head.append(el('span', '', unit));
    box.append(head, ol);
    for (const r of rows) {
      const li = el('li'), a = link(named(r.value), view, [{ dim, op: 'is', values: [r.value] }]);
      a.title = r.value;
      li.append(a, el('b', '', num(r[metric])));
      ol.append(li);
    }
    return box;
  };
  // A page by its title, where WordPress knows it (Posts::titles()).
  const named = (value) => {
    if (value === '(direct)') return T.direct;
    try { return (access.titles || {})[decodeURI(value)] || value; } catch (e) { return value; }
  };
  const all = (text, view, filters) => { const p = el('p', 'tsp-more'); p.append(link(text, view, filters)); return p; };

  const summary = async (root) => {
    const [o, pages, sources, live] = await Promise.all([api.json('overview', { ...range, interval: 'day', compare: 'previous' }),
      api.json('breakdown', { ...range, dim: 'page', limit: 5 }), api.json('breakdown', { ...range, dim: 'source', limit: 5 }), api.json('live', { site: access.site })]);
    const t = o.totals, b = (o.compare && o.compare.totals) || o.previous || {}, tiles = el('div', 'tsp-tiles'), now = el('div', 'tsp-now' + (live.active ? '' : ' none'), num(live.active) + ' ' + T.now);
    const today = el('div', 'tsp-tiles'), daily = o.series.map((x) => x.visitors);
    today.append(tile(num(daily[daily.length - 1]), T.today), tile(num(daily[daily.length - 2]), T.yesterday), now);
    tiles.append(tile(num(t.visitors), T.visitors, t.visitors, b.visitors), tile(num(t.pageviews), T.views, t.pageviews, b.pageviews), tile(time(t.avg_duration), T.time));
    root.append(today, el('h3', 'tsp-period', T.days), tiles);
    if (!t.pageviews) root.append(el('p', '', T.none));
    else {
      const lists = el('div', 'tsp-lists');
      lists.append(list(T.pages, T.views, pages.rows, 'pageviews', 'pages', 'page'), list(T.sources, T.visitors, sources.rows, 'visitors', 'sources', 'source'));
      root.append(chart(o.series.map((x) => x.t || x.day || x.bucket || x.key), o.series.map((x) => x.visitors), T.visitors.toLowerCase()), lists);
    }
    root.append(all(T.all, 'overview'));
  };

  // Browsers write é in an address as %C3%A9, WordPress as %c3%a9: both are the same page.
  const spellings = (path) => [...new Set([path, path.replace(/%[0-9a-f]{2}/gi, (m) => m.toUpperCase()), path.replace(/%[0-9A-F]{2}/g, (m) => m.toLowerCase())])];
  const page = async (root) => {
    const values = spellings(root.dataset.path);
    const [r, s] = await Promise.all([api.json('breakdown', { ...range, dim: 'page', values }), api.json('breakdown_series', { ...range, dim: 'page', values, metric: 'pageviews', interval: 'day' })]);
    const rows = r.rows, sum = (k) => rows.reduce((a, x) => a + (x[k] || 0), 0), views = sum('pageviews'), mean = (k) => (views ? rows.reduce((a, x) => a + (x[k] || 0) * x.pageviews, 0) / views : 0);
    const label = root.dataset.bar && document.getElementById(root.dataset.bar);
    if (label) label.textContent = num(views) + ' ' + T.viewsOf[new Intl.PluralRules(access.locale).select(views) === 'one' ? 0 : 1];
    const tiles = el('div', 'tsp-tiles');
    tiles.append(tile(num(views), T.views), tile(num(sum('visitors')), T.visitors), tile(time(mean('avg_time')), T.reading));
    root.append(el('h3', 'tsp-period', T.days), tiles);
    const series = s.series || [], keys = s.keys || [];
    if (views && keys.length) root.append(chart(keys, keys.map((k, i) => series.reduce((a, x) => a + ((x.values || x.points || x.data || [])[i] || 0), 0)), T.views.toLowerCase()));
    root.append(all(T.page, 'pages', [{ dim: 'page', op: 'is', values }]));
  };

  const fill = (host) => {
    if (host.dataset.done) return;
    host.dataset.done = 1;
    const root = el('div', 'tsp');
    host.append(root);
    const work = host.dataset.tidesight === 'summary' ? summary : page;
    root.dataset.path = host.dataset.path || '';
    if (host.dataset.bar) root.dataset.bar = host.dataset.bar;
    work(root).catch((e) => root.replaceChildren(el('p', '', T.failed + ' ' + e.message)));
  };
  const idle = window.requestIdleCallback || ((f) => setTimeout(f, 300));
  const start = () => document.querySelectorAll('[data-tidesight]').forEach((h) => idle(() => fill(h)));
  window.tidesightPanel = fill; // for assets/editor.js
  if (document.readyState === 'complete') start(); else addEventListener('load', start);
})();
