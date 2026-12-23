// Runs in the dashboard's frame (dashboard/wordpress.html), before the dashboard: gives it WordPress's way to the API, and
// keeps the address of the page around it in step, so that any report can be bookmarked and opened from a link.
(() => {
  'use strict';
  let outer = null;
  try { outer = parent !== window && parent.tidesightAccess ? parent : null; } catch (e) { /* another website */ }
  const PAGE = 'ts_wp_page' + location.pathname, // a network's websites can share an address
     kept = (() => { try { return localStorage; } catch (e) { return {}; } })();
  if (!outer) { // a link of the dashboard opened in a tab of its own: its place is in wp-admin
    document.documentElement.hidden = true;
    const page = String(kept[PAGE] || '');
    if (parent === window) location.replace((page.startsWith(location.origin + '/') ? page : '../../../../wp-admin/admin.php?page=tidesight') + location.hash);
    return;
  }
  const access = outer.tidesightAccess, api = window.tidesightApi(access);
  try { kept[PAGE] = access.page; } catch (e) { /* the usual place, then */ }
  if (access.policy) { // before the dashboard loads: what recordings sent by visitors may not do
    const policy = document.createElement('meta');
    policy.httpEquiv = 'Content-Security-Policy';
    policy.content = access.policy;
    document.head.prepend(policy);
  }
  window.tidesightHost = {
    name: 'WordPress', site: access.site, tracking: true, settings: access.settings, consent: access.consent, placeless: access.placeless, tools: 'Koko Analytics, Burst Statistics, Independent Analytics and WP Statistics', fetch: api.fetch,
    signedOut: access.text.expired, reload: () => outer.location.reload(),
    signedIn: async () => { do await new Promise((done) => setTimeout(done, 3000)); while (document.visibilityState !== 'visible' || !await api.renew()); },
    work: () => fetch(access.ajax, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'tidesight_tool', do: 'import', _ajax_nonce: access.nonce }) }), // some of an import
    url: (endpoint, query) => (/(^|&)format=|^$/.test(query) || endpoint === 'export' ? api.link(endpoint, query) : api.url(endpoint, query))
  };
  const root = document.documentElement;
  root.classList.add('in-wordpress');
  try { if (!localStorage.getItem('ts_dash_theme')) root.setAttribute('data-theme', 'light'); } catch (e) { root.setAttribute('data-theme', 'light'); } // as wp-admin is
  const tell = () => {
    if (outer.location.hash !== location.hash) outer.history.replaceState(null, '', location.hash || '#');
    outer.document.dispatchEvent(new outer.CustomEvent('tidesight:page'));
  };
  for (const name of ['replaceState', 'pushState']) {
    const real = history[name];
    history[name] = function () { const r = real.apply(this, arguments); tell(); return r; };
  }
  addEventListener('hashchange', tell);
  // Links out of the dashboard leave the frame.
  addEventListener('click', (e) => {
    const a = e.target.closest && e.target.closest('a[href]');
    if (a && !a.target && !a.download && /^https?:/.test(a.href) && a.href.split('#')[0] !== location.href.split('#')[0] && !a.href.includes('action=tidesight')) a.target = '_top';
  }, true);
})();
