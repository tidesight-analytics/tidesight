// Status: updates (admins), the website folder's check, storage, enrichment progress and flagged traffic.
import { HOST, send } from '../api.js';
import { card, el, icon, table } from '../charts.js';
import * as fmt from '../fmt.js';
import { hrefFor, state } from '../state.js';
import { confirm, poll, redraw, redrawAfter, toast, toggle } from '../ui.js';

export async function render(root, ctx) {
  let again = false; // the page is shown: from now on a failure must not take a card away
  const draw = (into) => content(into, ctx, again, () => redrawAfter(root, draw), () => redraw(root, draw));
  await draw(root);
  again = true;
}

// `refresh` draws the page again after a change; `retry` does it too, but fails when the server does not answer.
async function content(root, ctx, again, refresh, retry) {
  const st = await ctx.rawApi('status', {});
  const files = card({ title: 'Storage', span: 6 });
  table(files.body, [{ key: 'name', label: 'Database' }, { key: 'mb', label: 'Size', num: true, format: (v) => v + ' MB' }],
    Object.entries(st.files || {}).map(([name, mb]) => ({ name, mb })), { sortKey: null, empty: 'No database files yet.' });
  if (state.me && state.me.admin) files.body.appendChild(el('p', {}, el('a', { class: 'btn small', href: hrefFor('space', {}) }, icon('chart'), el('span', { text: 'By property, and delete old history' }))));
  const runs = st.state && st.state.runtime;
  files.body.appendChild(el('p', { class: 'note', text: 'Storage mode: ' + st.storage_mode + ' · Tidesight ' + st.version + (runs ? ' · ' + runs.name + ' ' + runs.version : '') }));
  if (runs && runs.state === 'new') {
    files.body.appendChild(el('p', { class: 'note', text: runs.name + ' ' + runs.version + ' is newer than any this version of Tidesight was tried with (' + runs.tested +
      '). New versions rarely break anything: if something looks wrong, install the latest Tidesight.' }));
  }
  const enrich = card({ title: 'Enrichment', span: 6 });
  const dl = el('dl', { class: 'kv' });
  const e = st.enrich || {};
  for (const [k, v] of [['Last run', e.updated_at ? fmt.when(e.updated_at) + ' (' + fmt.ago(e.updated_at) + ')' : 'never'],
    ['Last processed hit', e.last_id], ['Last hit received', st.last_hit ? fmt.when(st.last_hit) : '—'], ['Version', e.version]]) {
    dl.append(el('dt', { text: k }), el('dd', { class: k === 'Version' ? 'mono' : '', text: v === undefined || v === null ? '—' : String(v) }));
  }
  const d = (st.state && st.state.derived) || {};
  if (d.state === 'rebuilding') {
    dl.append(el('dt', { text: 'Recomputing' }), el('dd', { text: fmt.num(d.done) + ' of ' + fmt.num(d.total) + ' hits' + (d.updated_at ? ' (' + fmt.ago(d.updated_at) + ')' : '') }));
  }
  enrich.body.appendChild(dl);
  if (st.disk_free_mb !== null && st.disk_free_mb !== undefined) {
    const low = st.min_free_disk_mb > 0 && st.disk_free_mb < st.min_free_disk_mb;
    files.body.appendChild(el('p', { class: 'note', text: 'Free disk space: ' + fmt.num(st.disk_free_mb) + ' MB' +
      (st.min_free_disk_mb > 0 ? (low ? ' · below ' : ' · writes stop below ') + fmt.num(st.min_free_disk_mb) + ' MB' : '') +
      (low ? ': new data is being refused (503) until space is freed.' : '') }));
  }
  const flagged = card({ title: 'Flagged requests · last 24 hours', span: 12 });
  table(flagged.body, [{ key: 'status', label: 'Status' }, { key: 'n', label: 'Requests', num: true, format: fmt.num }],
    Object.entries(st.flagged_today || {}).map(([status, n]) => ({ status, n })), { sortKey: 'n', empty: 'Nothing flagged: every request matched a configured site and origin.' });
  flagged.body.appendChild(el('p', { class: 'note', text: 'Flagged requests (unknown site, wrong origin, malformed…) are stored but kept out of reports.' }));
  const LABELS = {
    hits: 'Hits stored', rate_limited: 'Refused: a client over its allowance', chunk_rate_limited: 'Refused: recording uploads over a client’s allowance',
    flagged_limited: 'Refused: flagged traffic over its allowance', over_quota: 'Refused: the site’s daily quota is used up',
    chunk_too_large: 'Refused: recording chunk too large', dropped_dnt: 'Not tracked: Do Not Track', dropped_gpc: 'Not tracked: Global Privacy Control'
  };
  const counters = card({ title: 'Limits and counters · today (UTC)', span: 12 });
  table(counters.body, [
    { key: 'site', label: 'Site', format: (v) => v || '(unknown or none)' },
    { key: 'name', label: 'Counter', format: (v) => LABELS[v] || v },
    { key: 'n', label: 'Count', num: true, format: fmt.num }
  ], st.counters_today || [], { sortKey: 'n', exportName: 'counters-today', empty: 'Nothing counted today.' });
  counters.body.appendChild(el('p', { class: 'note', text: 'Refused requests are counted, not stored' + (HOST ? '.' : ': see "Limits and abuse protection" in docs/configuration.md.') }));
  const cron = st.state && st.state.cron;
  if (cron && !(cron.state === 'never' && state.me && state.me.demo)) root.append(jobsCard(cron).root);
  root.append(files.root, enrich.root, flagged.root, counters.root);
  if (st.web_check && !(HOST && st.web_check.skipped)) root.insertBefore( // the host checks it its own way
    webCheckCard(st.web_check).root, root.firstChild);
  if (state.me && state.me.admin && state.me.auth !== 'none') {
    let up = null;
    try { up = await ctx.rawApi('update'); } catch (e) { if (again && e.status !== 403 && e.status !== 404) throw e; /* else not available: no card */ }
    if (up) root.insertBefore(updateCard(up, refresh, retry, () => ctx.rawApi('update')).root, root.firstChild);
  }
}

// The scheduled jobs (jobs.py cron): how the last run went, and each of its jobs. The names are those of the command's
// output; the last ones are housekeeping, listed when they fail.
const JOBS = {
  load_spool: 'Visits kept in files', enrich: 'Reports', purged: 'Data of deleted properties', pruned: 'Deleting old history', web_check: 'Website folder check',
  search_engines: 'Search engine figures', history: 'History imports', geo_update: 'Location databases',
  update_available: 'New version check', update: 'Installing updates', resolved_config: 'Configuration for other connectors',
  update_settled: 'Permissions of the updated code'
};
const HOUSEKEEPING = ['resolved_config', 'update_settled'];
const RESULTS = { ok: ['check', 'Went well'], failed: ['alert', 'Failed'], skipped: ['info', 'Left to a run already under way'] };

function jobsCard(cron) {
  const c = card({ title: 'Scheduled jobs', span: 12 });
  const say = (cls, iconName, text) => c.body.appendChild(el('div', { class: 'notice' + cls }, icon(iconName), el('span', { text })));
  const label = (name) => JOBS[name] || name;
  const steps = Object.entries(cron.steps || {}).map(([name, s]) => ({ name, ...s }));
  const failed = steps.filter((s) => s.state === 'failed');
  const last = cron.finished_at ? 'The last run ended ' + fmt.ago(cron.finished_at) + '.' : '';
  const visits = cron.started_by === 'visits'; // no cron line to check
  if (cron.state === 'never') {
    if (visits) say('', 'info', 'Nothing to report yet: these jobs run after a visit to the website, and while this dashboard is open.');
    else say(' warn', 'alert', 'No run recorded yet. Reports are updated by a scheduled job: check that the cron line of the installation guide is in place (jobs.py cron, every few minutes).');
    return c;
  }
  if (cron.state === 'interrupted') {
    say(' warn', 'alert', 'Runs start and none ends: the last one started ' + fmt.ago(cron.started_at) + '. ' + (last || 'None has ended yet.') +
      ' The host may be stopping them, or the computer was turned off during one.');
  } else if (cron.state === 'stopped') {
    say(' warn', 'alert', 'The last run started ' + fmt.ago(cron.started_at) + '. They should run every few minutes: check the cron line of the installation guide.');
  } else if (!failed.length) {
    say('', 'check', cron.state === 'running' ? 'A run is under way. ' + last : 'Every job went well. ' + last);
  }
  for (const s of failed) {
    say(' warn', 'alert', label(s.name) + ': failing ' + (s.since && s.since < s.at ? 'since ' + fmt.when(s.since) : fmt.ago(s.at)) + (s.error ? '. ' + s.error.charAt(0).toUpperCase() + s.error.slice(1) : '. An admin sees the reason here.'));
  }
  const names = Object.keys(JOBS);
  const place = (s) => (names.includes(s.name) ? names.indexOf(s.name) : names.length);
  const own = HOST ? [...HOUSEKEEPING, 'web_check', 'update', 'update_available'] : HOUSEKEEPING; // the host does those itself
  const rows = steps.filter((s) => s.state === 'failed' || !own.includes(s.name)).sort((a, b) => place(a) - place(b));
  table(c.body.appendChild(el('div')), [
    { key: 'name', label: 'Job', format: label },
    { key: 'state', label: 'Last time', render: (r) => { const [i, text] = RESULTS[r.state] || ['info', r.state]; return el('span', { class: 'job-state ' + r.state }, icon(i), text); } },
    { key: 'at', label: 'When', format: (v) => fmt.ago(v) },
    { key: 'seconds', label: 'Took', num: true, format: (v) => (v < 1 ? 'under 1 s' : Math.round(v) + ' s') }
  ], rows, { sortKey: null });
  return c;
}

// Whether an update seen under way has come to something the card should show. Once installed, the server still has to
// start the new version.
function settled(now, up) {
  if (!now || now.state === up.state) return false;
  const last = now.last_update;
  const done = !now.request && last && last.to === up.request.version && last.at >= up.request.requested_at && !last.error;
  return !done || now.current === up.request.version;
}

// "Check now": asks GitHub for the latest release at once, instead of waiting for the daily check.
function checkNow(refresh) {
  const b = el('button', { type: 'button', class: 'btn small', text: 'Check now' });
  b.addEventListener('click', async () => {
    b.disabled = true;
    b.textContent = 'Checking…';
    try { await send('POST', 'update_check'); refresh(); } catch (e) { toast(e.message, { kind: 'error' }); b.disabled = false; b.textContent = 'Check now'; }
  });
  return b;
}

// Updates: the latest release (looked for once a day by jobs.py cron), and installing it in place: by itself after a
// while (`automatic`: updates.py, plan()), or when an admin asks. The install runs in a process of its own, started when an
// admin asks (else by a scheduled job run), never in the web request; the previous code is kept for a rollback.
function updateCard(up, refresh, retry, fetchState) {
  const c = card({ title: 'Updates', span: 12 });
  // A notice: its text, then its buttons, apart on the right.
  const say = (cls, iconName, ...parts) => {
    const buttons = parts.filter((p) => p instanceof HTMLButtonElement);
    const text = parts.filter((p) => !(p instanceof HTMLButtonElement));
    return c.body.appendChild(el('div', { class: 'notice' + cls + (buttons.length ? ' has-actions' : '') }, icon(iconName),
      el('span', {}, ...text), buttons.length ? el('div', { class: 'notice-actions' }, ...buttons) : null));
  };
  const releases = up.repository ? el('a', { href: up.repository + '/releases', rel: 'noopener', text: 'the releases' }) : 'the releases';
  if (state.version && up.current !== state.version) {  // the server changed version since this page was loaded
    const reload = el('button', { type: 'button', class: 'btn primary small', text: 'Reload' });
    reload.addEventListener('click', () => location.reload());
    say('', 'check', 'The server now runs Tidesight ' + up.current + ': reload the page to use it.', reload);
  }
  const button = (text, act, primary = false) => {
    const b = el('button', { type: 'button', class: 'btn small' + (primary ? ' primary' : ''), text });
    b.addEventListener('click', async () => { b.disabled = true; try { await act(); refresh(); } catch (e) { toast(e.message, { kind: 'error' }); b.disabled = false; } });
    return b;
  };
  const last = up.last_update, req = up.request;
  if (up.state === 'failed') say(' warn', 'alert', 'The update to ' + last.to + ' failed (' + fmt.ago(last.at) + '): ' + last.error + (last.stuck ? '. This is tried again every few minutes.' : '. Nothing was changed.'));
  else if (up.state === 'rolled_back') say('', 'info', 'Rolled back from ' + last.from + ' to ' + last.to + ' ' + fmt.ago(last.at) + '.');
  else if (!req && last && last.to === up.current && !last.error && !last.rollback) {
    say('', 'check', 'Updated from ' + last.from + ' to ' + last.to + ' ' + fmt.ago(last.at) + (last.requested_by ? ' (asked for by ' + last.requested_by + ')' : last.automatic ? ' (by itself)' : '') + '.');
    for (const text of last.to_do || []) say(' warn', 'alert', 'To do by hand: ' + text + '.');
  }
  if (up.state === 'interrupted') {
    say(' warn', 'alert', 'The installation of Tidesight ' + req.version + ' was stopped before its end (started ' + fmt.ago(req.started_at) + '). The version you run was not changed.',
      button('Withdraw', () => send('DELETE', 'update')), button('Try again', () => send('POST', 'update', { version: req.version }), true));
  } else if (up.state === 'installed' && req) {
    say('', 'check', 'Tidesight ' + req.version + ' is installed.');
  } else if (up.state === 'installing' || up.state === 'requested') {
    if (up.state === 'installing') say('', 'info', 'Installing Tidesight ' + req.version + ' (started ' + fmt.ago(req.started_at) + '). Recording goes on meanwhile.');
    else {
      say('', 'info', 'Tidesight ' + req.version + ' is about to be installed' + (req.requested_by ? ', as ' + req.requested_by + ' asked' : '') +
        ' (if it does not start, the next scheduled job run installs it, within a few minutes).', button('Cancel', () => send('DELETE', 'update')));
    }
    // Look again while it waits or installs, as long as this card is shown, and show how it went.
    // The server may be switching to the new code: a call that fails is made again.
    poll(c.root, 4000, async () => { if (settled(await fetchState(), up)) await retry(); });
  } else if (up.available) {
    const auto = up.automatic || {};
    const notes = up.release_url ? el('a', { href: up.release_url, rel: 'noopener', text: 'What is new' }) : null;
    const go = up.managed_by ? null : el('button', { type: 'button', class: 'btn primary small', text: 'Update to ' + up.latest, disabled: up.git || null });
    if (go) go.addEventListener('click', async () => {
      const ok = await confirm({ title: 'Update Tidesight to ' + up.latest + '?', confirmLabel: 'Update',
        message: 'Tidesight downloads ' + up.latest + ' from GitHub now, checks it and puts it in place of ' + up.current +
          ', which is kept for a rollback (' + up.rollback + '). Recording goes on meanwhile; this page says when it is done.' });
      if (!ok) return;
      try { await send('POST', 'update', { version: up.latest }); refresh(); } catch (e) { toast(e.message, { kind: 'error' }); }
    });
    const waits = { major: 'Its first number is new: read what changes, then install it.', failed: 'It is not tried again by itself.', rolled_back: 'It does not install itself again: a later one will.' }[auto.why];
    say(auto.at ? '' : ' warn', 'info', 'Tidesight ' + up.latest + ' is available: you run ' + up.current + '. ', notes, notes ? '. ' : '',
      auto.at ? 'It installs itself ' + (auto.at > Date.now() ? 'after ' + fmt.when(auto.at) : 'with the next scheduled jobs') + '.' : waits || null,
      up.git ? el('span', { class: 'note', text: ' This installation is a git checkout: update it with git pull.' }) : null,
      up.managed_by ? el('span', { class: 'note', text: ' ' + up.managed_by + ' installs it: ' + (up.managed_by === 'Docker' ? 'pull the new image and start the container again.' : 'update it there.') }) : null, go);
  } else if (up.managed_by && !up.latest) {
    say('', 'info', 'Tidesight ' + up.current + '. ' + up.managed_by + ' installs its new versions' +
      (up.managed_by === 'WordPress' ? ': by itself if you choose “Enable auto-updates” for Tidesight on its Plugins page.' : '.'));
  } else if (up.latest) {
    say('', 'check', 'Tidesight ' + up.current + ' is the latest release (checked ' + fmt.ago(up.checked_at) + ').', checkNow(refresh));
  } else {
    say('', 'info', 'Tidesight ' + up.current + '. ' + (up.error ? up.error.charAt(0).toUpperCase() + up.error.slice(1) + '. ' : 'Not checked yet. '),
      'New versions are looked for once a day, among ', releases, '.', checkNow(refresh));
  }
  if (up.automatic && !up.managed_by && !up.git) c.body.append(automatic(up.automatic, refresh));
  return c;
}

// The switch: whether new versions install themselves.
function automatic(auto, refresh) {
  const box = toggle(auto.on, async (on) => {
    try { await send('PUT', 'update', { automatic: on }); toast(on ? 'New versions install themselves.' : 'New versions wait for an admin.'); refresh(); }
    catch (e) { box.querySelector('input').checked = !on; toast(e.message, { kind: 'error' }); }
  }, { label: 'Install new versions automatically', disabled: auto.fixed });
  return el('div', { class: 'auto-update' }, box, el('p', { class: 'note', text: auto.fixed ? 'The configuration file says no: [server] auto_update.'
    : 'Two days after they come out, if this server can run them. The version before comes back if the website does not answer afterwards. A new first number (2.0 after 1.9) always waits for you.' }));
}

// Tidesight's files inside the website's folder: what the last outside check found (jobs.py cron, every 10 minutes).
function webCheckCard(w) {
  const c = card({ title: 'Website folder', span: 12 });
  const say = (cls, iconName, text) => c.body.appendChild(el('div', { class: 'notice' + cls }, icon(iconName), el('span', { text })));
  if (w.exposed) {
    say(' warn', 'alert', 'Tidesight\'s files could be downloaded from ' + (w.url || 'the website') + ': it refuses to record or show anything until they cannot. Check the .htaccess of its folder (docs/deploy-dreamhost.md); the next check (within 10 minutes) clears this by itself.');
  } else if (w.unverified) {
    say(' warn', 'info', 'Not verified' + (w.verified_at ? ' since ' + fmt.when(w.verified_at) : ' yet') + ': ' + w.unverified);
  } else if (w.skipped) {
    say('', 'info', w.skipped);
  } else {
    say('', 'check', 'Checked ' + fmt.ago(w.checked_at) + ' from the outside: the files of Tidesight\'s folders cannot be downloaded.');
  }
  for (const text of w.warnings || []) say(' warn', 'alert', text);
  if (w.checked) {
    table(c.body.appendChild(el('div')), [{ key: 'what', label: 'Folder' }, { key: 'url', label: 'Asked at' },
      { key: 'status', label: 'Answer', num: true }], w.checked, { sortKey: null });
  }
  return c;
}
