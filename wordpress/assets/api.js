// Reaches Tidesight's API through WordPress (Page::api() in includes/Page.php): the question and the body in base64 and the
// status in a header, because firewalls and servers in front of a website meddle with anything else.
window.tidesightApi = (access) => {
  'use strict';
  const pack = (text) => {
    const bytes = new TextEncoder().encode(text);
    let s = '';
    for (let i = 0; i < bytes.length; i += 8192) s += String.fromCharCode.apply(null, bytes.subarray(i, i + 8192));
    return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  };
  const url = (endpoint, query, more) => access.ajax + '?action=tidesight&r=' + pack(endpoint + (query ? '?' + query : '')) + (more || '');
  let renewing = null;
  const renew = () => (renewing = renewing || fetch(access.ajax + '?action=tidesight_nonce', { credentials: 'same-origin', cache: 'no-store' })
    .then((r) => r.json()).then((d) => { renewing = null; access.nonce = (d && d.nonce) || ''; return !!access.nonce; }, () => { renewing = null; return false; }));
  const once = async (to, init) => {
    const method = init.method || 'GET', headers = { 'X-Tidesight-Nonce': access.nonce };
    const send = { method: method === 'GET' ? 'GET' : 'POST', credentials: 'same-origin', cache: 'no-store', headers };
    if (method !== 'GET') {
      to += '&m=' + method;
      if (typeof init.body === 'string' || init.body == null) send.body = new URLSearchParams({ b: pack(init.body || '') });
      else { send.body = init.body; headers['Content-Type'] = 'application/zip'; }
    }
    const res = await fetch(to, send), status = +res.headers.get('X-Tidesight-Status');
    if (!status) { // WordPress did not let it through: signed out ("0"), or something in front of it answered
      return new Response(JSON.stringify({ error: (access.text && access.text.expired) || 'WordPress did not answer', nonce: true }), { status: res.ok || res.status === 400 ? 401 : res.status });
    }
    return new Response(status === 204 || status === 304 ? null : res.body, { status, headers: res.headers });
  };
  return {
    // For links that download: the key goes in the address.
    link: (endpoint, query) => url(endpoint, query, '&_wpnonce=' + access.nonce),
    url,
    fetch: async (to, init = {}) => {
      const res = await once(to, init);
      if (res.status !== 403 && res.status !== 401) return res;
      const said = await res.clone().json().catch(() => null);
      return said && said.nonce && await renew() ? once(to, init) : res;
    },
    json: async function (endpoint, params) {
      const q = new URLSearchParams();
      for (const k of Object.keys(params || {})) q.set(k, typeof params[k] === 'object' ? JSON.stringify(params[k]) : params[k]);
      const res = await this.fetch(url(endpoint, q.toString()));
      const data = await res.json();
      if (!res.ok) throw new Error((data && data.error) || 'HTTP ' + res.status);
      return data;
    }
  };
};
