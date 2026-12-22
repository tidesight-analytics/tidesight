// The edits of a settings page, from the first change to the save: one owner, one state, one bar (Save, Discard).
// The bar carries the state for anyone who reads the page (data-state): clean, dirty, saving, or failed (the last save did
// not go through: the edits are still there, and Save tries again).
import { el } from './dom.js';
import { toast } from './ui.js';

let shown = null; // the form being edited or saved, if any: that of the page shown

// Whether leaving the page would lose edits. `closing`: the tab itself goes, and would cut a save under way.
export const unsaved = (closing = false) => !!shown && (shown.state === 'dirty' || shown.state === 'failed' || (closing && shown.state === 'saving'));
// The page is left, with or without its edits.
export function forgetEdits() { shown = null; }

const plain = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
// `more` over `base`: tables of switches are merged, anything else is replaced; undefined takes an edit back.
function merge(base, more) {
  const out = { ...base };
  for (const [k, v] of Object.entries(more)) {
    if (v === undefined) delete out[k]; else out[k] = plain(v) && plain(out[k]) ? { ...out[k], ...v } : v;
  }
  return out;
}

// send(changes): writes them, or throws. redraw(): shows the page again as it is now on the server.
export function editForm({ send, redraw, disabled }) {
  let edits = {};
  const problems = {};
  const btn = el('button', { type: 'button', class: 'btn primary', text: 'Save changes' });
  const discard = el('button', { type: 'button', class: 'btn ghost', text: 'Discard' });
  const note = el('span', { class: 'note dirty-note', role: 'status' });
  const form = {
    state: 'clean',
    message: 'Saved', // said after the bar's own Save
    bar: el('div', { class: 'save-bar', hidden: disabled }, note, el('span', { class: 'spacer' }), discard, btn),
    staged: (key) => edits[key],
    // Keep changes for the next save. `problem`: why they cannot be saved as they are, if so.
    edit(changes, problem = '') {
      shown = form;
      edits = merge(edits, changes);
      for (const k of Object.keys(changes)) problems[k] = problem;
      if (form.state !== 'saving') set(Object.keys(edits).length ? 'dirty' : 'clean');
    },
    // Save what was edited, with `more` (what a button of the page adds by itself).
    async save(more = {}, message = form.message) {
      if (form.state === 'saving') return;
      shown = form;
      const sent = edits;
      edits = {}; // what is changed from here on is for the next save
      set('saving');
      try {
        await send(merge(sent, more));
      } catch (e) {
        edits = merge(sent, edits);
        set(Object.keys(edits).length ? 'failed' : 'clean', e.message);
        toast(e.message, { kind: 'error', timeout: 6000 });
        return;
      }
      toast(message + (Object.keys(more).length && Object.keys(sent).length ? '. Your other changes are saved too.' : ''), { kind: 'success' });
      if (Object.keys(edits).length) { set('dirty'); return; }
      set('clean');
      redraw();
    },
  };
  function set(state, reason = '') {
    form.state = state;
    form.bar.dataset.state = state;
    const problem = Object.values(problems).find(Boolean) || '';
    const waiting = state === 'dirty' || state === 'failed';
    btn.disabled = !waiting || !!problem;
    btn.textContent = state === 'saving' ? 'Saving…' : 'Save changes';
    discard.hidden = !waiting;
    note.textContent = !waiting ? '' : problem || (state === 'failed' ? 'Not saved: ' + reason : 'Unsaved changes');
  }
  btn.addEventListener('click', () => form.save());
  discard.addEventListener('click', () => { edits = {}; set('clean'); redraw(); });
  set('clean');
  return form;
}
