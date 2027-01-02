// Session replays: recorded visits (sampled), and the player with what happened beside it. Inputs are masked at recording time.
import { card, el, icon, table } from '../charts.js';
import { hint } from '../dom.js';
import * as fmt from '../fmt.js';
import { clock, loading, replayer } from '../replay.js';
import { hrefFor, storage } from '../state.js';
import { segmented } from '../ui.js';
import { labelFor, recordedNote } from '../widgets.js';
import { describe } from './session.js';

export const attachFirst = true;

// The recordings as last listed, for "previous" and "next" beside the player; those already watched, in this browser.
let listed = { site: null, keys: [] };
const SHOW = [{ id: 'all', label: 'All' }, { id: 'new', label: 'Not watched' }, { id: 'trouble', label: 'With problems' }];
let shown = 'all';
const seenKey = (site) => 'ts_replays_seen:' + site;
const seen = (site) => { const v = storage.json(seenKey(site), []); return Array.isArray(v) ? v : []; };

export async function render(root, ctx) {
  const session = ctx.params.get('session');
  if (session) return renderPlayer(root, ctx, session);
  const c = card({ title: 'Recorded visits', span: 12 });
  const wait = loading('Loading the recordings…');
  c.body.appendChild(wait);
  root.appendChild(c.root);
  const res = await ctx.api('replays', { limit: 200 });
  const watched = new Set(seen(ctx.site));
  const list = el('div');
  const draw = () => {
    const rows = res.rows.filter((r) => shown === 'all' || (shown === 'new' ? !watched.has(r.session_key) : r.errors || r.rage_clicks));
    listed = { site: ctx.site, keys: rows.map((r) => r.session_key) };
    table(list, [
      { key: 'started_at', label: 'Started', render: (r) => el('span', { class: watched.has(r.session_key) ? 'rp-seen' : 'rp-new' }, fmt.when(r.started_at)) },
      { key: 'entry_path', label: 'Landing page', trunc: true },
      { key: 'pageviews', label: 'Pages', num: true },
      { key: 'duration_ms', label: 'Duration', num: true, format: fmt.duration },
      { key: 'country', label: 'Location', render: (r) => fmt.flag(r.country) + ' ' + [r.city, labelFor('country', r.country)].filter(Boolean).join(', ') },
      { key: 'device_type', label: 'Device', render: (r) => [labelFor('device', r.device_type), r.browser].filter(Boolean).join(' · ') },
      { key: 'signals', label: '', sortable: false, render: (r) => el('span', {}, ...[
        watched.has(r.session_key) ? el('span', { class: 'badge', text: 'Watched' }) : null,
        r.errors ? el('span', { class: 'badge', text: fmt.plural(r.errors, 'error') }) : null,
        r.rage_clicks ? el('span', { class: 'badge', text: fmt.plural(r.rage_clicks, 'rage click') }) : null].filter(Boolean)) },
    ], rows, { sortKey: null, exportName: ctx.site + '-recordings-' + ctx.from + '_' + ctx.to, onRowClick: (r) => ctx.go('replays', { session: r.session_key }),
      empty: res.rows.length ? 'None of the recordings of this period.' : 'No recorded visits in this period.' });
  };
  draw();
  wait.remove();
  if (res.rows.length) c.tools.prepend(segmented(SHOW, shown, (v) => { shown = v; draw(); }, { label: 'Recordings to list', small: true }));
  c.body.appendChild(list);
  if (!res.rows.length && !ctx.params.get('q')) await whyNone(c.body, ctx);
}

// Recording may be off, or nobody can be recorded: said where people look for the recordings.
async function whyNone(body, ctx) {
  const p = await ctx.rawApi('property', { site: ctx.site }).catch(() => null);
  if (!p) return;
  const to = (tab, text) => (p.can_edit ? el('a', { href: hrefFor('property', { tab }), text }) : text);
  if (!p.features.replay) body.append(el('p', { class: 'note' }, 'Session replay is off. It is switched on in ', to('collection', 'Settings, Data collection'), '.'));
  else if (p.privacy.cookieless) body.append(el('p', { class: 'note' }, recordedNote(p.id, p.can_edit)));
}

// What is worth a mark on the track, and what is only listed beside the player.
const STRONG = new Set(['pageview', 'event', 'error', 'rage', 'dead', 'form']);
const LISTED = { pageview: 'Page', event: 'Event', click: 'Click', rage: 'Rage click', dead: 'Dead click', error: 'Error', form: 'Form', search: 'Search', identify: 'Visitor' };
// Going from one field of a form to the next says little here.
const worth = (h) => !h.dup && LISTED[h.type] && !(h.type === 'form' && h.data && /^(focus|blur|change)$/.test(h.data.a));
// The sentence of the visit's timeline, without the kind it is listed under.
const said = (h) => describe(h).replace(/^(rage click|dead click on|form|error:|identified as|searched) ?/, '');

async function renderPlayer(root, ctx, key) {
  const c = card({ title: 'Replay', span: 9, className: 'rp-card' });
  const side = card({ title: 'Visit', span: 3, className: 'rp-side' });
  root.append(c.root, side.root);
  const note = el('p', { class: 'note', hidden: true });
  const step = (by, name, sign) => {
    const at = listed.site === ctx.site ? listed.keys.indexOf(key) : -1, to = at < 0 ? null : listed.keys[at + by];
    const b = el('button', { type: 'button', class: 'icon-btn', disabled: !to, 'aria-label': name }, icon(sign));
    if (to) b.addEventListener('click', () => ctx.go('replays', { session: to }));
    return hint(b, name);
  };
  const nav = el('div', { class: 'rp-nav' }, el('a', { href: '#/replays?' + new URLSearchParams({ site: ctx.site }), text: '← All recordings' }));
  c.tools.append(nav);
  const steps = () => nav.append(step(-1, 'Previous recording', 'left'), step(1, 'Next recording', 'right'));
  if (listed.site === ctx.site && listed.keys.includes(key)) steps();
  else ctx.api('replays', { limit: 200 }).then((r) => { listed = { site: ctx.site, keys: r.rows.map((x) => x.session_key) }; if (listed.keys.includes(key)) steps(); }).catch(() => {});

  const facts = el('div'), list = el('ol', { class: 'timeline rp-list' });
  side.body.append(facts, list);
  let rows = [], now = null;
  const follow = (ms) => { // the line of what happens now
    let on = null;
    for (const r of rows) { if (r.at > ms + 250) break; on = r; }
    if (on === now) return;
    if (now) now.line.removeAttribute('aria-current');
    now = on;
    if (!on) return;
    on.line.setAttribute('aria-current', 'true');
    if (!list.matches(':hover') && !list.contains(document.activeElement)) list.scrollTop = on.line.offsetTop - list.clientHeight / 2;
  };
  const view = replayer({
    fetchPart: (n) => ctx.rawApi('replay', { site: ctx.site, session: key, chunk: n }), onTime: follow,
    onStart: () => storage.set(seenKey(ctx.site), JSON.stringify([key, ...seen(ctx.site).filter((k) => k !== key)].slice(0, 500))),
    onNote: (text, button) => { note.hidden = !text; note.replaceChildren(text, ...(button ? [' ', button] : [])); },
  });
  c.body.append(view.root, note);

  const visit = ctx.rawApi('session', { site: ctx.site, key }).then((sess) => {
    const s = sess.session, dl = el('dl', { class: 'kv' });
    for (const [k, v] of [['Started', fmt.when(s.started_at)], ['Duration', fmt.duration(s.duration_ms)], ['Pages', s.pageviews],
      ['Landing', s.entry_path], ['Source', s.channel], ['Location', [s.city, labelFor('country', s.country)].filter(Boolean).join(', ')],
      ['Device', [labelFor('device', s.device_type), s.browser, s.os].filter(Boolean).join(' · ')]]) {
      if (v === null || v === undefined || v === '') continue;
      dl.append(el('dt', { text: k }), el('dd', { text: String(v) }));
    }
    facts.append(dl, el('p', {}, el('a', { href: '#/session?' + new URLSearchParams({ site: ctx.site, key }), text: 'Open the visit timeline' })));
    return sess.timeline || [];
  }).catch((e) => { facts.append(el('p', { class: 'note', text: 'The details of this visit could not be loaded: ' + e.message })); return []; });

  const first = await ctx.rawApi('replay', { site: ctx.site, session: key, chunk: 0 }).catch((e) => { view.stop(); throw e; });
  const opening = view.open(first);
  // Times as the visitor's own clock told them, like the recording's.
  visit.then((hits) => {
    rows = hits.filter(worth).map((h) => {
      const ms = ((h.data && +h.data.ts) || h.ts) - first.started_at, at = Math.max(0, ms), text = said(h);
      const line = el('li', { class: h.type }, el('button', { type: 'button', onclick: () => view.seek(Math.max(0, at - 1000)) },
        el('span', { class: 't', text: clock(at) }), el('span', { class: 'k' }), el('span', {}, el('b', { text: LISTED[h.type] + ' ' }), text)));
      return { at, line, type: h.type, text: LISTED[h.type] + (text ? ': ' + text : ''), strong: STRONG.has(h.type) };
    }).sort((a, b) => a.at - b.at);
    if (!rows.length) return;
    list.before(el('h3', { class: 'rp-list-title', text: 'What happened' }));
    list.append(...rows.map((r) => r.line));
    view.setMarks(rows);
  });
  if (!await opening) { c.body.replaceChildren(el('div', { class: 'empty', text: 'No replay data for this visit.' })); return; }
  c.body.append(el('p', { class: 'note', text: 'Passwords are never recorded, and what visitors type is masked unless configured otherwise. Keys: Space plays and pauses, ← and → go 5 seconds back and forward.' }));
}
