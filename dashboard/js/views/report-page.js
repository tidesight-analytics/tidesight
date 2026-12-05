// A report page: one or more dimensions (tabs), the rows' trend over time (the top rows, or those ticked in the
// table), and the full report table. Its state (tab, sort, search, page, second dimension, chart metric) is
// in the URL, so every report can be bookmarked and shared as it is.
import { card, el } from '../charts.js';
import { DETAIL_OF, DIM_LABEL, DRILL_NOUN, drillDim, labelFor, metric, pinnedValue, REPORT_DIMS, SCOPE_METRICS, scopeOf,
  SEARCH_ENGINE_SOURCES } from '../dims.js';
import { icon } from '../dom.js';
import { encodeFilters, hrefFor } from '../state.js';
import { reportTable } from '../table.js';
import { segmented } from '../ui.js';
import { importedNote, trendChart } from '../widgets.js';

// tabs: [{dim, label}]; chart: false for a table alone
export function reportPage(root, ctx, { tabs, chart = true, title, emptyHint, tableSpan = 12 }) {
  const p = ctx.params;
  const dim = tabs.some((t) => t.dim === p.get('dim')) ? p.get('dim') : tabs[0].dim;
  const scope = scopeOf(dim, p.get('dim2'));
  const metrics = SCOPE_METRICS[scope].filter((m) => !['views_per_session', 'avg_value', 'new_visitors'].includes(m));
  let chartMetric = metrics.includes(p.get('metric')) ? p.get('metric') : metrics[0];
  let chartCard = null;
  let plotted = [];
  let explicit = false; // rows ticked by the user (else the top five of the table)
  if (chart) {
    const pick = segmented(metrics.slice(0, 6).map((m) => ({ id: m, label: metric(m).short || metric(m).label })), chartMetric,
      (m) => { chartMetric = m; ctx.patch({ metric: m }); drawChart(); }, { label: 'Metric', small: true });
    chartCard = card({ title: 'Over time', span: 12, actions: [pick], className: 'trend-card' });
    chartCard.body.append(el('div', { class: 'chart-box' }), el('p', { class: 'note chart-note' }));
    root.appendChild(chartCard.root);
  }
  let chartToken = 0;
  const drawChart = async () => {
    if (!chartCard) return;
    const mine = ++chartToken;
    const box = chartCard.body.firstChild;
    const note = chartCard.body.lastChild;
    try {
      const res = await trendChart(box, ctx, { metricKey: chartMetric, plotted, dim, interval: p.get('interval') || undefined, height: 220 });
      if (mine !== chartToken) return;
      const imported = importedNote(res && res.imported);
      note.textContent = (plotted.length
        ? (explicit ? 'The rows you ticked in the table.' : 'The top ' + plotted.length + ' rows of the table: tick rows to choose others.')
        : 'All rows together.') + (imported ? ' ' + imported.textContent : '');
    } catch (e) {
      if (mine === chartToken) box.replaceChildren(el('div', { class: 'empty', text: e.message }));
    }
  };
  const tableCard = card({ title: title || 'Report', span: tableSpan, className: 'report-card',
    tabs: tabs.length > 1 ? tabs.map((t) => ({ key: t.dim, label: t.label || DIM_LABEL[t.dim] })) : null, active: dim,
    onTab: (k) => ctx.go(ctx.view, { dim: k, dim2: null, sort: null, dir: null, q: null, offset: null, metric: null }, true) });
  root.appendChild(tableCard.root);
  const top = (data, st) => (!data || st.dim2 ? [] : data.rows.slice(0, 5).map((r) => ({ key: r.value + '\u0000', value: r.value,
    label: labelFor(dim, r.value, r, ctx.goalNames) })));
  // A row drills down (a channel to its sources, a referrer to its exact URLs…) when this page can show the next
  // dimension; an event opens its own page, a search engine's organic visits its query report.
  const canShow = (d) => (ctx.view === 'report' ? REPORT_DIMS.includes(d) : tabs.some((t) => t.dim === d));
  const drillTo = (d, value) => {
    if (d === 'event') return { title: 'Open the event ' + value + ': its trend and properties', go: () => ctx.go('events', { event: value }) };
    const engine = d === 'source' && organic(ctx.filters) ? engineOf(ctx, value) : null;
    if (engine) return { title: 'See the queries ' + engine.name + ' reports', go: () => ctx.go('seo', { engine: engine.id }) };
    const next = drillDim(d, value, ctx.filters, canShow);
    return next ? { dim: next, label: 'Show the ' + (DRILL_NOUN[next] || DIM_LABEL[next] || next) + ' of' } : null;
  };
  const bar = drillBar(ctx, dim, canShow, tabs);
  if (bar) tableCard.root.insertBefore(bar, tableCard.body);
  const handle = reportTable(tableCard.body, ctx, { drillTo,
    dim, dim2: p.get('dim2') || null, sort: p.get('sort'), dir: p.get('dir') || 'desc', q: p.get('q') || '',
    limit: Number(p.get('rows')) || 25, offset: Number(p.get('offset')) || 0, plot: chart, title: title || null, emptyHint,
    onState: (changes) => ctx.patch(changes),
    onPlot: (rows) => { explicit = rows.length > 0; plotted = explicit ? rows : top(handle.data, handle.state); drawChart(); },
    onData: (data, st) => { if (chart && !explicit) { plotted = top(data, st); drawChart(); } },
  });
  return handle;
}

// Organic search visits carry no keyword: engines keep the searched words to themselves.
const organic = (filters) => pinnedValue(filters, 'channel') === 'Organic Search' || pinnedValue(filters, 'medium') === 'organic';
const ENGINE_NAMES = { google: 'Google', bing: 'Bing' };
function engineOf(ctx, source) {
  const id = Object.keys(SEARCH_ENGINE_SOURCES).find((k) => SEARCH_ENGINE_SOURCES[k] === source);
  return id && ctx.siteInfo && ctx.siteInfo.search && ctx.siteInfo.search[id] ? { id, name: ENGINE_NAMES[id] } : null;
}

// Above a drilled-down table: the way back (each level a link that removes the filters below it), and, for organic
// search, where the search queries are.
function drillBar(ctx, dim, canShow, tabs) {
  const trail = [];
  let cur = dim;
  for (let guard = 0; guard < 6; guard++) {
    const deeper = new Set(trail.map((t) => t.dim));
    const rest = ctx.filters.filter((f) => !deeper.has(f.dim));
    const f = rest.find((x) => x.op === 'is' && x.values.length === 1 && x.dim !== cur && canShow(x.dim)
      && (drillDim(x.dim, x.values[0], rest, canShow) === cur || DETAIL_OF[cur] === x.dim));
    if (!f) break;
    trail.unshift({ dim: f.dim, value: f.values[0] });
    cur = f.dim;
  }
  const notes = [];
  if (organic(ctx.filters)) {
    const linked = Object.keys(ENGINE_NAMES).map((id) => engineOf(ctx, SEARCH_ENGINE_SOURCES[id])).filter(Boolean);
    const links = linked.map((e) => el('a', { class: 'card-link', href: hrefFor('seo', { engine: e.id }) }, el('span', { text: e.name + '’s queries' }), icon('arrow')));
    notes.push(el('span', { class: 'note', text: 'Search engines do not pass the searched words on to sites, so visits carry no keyword. '
      + (linked.length ? 'The engines report their queries themselves (their own figures, not Tidesight’s visits):'
        : 'Google Search Console and Bing Webmaster Tools report them: connect them in the property’s settings (Search engines).') }), ...links);
  }
  if (!trail.length && !notes.length) return null;
  const label = (d) => (tabs.find((t) => t.dim === d) || {}).label || DIM_LABEL[d] || d;
  const bar = el('div', { class: 'drill-bar' });
  if (trail.length) {
    const nav = el('nav', { class: 'crumbs', 'aria-label': 'Drill-down' });
    const back = (i) => {
      const drop = new Set(trail.slice(i).map((t) => t.dim));
      const kept = ctx.filters.filter((f) => !(drop.has(f.dim) && f.op === 'is'));
      return hrefFor(ctx.view, { dim: trail[i].dim, filters: encodeFilters(kept) });
    };
    nav.appendChild(el('a', { class: 'crumb back', href: back(trail.length - 1), 'aria-label': 'Back to ' + label(trail[trail.length - 1].dim) }, icon('left')));
    trail.forEach((t, i) => {
      nav.append(el('a', { class: 'crumb', href: back(i), text: label(t.dim) }), el('span', { class: 'crumb-sep', text: '›' }),
        el('b', { class: 'crumb-value', text: labelFor(t.dim, t.value) }), el('span', { class: 'crumb-sep', text: '›' }));
    });
    nav.appendChild(el('span', { class: 'crumb-here', text: label(dim) }));
    bar.appendChild(nav);
  }
  if (notes.length) bar.appendChild(el('div', { class: 'drill-note' }, ...notes));
  return bar;
}
