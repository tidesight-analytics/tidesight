// Disk space: how much each property takes, measured when an admin asks (never by opening a page), and deleting old
// history to get some back. The Storage page (from the Status page) shows every property; a property's settings show its own.
import { send } from '../api.js';
import { card, el, icon, table } from '../charts.js';
import * as fmt from '../fmt.js';
import { hrefFor, state } from '../state.js';
import { confirm, field, poll, segmented, toast } from '../ui.js';

const PARTS = [['visits', 'Visits', 'What was received: page views, clicks, and the requests they came in.'],
  ['reports', 'Reports', 'Its share of the database the reports are read from.'],
  ['replays', 'Replays', 'Session replays.'], ['trails', 'Other recordings', 'Mouse trails and page snapshots.']];
const WHAT = [{ id: 'replays', label: 'Replays', parts: ['replays'], note: 'Visits, reports, heatmaps and mouse trails stay as they are.' },
  { id: 'recordings', label: 'All recordings', parts: ['replays', 'trails'], note: 'Replays, mouse trails and the page snapshots behind heatmaps. Visits and reports stay as they are.' },
  { id: 'all', label: 'Everything', parts: ['replays', 'trails', 'visits', 'reports'], note: 'Visits and their reports too: the property then starts at that day. Figures imported from other tools and search engine figures stay.' }];
const AGES = [['7', 'a week'], ['30', 'a month'], ['91', '3 months'], ['182', '6 months'], ['365', 'a year'], ['', 'a day of your choice']];
const DAY = 86400000;

export function size(bytes) {
  if (bytes < 5e4) return bytes ? 'under 0.1 MB' : '0';
  if (bytes >= 1e9) return fmt.dec(bytes / 1e9, 1) + ' GB';
  return (bytes < 1e8 ? fmt.dec(bytes / 1e6, 1) : fmt.num(bytes / 1e6)) + ' MB';
}
const about = (bytes) => (bytes < 5e4 ? '' : 'about ') + size(bytes);
const utcDay = (ms) => new Date(ms).toISOString().slice(0, 10);

// What a property holds from before a day, in the chosen parts. Sizes are known by month: the month the day is in counts
// for the share of it that is before.
export function older(row, parts, before) {
  let sum = 0;
  for (const [month, m] of Object.entries(row.months || {})) {
    const start = Date.parse(month + '-01T00:00:00Z'), [y, n] = month.split('-').map(Number);
    const end = Math.min(Date.UTC(y, n, 1), Date.now());
    const share = Math.max(0, Math.min(1, (Date.parse(before + 'T00:00:00Z') - start) / Math.max(DAY, end - start)));
    for (const p of parts) sum += m[p] * share;
  }
  return sum;
}

// The Storage page.
export async function render(root, ctx) {
  const c = card({ title: 'Disk space by property', span: 12 });
  const chosen = new Set();
  const clean = card({ title: 'Delete old history', span: 12 });
  const form = pruneForm({ sites: () => [...chosen], none: 'Choose properties in the table above.' });
  const show = (doc) => {
    const rows = doc.properties || [], most = Math.max(1, ...rows.map((r) => r.total));
    for (const id of chosen) if (!rows.some((r) => r.id === id)) chosen.delete(id);
    const holder = el('div');
    const draw = () => {
      table(holder, [
        { key: 'pick', label: '', sortable: false, render: (r) => tick(r.label || 'no property', chosen.has(r.id), !r.id, (on) => { if (on) chosen.add(r.id); else chosen.delete(r.id); all.checked = chosen.size === own.length; form.update(); }) },
        { key: 'label', label: 'Property', render: (r) => (r.configured ? el('a', { href: hrefFor('property', { site: r.id, tab: 'storage' }), text: r.label })
          : el('span', { class: 'note', text: r.id ? r.id + ' (no such property now)' : 'No property named' })) },
        ...PARTS.map(([key, label]) => ({ key, label, num: true, format: size })),
        { key: 'total', label: 'Total', num: true, render: (r) => el('span', { class: 'space-total' }, el('i', { style: { width: Math.round(60 * r.total / most) + 'px' } }), el('b', { text: size(r.total) })) }
      ], rows, { sortKey: 'total', exportName: 'disk-space', empty: 'Nothing is stored yet.' });
    };
    const own = rows.filter((r) => r.id);
    const all = el('input', { type: 'checkbox' });
    all.addEventListener('change', () => { chosen.clear(); if (all.checked) for (const r of own) chosen.add(r.id); draw(); form.update(); });
    draw();
    const s = doc.shared || {};
    const shared = [['Backups', s.backups], ['Location databases', s.locations], ['Imported and search engine figures', s.imports], ['Empty, used again by new data', s.unused]];
    return [rows.length ? el('label', { class: 'switch-row space-all' }, all, el('span', { text: 'Choose every property' })) : null, holder,
      el('p', { class: 'note', text: 'Besides, for all of them together: ' + shared.filter(([, n]) => n).map(([k, n]) => k.toLowerCase() + ' ' + size(n)).join(' · ') + '.' })].filter(Boolean);
  };
  const measured = await measure(c, ctx, form, show);
  clean.body.append(form.root);
  root.append(c.root, clean.root, measured.history);
}

// The Storage tab of a property's settings.
export async function storageTab(root, ctx, p) {
  const c = card({ title: 'Disk space', span: 12 });
  const clean = card({ title: 'Delete old history', span: 12 });
  const form = pruneForm({ sites: () => [p.id], name: p.label });
  const show = (doc) => {
    const row = (doc.properties || []).find((r) => r.id === p.id);
    if (!row) return [el('p', { text: 'Nothing is stored for this property.' })];
    const months = Object.entries(row.months).map(([month, m]) => ({ month, ...m, total: PARTS.reduce((n, [k]) => n + m[k], 0) }));
    const holder = el('div');
    table(holder, [{ key: 'month', label: 'Received in', format: (v) => fmt.month(v + '-01') }, ...PARTS.map(([key, label]) => ({ key, label, num: true, format: size })),
      { key: 'total', label: 'Total', num: true, format: size }], months, { sortKey: 'month' });
    return [el('dl', { class: 'kv space-parts' }, ...PARTS.flatMap(([key, label, note]) => [el('dt', { text: label }), el('dd', {}, el('b', { text: size(row[key]) }), el('span', { class: 'note', text: ' ' + note }))]),
      el('dt', { text: 'Total' }), el('dd', {}, el('b', { text: size(row.total) }))), holder];
  };
  const measured = await measure(c, ctx, form, show, p.id);
  clean.body.append(form.root);
  root.append(c.root, clean.root, measured.history,
    el('p', { class: 'note space-more' }, el('a', { href: hrefFor('space', { site: p.id }), text: 'Every property’s disk space' })));
}

function tick(name, on, disabled, change) {
  const box = el('input', { type: 'checkbox', 'aria-label': 'Choose ' + name, disabled: disabled || null });
  box.checked = on;
  box.addEventListener('change', () => change(box.checked));
  return box;
}

// Shows the last measure in card `c`, with the button that makes a new one: the server measures some seconds at a time,
// as long as the page that asked is open. And the deletions asked for, in a card of their own (`history`).
async function measure(c, ctx, form, show, only) {
  const asked = card({ title: 'Deletions', span: 12 });
  const button = el('button', { type: 'button', class: 'btn small' });
  const when = el('span', { class: 'note' });
  const body = el('div');
  c.body.append(el('div', { class: 'props-bar space-bar' }, when, el('span', { class: 'spacer' }), button), body);
  let waiting = false;
  const prunes = (list) => {
    const mine = (list || []).filter((p) => !only || p.site_id === only);
    waiting = mine.some((p) => !p.finished_at);
    asked.root.hidden = !mine.length;
    asked.body.replaceChildren(el('div'));
    if (mine.length) {
      table(asked.body.firstChild, [
        ...(only ? [] : [{ key: 'site_id', label: 'Property', format: (v) => ((state.sites || []).find((s) => s.id === v) || {}).label || v }]),
        { key: 'what', label: 'What', format: (v) => (WHAT.find((w) => w.id === v) || { label: v }).label },
        { key: 'before', label: 'Before', format: (v) => fmt.dayYear(utcDay(v)) },
        { key: 'requested_by', label: 'Asked for', format: (v, r) => fmt.ago(r.requested_at) + (v ? ' by ' + v : '') },
        { key: 'finished_at', label: 'Result', sortable: false, render: (r) => (r.finished_at
          ? el('span', { text: r.rows ? 'Done: ' + size(r.bytes) + ' deleted' : 'Done: there was nothing that old' })
          : el('span', { class: 'space-wait' }, el('span', { text: r.started_at ? 'Under way: ' + size(r.bytes) + ' deleted so far' : 'Starts within a few minutes' }), stop(r))) }
      ], mine, { sortKey: null, pageSize: 10 });
    }
  };
  const stop = (r) => {
    const b = el('button', { type: 'button', class: 'btn small', text: r.started_at ? 'Stop' : 'Cancel' });
    b.addEventListener('click', async () => {
      b.disabled = true;
      try { prunes((await send('DELETE', 'prune', {}, { id: r.id })).prunes); follow(); } catch (e) { toast(e.message, { kind: 'error' }); b.disabled = false; }
    });
    return b;
  };
  const paint = (doc) => {
    prunes(doc.prunes);
    if (doc.state === 'done') {
      const since = (doc.prunes || []).some((p) => p.rows && (p.finished_at || Date.now()) > doc.measured_at && (!only || p.site_id === only));
      when.textContent = 'Measured ' + fmt.ago(doc.measured_at) + (since ? ', before the last deletion.' : '.');
      button.textContent = 'Measure again';
      body.replaceChildren(...show(doc));
    } else {
      when.textContent = doc.state === 'measuring' ? 'A measure was begun, and not finished.' : 'Not measured yet. It reads every stored visit once, which takes some seconds: recording goes on meanwhile.';
      button.textContent = doc.state === 'measuring' ? 'Go on' : 'Measure';
      body.replaceChildren();
    }
    form.measured(doc.state === 'done' ? doc.properties : null);
  };
  let last = await ctx.rawApi('space');
  button.addEventListener('click', async () => {
    button.disabled = true;
    try {
      let doc = await send('POST', 'space', { restart: last.state === 'done' });
      while (doc.state === 'measuring' && c.root.isConnected) {
        when.textContent = 'Measuring… ' + fmt.pct(doc.progress);
        await new Promise((r) => setTimeout(r, 250)); // the server is left some time for the rest
        doc = await send('POST', 'space', {});
      }
      if (c.root.isConnected) paint(last = doc);
    } catch (e) { toast(e.message, { kind: 'error' }); if (c.root.isConnected) paint(last); }
    button.disabled = false;
  });
  let following = false;
  const follow = () => { // how a deletion goes, while one waits
    if (!waiting || following) return;
    following = true;
    poll(asked.root, 10000, async () => {
      const doc = await ctx.rawApi('space');
      const was = last.state;
      last = doc;
      if (was === doc.state && !button.disabled) paint(doc); else prunes(doc.prunes);
      following = waiting;
      return waiting;
    });
  };
  form.asked = (list) => { paint(last = { ...last, prunes: list }); follow(); };
  paint(last);
  setTimeout(follow, 0); // once the card is in the page
  return { history: asked.root };
}

// What to delete, and from before which day; says what it would free when that was measured.
function pruneForm({ sites, name, none }) {
  let what = WHAT[0], rows = null;
  const note = el('p', { class: 'note' });
  const age = el('select', { class: 'input' }, ...AGES.map(([v, label]) => el('option', { value: v, text: label })));
  age.value = '30';
  const day = el('input', { class: 'input', type: 'date', max: utcDay(Date.now()), value: utcDay(Date.now() - 30 * DAY), 'aria-label': 'Day' });
  day.hidden = true;
  const sum = el('p', { class: 'space-sum', 'aria-live': 'polite' });
  const button = el('button', { type: 'button', class: 'btn danger' }, icon('trash'), el('span', { text: 'Delete…' }));
  const before = () => (age.value ? utcDay(Date.now() - age.value * DAY) : day.value);
  const freed = () => (rows ? rows.filter((r) => sites().includes(r.id)).reduce((n, r) => n + older(r, what.parts, before()), 0) : null);
  const self = {
    update() {
      const n = sites().length, free = freed();
      note.textContent = what.note;
      button.disabled = !n || !before();
      sum.textContent = !n ? none : !before() ? 'Choose a day.' : (name ? '' : fmt.plural(n, 'property', 'properties') + ' · ') + (name ? 'Before ' : 'before ') + fmt.dayYear(before()) +
        (free === null ? '' : free ? ' · ' + about(free) : ' · nothing that old');
    },
    measured(list) { rows = list; self.update(); },
    asked: () => {}
  };
  age.addEventListener('change', () => { day.hidden = !!age.value; self.update(); });
  day.addEventListener('input', () => self.update());
  button.addEventListener('click', async () => {
    const list = sites(), until = before(), free = freed(), kind = what;
    const who = name ? '“' + name + '”' : fmt.plural(list.length, 'property', 'properties');
    const ok = await confirm({ title: 'Delete old history of ' + who + '?', danger: true, confirmLabel: 'Delete', confirmText: kind.id === 'all' ? (name ? list[0] : 'delete') : undefined,
      message: el('div', { class: 'stack' },
        el('p', { text: { replays: 'Session replays', recordings: 'Replays, mouse trails and page snapshots', all: 'Everything' }[kind.id] + ' received before ' + fmt.dayYear(until) + (free ? ', ' + about(free) + ',' : '') + ' will be deleted. ' + kind.note }),
        name ? null : el('p', { class: 'note', text: list.join(', ') }),
        el('p', { class: 'notice warn', text: 'This cannot be undone. It starts with the next scheduled jobs, within a few minutes: until then it can be cancelled.' + (kind.id === 'all' ? ' Backups made before keep the visits until they rotate out.' : '') })) });
    if (!ok) return;
    try {
      const res = await send('POST', 'prunes', { sites: list, what: kind.id, before: until });
      toast('It starts within a few minutes', { kind: 'success' });
      self.asked(res.prunes);
    } catch (e) { toast(e.message, { kind: 'error' }); }
  });
  const kinds = segmented(WHAT, what.id, (id) => { what = WHAT.find((w) => w.id === id); self.update(); }, { label: 'What to delete' });
  kinds.classList.add('space-kinds');
  self.root = el('div', { class: 'form' }, field('Delete', el('div', { class: 'stack' }, kinds, note), null, { wide: true }),
    field('Older than', el('div', { class: 'props-bar' }, age, day), null, { wide: true }), el('div', { class: 'props-bar wide' }, button, sum));
  self.update();
  return self;
}
