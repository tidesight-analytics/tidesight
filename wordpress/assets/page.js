// The Statistics page around the dashboard's frame: the address, and, until the first visit has come, whether visits can
// come at all. The browser is asked rather than the server, because it goes the visitors' way.
(() => {
  'use strict';
  const access = window.tidesightAccess, frame = document.getElementById('tidesight'), box = document.getElementById('tidesight-state');
  if (!frame) return;
  frame.src = frame.dataset.src + (location.hash.startsWith('#/') ? location.hash : '#/overview?site=' + encodeURIComponent(access.site));
  addEventListener('hashchange', () => { // a link of wp-admin, or an address typed: the dashboard goes there
    try { if (location.hash.startsWith('#/') && frame.contentWindow.location.hash !== location.hash) frame.contentWindow.location.hash = location.hash; } catch (e) { /* not loaded yet */ }
  });

  const api = window.tidesightApi(access), text = access.text;
  const show = (message, bad, actions) => {
    box.className = bad ? 'bad' : '';
    const p = document.createElement('p');
    p.textContent = message;
    box.replaceChildren(p, ...actions.map(([label, act]) => {
      const b = document.createElement(typeof act === 'string' ? 'a' : 'button');
      b.className = 'button';
      b.textContent = label;
      if (typeof act === 'string') { b.href = act; b.target = '_blank'; b.rel = 'noopener'; } else { b.type = 'button'; b.addEventListener('click', act); }
      return b;
    }));
    box.hidden = false;
  };
  const tool = (what) => fetch(access.ajax, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'tidesight_tool', do: what, _ajax_nonce: access.nonce }) });
  const works = (to) => fetch(to + 'health', { cache: 'no-store', credentials: 'omit' }).then((r) => r.ok && r.json()).then((d) => !!d, () => false);

  const arrived = async () => { const p = await api.json('property', { site: access.site }); return !!p.last_hit; };
  let timer = 0;
  const check = async () => {
    clearTimeout(timer);
    try { if (await arrived()) { box.hidden = true; return; } } catch (e) { return; } // the frame says what is wrong
    if (access.manage) {
      if (!await works(access.api)) {
        const other = access.home.replace(/^[a-z]+:\/\/[^/]+/i, '') + 'index.php?' + access.name + '=';
        if (access.api !== other && await works(other)) { await tool('route'); access.api = other; } else return show(text.blocked, true, [[text.again, check], [text.health, access.health]]);
      }
      // The home page as a visitor gets it, without this browser's cookies.
      const page = await fetch(access.home, { credentials: 'omit' }).then((r) => r.text(), () => null);
      if (page !== null && !page.includes('tidesightConfig')) return show(text.cached, true, [[text.again, check]]);
    }
    show(text.waiting, false, [[text.open, access.home]]);
    timer = setTimeout(check, 10000);
  };
  setTimeout(check, 1500);
})();
