// API client. The base is <dashboard>/api/ for the private dashboard and /share/<site>/api/ for public pages.
const share = location.pathname.match(/^(.*\/share\/([^/]+))\/?/);
export const PUBLIC = !!share;
export const PUBLIC_SITE = share ? decodeURIComponent(share[2]) : null;
const base = share ? share[1] + '/api/' : new URL('api/', location.href.split('#')[0].replace(/[^/]*$/, '')).pathname;
const shareToken = new URLSearchParams(location.search).get('t');

// Something else may stand between the dashboard and its API; it says so before the dashboard loads:
// - tidesightDemo {fetch}: the in-browser live demo (site/demo), which answers from a worker;
// - tidesightHost {name, site, url(endpoint, query), fetch, tracking, settings, placeless, tools, work, signedOut, signedIn, reload}:
//   a program that shows the dashboard in a page of its own, where people are already signed in (the WordPress plugin).
//   `tracking`, true: it puts the tag on the pages of `site` itself. `settings`: the address of its own settings, for those
//   who may change them; cookies are among them, and `consent` says whether visitors who accept them get one. `placeless`: it keeps the location databases from being downloaded.
//   `tools`: those whose figures it can find. The others: work() does some of an import; what to say once its session has
//   ended, a promise that comes when there is one again, and how to load its page again.
// Read once, at load, and only as plain objects with a fetch function (never an element that page content might name so).
const given = (name) => {
  const d = globalThis[name];
  return d && Object.getPrototypeOf(d) === Object.prototype && typeof d.fetch === 'function' ? d : null;
};
const demo = given('tidesightDemo');
export const HOST = given('tidesightHost');
export const IN_BROWSER = !!demo;
export const transport = (url, init) => (demo || HOST ? (demo || HOST).fetch(url, init) : fetch(url, init));

// A firewall in front of the server (ModSecurity, on many shared hosts) may take a change, a filter, a note or a password for
// an attack, and answers with a page of its own. The request then goes again wrapped, which a firewall lets through, and so
// do the next ones, for a day (docs/api.md, "Behind a firewall").
const WRAPS = 'ts_wraps:' + base;
let wraps = false;
try { wraps = +localStorage.getItem(WRAPS) > Date.now(); } catch (e) { /* no storage */ }
const base64 = (text) => {
  let s = '';
  for (const b of new TextEncoder().encode(text)) s += String.fromCharCode(b);
  return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
};
const address = (endpoint, qs) => (HOST ? HOST.url(endpoint, qs)
  : wraps ? base + '?r=' + base64(endpoint + (qs ? '?' + qs : '')) : base + endpoint + (qs ? '?' + qs : ''));

export class ApiError extends Error {
  constructor(status, message, body) { super(message); this.status = status; this.body = body || null; }
}

// Fired when the API says the session ended (401): the shell shows the sign-in form.
export const events = new EventTarget();

function query(params) {
  const qs = new URLSearchParams();
  for (const [k, v] of Object.entries(params || {})) if (v !== undefined && v !== null && v !== '') qs.set(k, v);
  return qs.toString();
}

async function request(method, endpoint, params, body) {
  return answer(method, endpoint, params, 'Request failed', () => {
    if (body === undefined) return {};
    const text = JSON.stringify(body);
    return wraps ? { body: new URLSearchParams({ b: base64(text) }) } : { type: 'application/json', body: text };
  });
}

// Sends a request, and gives the JSON of its answer or throws its error. content(): its body and its type, as it goes now.
async function answer(method, endpoint, params, failed, content) {
  const qs = query(params);
  const go = async () => {
    const { type, body } = content(), headers = { Accept: 'application/json', 'X-Tidesight': '1' };
    if (type) headers['Content-Type'] = type;
    if (shareToken) headers['X-Share-Token'] = shareToken; // a header: kept out of server logs
    const wrapped = wraps && method !== 'GET';
    const res = await transport(address(endpoint, qs) + (wrapped ? '&m=' + method : ''), { method: wrapped ? 'POST' : method, credentials: 'same-origin', headers, body });
    const data = await res.json().catch(() => null); // null: not JSON
    return { data, status: +res.headers.get('X-Tidesight-Status') || res.status, text: res.statusText };
  };
  const before = wraps;
  let r = await go();
  if (r.data === null && r.status >= 400 && !before && !demo && !HOST && await refused(method, r.status)) {
    wraps = true;
    const again = await go();
    wraps = again.data !== null;
    if (wraps) {
      r = again;
      try { localStorage.setItem(WRAPS, Date.now() + 864e5); } catch (e) { /* asked again at the next page */ }
    }
  }
  if (r.status < 400) return r.data;
  if (r.status === 401 && !['login', 'setup', 'password_link'].includes(endpoint)) events.dispatchEvent(new CustomEvent('signedout'));
  throw new ApiError(r.status, (r.data && r.data.error) || r.text || failed, r.data);
}

// Tidesight answers JSON, errors included: something else gave this answer. Was the request refused before it reached Tidesight?
async function refused(method, status) {
  if ([401, 408, 429, 502, 503, 504].includes(status)) return false; // asks for a password, or is too busy
  if (method !== 'POST' || status !== 500) return true;
  // Some firewalls say 500, which is also what a program says that broke in the middle: a POST must not be done twice.
  const res = await fetch(base + 'me?q=' + encodeURIComponent("' or 1=1 -- <script>alert(1)</script>"), { headers: { 'X-Tidesight': '1' } }).catch(() => null);
  return !!res && res.status === status && !(await res.json().catch(() => null));
}

export const api = (endpoint, params = {}) => request('GET', endpoint, params);
// A file as the request's body (Plausible's export): the server keeps it and answers JSON.
export const upload = (endpoint, file, params = {}) => answer('POST', endpoint, params, 'Upload failed', () => {
  if (!wraps && !HOST) return { type: file.type || 'application/zip', body: file };
  const form = new FormData();
  form.set('f', file);
  return { body: form };
});
export const send = (method, endpoint, body = {}, params = {}) => request(method, endpoint, params, body);

// A URL to download (report files, raw exports): plain navigation carries the session cookie.
export function fileUrl(endpoint, params) {
  return address(endpoint, query(params));
}
export function exportUrl(params) { return fileUrl('export', params); }

// Where the tracker is served from: [server] public_url, else this dashboard's own host and folder.
export function collectorBase(publicUrl) {
  if (publicUrl) return publicUrl.replace(/\/+$/, '') + '/';
  const path = location.pathname.replace(/\/dashboard\/.*$/, '/').replace(/\/share\/.*$/, '/');
  return location.origin + path;
}
