// Plays a visit's recording: rrweb's player for the page itself, our own controls around it. The recording comes in parts
// (docs/api.md, `replay`): it starts with the first, and the others follow while it plays.
import { el, icon } from './dom.js';
import { loadPlayer, sanitizeEvents } from './player.js';
import { storage } from './state.js';
import { segmented, toggle } from './ui.js';

const SPEEDS = [1, 2, 4, 8];
const IDLE = 4000; // without a sign of the visitor for longer: a pause, which can be skipped
const AHEAD = 180000; // what stays loaded ahead of the picture, once the recording is heavy
const HEAVY = 60e6; // bytes of events; less than that is simply loaded
const wait = (ms) => new Promise((r) => { setTimeout(r, ms); });

export function clock(ms) {
  const s = Math.max(0, Math.floor(ms / 1000)), two = (n) => String(n).padStart(2, '0');
  return (s >= 3600 ? Math.floor(s / 3600) + ':' + two(Math.floor(s / 60) % 60) : Math.floor(s / 60)) + ':' + two(s % 60);
}

// What only a person does: pointer, clicks, scrolling, window size, typing, playing a video, selecting.
const byVisitor = (e) => e.type === 3 && e.data && e.data.source > 0 && e.data.source <= 7 || (e.type === 3 && e.data && e.data.source === 14);

export function loading(text) {
  return el('div', { class: 'rp-loading', role: 'status' }, el('span', { class: 'rp-ring', 'aria-hidden': 'true' }), el('b', { text }),
    el('span', { class: 'rp-loading-more' }));
}

// fetchPart(n): the part that begins with chunk n. onTime(ms): where the picture is. Returns what the page around it needs.
export function replayer({ fetchPart, onTime = () => {}, onStart = () => {}, onEnd = () => {}, onNote = () => {} }) {
  const veil = loading('Loading the recording…');
  const stage = el('div', { class: 'rp-stage' }, veil);
  const bar = el('div', { class: 'rp-bar', hidden: true });
  const root = el('div', { class: 'rp', tabindex: -1 }, stage, bar);

  let player = null, rr = null, start = 0, length = 0; // length: a good guess until all of it is there
  let next = 0, loadedTo = null, bytes = 0, failed = false, gone = false;
  let playing = false, pos = 0, target = null, skip = storage.get('ts_replay_skip') !== '0', slowSince = 0, busy = false;
  let speed = SPEEDS.includes(+storage.get('ts_replay_speed')) ? +storage.get('ts_replay_speed') : 1;
  const acts = []; // when the visitor did something, from the start
  let marks = [];

  // ---- controls ----
  const playBtn = el('button', { type: 'button', class: 'rp-play', 'aria-label': 'Play' }, icon('play'));
  const time = el('span', { class: 'rp-time' });
  const fill = el('span', { class: 'rp-fill' }), loaded = el('span', { class: 'rp-loaded' }), idles = el('span', { class: 'rp-idles' }),
    dots = el('span', { class: 'rp-dots' }), thumb = el('span', { class: 'rp-thumb' }), bubble = el('span', { class: 'rp-bubble', hidden: true });
  const track = el('div', { class: 'rp-track', role: 'slider', tabindex: 0, 'aria-label': 'Position in the recording', 'aria-valuemin': 0 },
    el('span', { class: 'rp-rail' }, loaded, idles, fill), dots, thumb, bubble);
  const speeds = segmented(SPEEDS.map((n) => ({ id: n, label: n + '×' })), speed, (n) => {
    speed = n;
    storage.set('ts_replay_speed', String(n));
    if (rr) rr.setConfig({ speed: n });
  }, { label: 'Speed', small: true });
  const skipper = toggle(skip, (on) => {
    skip = on;
    storage.set('ts_replay_skip', on ? null : '0');
    if (rr) rr.setConfig({ skipInactive: on });
    drawIdles();
  }, { label: 'Skip pauses' });
  const full = el('button', { type: 'button', class: 'icon-btn', 'aria-label': 'Full screen' }, icon('expand'));
  full.hidden = !root.requestFullscreen;
  bar.append(playBtn, time, track, speeds, skipper, full);

  const percent = (ms) => (length ? Math.max(0, Math.min(100, 100 * ms / length)) : 0) + '%';
  const draw = () => {
    const at = Math.min(length, target === null ? pos : target);
    time.textContent = clock(at) + ' / ' + clock(length);
    fill.style.width = thumb.style.left = percent(at);
    loaded.style.width = next === null ? '100%' : percent((loadedTo || start) - start);
    track.setAttribute('aria-valuemax', Math.round(length / 1000));
    track.setAttribute('aria-valuenow', Math.round(at / 1000));
    track.setAttribute('aria-valuetext', clock(at) + ' of ' + clock(length));
    playBtn.replaceChildren(icon(playing ? 'pause' : pos >= length && next === null && length ? 'undo' : 'play'));
    playBtn.setAttribute('aria-label', playing ? 'Pause' : 'Play');
  };
  const drawIdles = () => {
    const end = next === null ? length : (loadedTo || start) - start, out = [];
    let last = 0;
    for (const a of [...acts, end]) {
      if (a - last > IDLE) out.push(el('i', { style: { left: percent(last), width: percent(a - last) } }));
      last = Math.max(last, a);
    }
    idles.replaceChildren(...out);
    idles.classList.toggle('off', !skip);
  };
  const drawDots = () => dots.replaceChildren(...marks.filter((m) => m.strong && m.at <= length).map((m) => el('i', { class: m.type, style: { left: percent(m.at) } })));

  const show = (text, more = '') => {
    veil.hidden = false;
    veil.querySelector('b').textContent = text;
    veil.querySelector('.rp-loading-more').textContent = more;
  };

  // ---- loading ----
  const take = (part) => {
    next = part.next === undefined ? null : part.next;
    loadedTo = part.loaded_to || null;
    bytes += part.bytes || 0;
    if (part.truncated) onNote('Some pieces of this recording are too large to be shown.');
    return sanitizeEvents(part.events || []);
  };
  const measure = (events) => {
    for (const e of events) {
      if (byVisitor(e) || e.type === 4) acts.push(e.timestamp - start);
      if (e.timestamp - start > length) length = e.timestamp - start;
    }
    acts.sort((a, b) => a - b);
  };
  const ask = async () => { // tries again for a while: a server or a connection has its moments
    for (let i = 0; ; i++) {
      try { return await fetchPart(next); } catch (e) {
        if (i >= 3 || gone || (e.status >= 400 && e.status < 500 && e.status !== 429)) throw e;
        await wait(1000 * 2 ** i);
      }
    }
  };
  const ready = () => next === null || (target !== null ? start + target < loadedTo : start + pos + 400 < loadedTo);
  const rest = async () => {
    failed = false;
    try {
      while (next !== null && !gone) {
        if (bytes > HEAVY && ready() && loadedTo - start - pos > AHEAD) { await wait(500); continue; }
        const events = take(await ask());
        if (gone) return;
        for (const e of events) rr.addEvent(e);
        measure(events);
        drawIdles();
        drawDots();
        draw();
        await wait(0); // rrweb takes them in a moment later
        if (ready()) arrived();
      }
    } catch (e) {
      failed = true;
      const again = el('button', { type: 'button', class: 'btn small', text: 'Try again' });
      again.addEventListener('click', () => { onNote(''); rest(); });
      onNote('The rest of the recording could not be loaded.', again);
      if (!veil.hidden) { veil.hidden = true; target = null; playing = false; draw(); }
    }
  };
  // What the picture was waiting for is there.
  const arrived = () => {
    if (!busy) return;
    busy = false;
    const to = target === null ? pos : target;
    target = null;
    go(to);
  };

  // ---- playing ----
  const go = (ms) => {
    pos = Math.max(0, Math.min(length, ms));
    slowSince = 0;
    if (playing) rr.play(pos); else rr.pause(pos);
    veil.hidden = true;
    draw();
    onTime(pos);
  };
  const buffer = () => {
    if (failed) { pause(); return; }
    if (busy) return;
    busy = true;
    if (rr.service.state.matches('playing')) rr.pause();
    show('Loading the next part…');
  };
  const seek = (ms) => {
    if (!rr) return;
    target = ms === Infinity ? ms : Math.max(0, Math.min(length, ms)); // Infinity: the end, wherever it turns out to be
    draw();
    if (!ready()) { buffer(); return; }
    // A long way may take rrweb a moment, during which the page cannot move: said before it starts.
    const far = bytes > 5e6;
    if (far) show('One moment…');
    busy = true;
    setTimeout(arrived, far ? 40 : 0);
  };
  const play = () => {
    if (!rr || playing) return;
    playing = true;
    if (pos >= length - 50 && next === null) pos = 0;
    if (!busy) seek(pos);
    draw();
  };
  const pause = () => {
    if (!playing) return;
    playing = false;
    if (rr.service.state.matches('playing')) rr.pause();
    draw();
  };
  const togglePlay = () => (playing ? pause() : play());
  const finish = () => { // rrweb has come to the last event it has
    if (gone || busy || !playing) return;
    if (next !== null) { pos = Math.min(Math.max(pos, rr.getMetaData().totalTime), length); buffer(); return; }
    playing = false;
    pos = length;
    draw();
    onTime(pos);
    onEnd();
  };
  const tick = () => {
    if (!root.isConnected) { stop(); return; }
    if (!playing || busy || !rr) return;
    pos = Math.min(length, Math.max(0, rr.getCurrentTime()));
    draw();
    onTime(pos);
    if (next !== null && start + pos + 150 >= loadedTo) { buffer(); return; }
    // rrweb skips a pause when it can see its end. When that end came later, with the next part, it does not look again.
    const coming = skip ? acts.find((a) => a > pos) : undefined;
    const slow = coming !== undefined && coming - pos > IDLE && rr.speedService.state.matches('normal');
    if (!slow) slowSince = 0;
    else if (!slowSince) slowSince = Date.now();
    else if (Date.now() - slowSince > 900) seek(coming - 700);
  };
  const beat = setInterval(tick, 100);

  // ---- the track ----
  const at = (x) => { const r = track.getBoundingClientRect(); return length * Math.max(0, Math.min(1, (x - r.left) / (r.width || 1))); };
  const label = (ms) => {
    const near = marks.filter((m) => m.strong && Math.abs(m.at - ms) < length / 90).sort((a, b) => Math.abs(a.at - ms) - Math.abs(b.at - ms))[0];
    bubble.hidden = false;
    bubble.textContent = clock(ms) + (near ? ' · ' + near.text.slice(0, 60) : '');
    const half = bubble.offsetWidth / 2, w = track.clientWidth;
    bubble.style.left = Math.max(half, Math.min(w - half, w * (length ? ms / length : 0))) + 'px';
  };
  let drag = false;
  track.addEventListener('pointerdown', (e) => {
    if (e.button || !rr) return;
    drag = true;
    track.setPointerCapture(e.pointerId);
    fill.style.width = thumb.style.left = percent(at(e.clientX));
    label(at(e.clientX));
  });
  track.addEventListener('pointermove', (e) => {
    label(at(e.clientX));
    if (drag) fill.style.width = thumb.style.left = percent(at(e.clientX));
  });
  track.addEventListener('pointerup', (e) => { if (drag) { drag = false; seek(at(e.clientX)); } if (e.pointerType !== 'mouse') bubble.hidden = true; });
  track.addEventListener('pointercancel', () => { drag = false; bubble.hidden = true; draw(); });
  track.addEventListener('pointerleave', () => { if (!drag) bubble.hidden = true; });
  playBtn.addEventListener('click', togglePlay);
  const fullscreen = () => { if (document.fullscreenElement) document.exitFullscreen(); else if (root.requestFullscreen) root.requestFullscreen().catch(() => {}); };
  full.addEventListener('click', fullscreen);
  stage.addEventListener('click', togglePlay);

  // Keys work anywhere on the page, except where they mean something else.
  const keys = (e) => {
    if (!root.isConnected || !rr || e.ctrlKey || e.metaKey || e.altKey || document.body.classList.contains('modal-open') || document.querySelector('.popover')) return;
    const on = e.target instanceof Element ? e.target : document.body;
    if (on.closest('input:not([type=checkbox]), select, textarea, [contenteditable]')) return;
    const press = on.closest('button, a, input, [role=radio]');
    if (e.key === ' ' && !press) togglePlay();
    else if (e.key === 'ArrowRight' && !on.closest('[role=radiogroup]')) seek((target === null ? pos : target) + (e.shiftKey ? 30000 : 5000));
    else if (e.key === 'ArrowLeft' && !on.closest('[role=radiogroup]')) seek((target === null ? pos : target) - (e.shiftKey ? 30000 : 5000));
    else if (on === track && e.key === 'Home') seek(0);
    else if (on === track && e.key === 'End') seek(Infinity);
    else return;
    e.preventDefault();
    e.stopPropagation(); // the arrows change the period on other pages
  };
  window.addEventListener('keydown', keys, true);

  // ---- size ----
  const fit = () => {
    if (!player) return;
    player.$set({ width: stage.clientWidth, height: stage.clientHeight });
    requestAnimationFrame(() => player.triggerResize());
  };
  const sized = new ResizeObserver(fit);
  sized.observe(stage);

  function stop() {
    if (gone) return;
    gone = true;
    clearInterval(beat);
    sized.disconnect();
    window.removeEventListener('keydown', keys, true);
    try { if (rr && rr.service.state.matches('playing')) rr.pause(); } catch (e) { /* already taken down */ }
  }

  // Resolves once it plays, false when there is nothing to play.
  async function open(given) {
    const library = loadPlayer();
    library.catch(() => {});
    const events = [];
    let first = null;
    // rrweb needs the whole page (a full snapshot) and one event more.
    while (next !== null && !gone && !(events.length > 1 && events.some((e) => e.type === 2))) {
      const part = first ? await ask() : given || await ask();
      first = first || part;
      events.push(...take(part));
    }
    if (events.length < 2) { stop(); return false; }
    start = events.reduce((m, e) => Math.min(m, e.timestamp), Infinity);
    length = Math.max(0, (first.last_chunk_at || 0) - start);
    measure(events);
    const Player = await library;
    if (gone || !root.isConnected) return true;
    const box = el('div', { class: 'rp-page' });
    stage.prepend(box);
    player = new Player({ target: box, props: { events, width: stage.clientWidth, height: stage.clientHeight, autoPlay: false, showController: false, maxScale: 0,
      skipInactive: skip, inactivePeriodThreshold: IDLE, speed, speedOption: SPEEDS, showWarning: false } });
    rr = player.getReplayer();
    rr.on('finish', finish);
    bar.hidden = false;
    drawIdles();
    drawDots();
    onStart(start);
    await wait(30); // rrweb puts the page up
    playing = true;
    busy = true;
    arrived();
    rest();
    return true;
  }

  return { root, open, seek, play, pause, fullscreen, stop, setMarks(list) { marks = list; drawDots(); } };
}
