# AGENTS.md

Instructions for coding agents (Claude Code, Codex, …) working in this repository. Human-facing documentation lives in `README.md` and `docs/`.

## Project in one paragraph

Tidesight is self-hosted web analytics for any number of sites. A small JavaScript tracker (`tracker/`) sends events to a standard-library-only Python collector (`server/python/`) that appends them, raw, to SQLite. Re-runnable cron jobs derive sessions, geography, devices, bots and identity into a separate database, and a static dashboard reads them through a small JSON API. It must run on cheap shared hosting (Dreamhost: FastCGI or CGI, cron, no daemons). For hosts with nothing but PHP, and for WordPress, the same Python is translated to PHP at build time: there is no second version, and nothing of it is edited by hand.

**Before changing behaviour, read `docs/design.md`** (principles and decisions). Current status and next steps: `docs/roadmap.md`.

## Where things are documented

| Topic | File |
|---|---|
| Principles, decision log, trade-offs | `docs/design.md` |
| Components, data flow, database files | `docs/architecture.md` |
| What Tidesight is doing (states, where each is kept, what changes it) | "Lifecycles" in `docs/architecture.md`; ask with `jobs.py status` |
| Installing and using the tracker (commands, markup, CSP) | `docs/tracker.md` |
| Wire protocol (endpoints, payloads, versioning) | `docs/protocol.md` |
| Dashboard API (reports, changes, sign-in, files) for the dashboard and scripts | `docs/api.md` |
| SQLite schema and migrations | `docs/schema.md` |
| Every data point, its source and default | `docs/datapoints.md` |
| Configuration reference | `docs/configuration.md` |
| Privacy mode and clean-up jobs | `docs/privacy.md` |
| Installing, for people and their agents (start here) | `INSTALL.md` |
| Deployment on Dreamhost and hosts like it | `docs/deploy-dreamhost.md` |
| One's own server, Docker | `docs/deploy-server.md` |
| The PHP edition (hosts without Python) | `docs/install-php.md` |
| The WordPress plugin | `docs/wordpress.md` |
| How the Python becomes PHP, and what to do when the build refuses something | `tools/py2php/README.md` |
| Connectors (PHP, Node, Worker) and writing another | `docs/connectors.md` |
| Google Search Console and Bing Webmaster Tools (setup, imports) | `docs/search-engines.md` |
| History imported from GA4, Plausible, Matomo, other WordPress plugins | `docs/history.md` |
| Phases, status, open questions | `docs/roadmap.md` |

## Repository layout

```
AGENTS.md  README.md  INSTALL.md  LICENSE  pytest.ini
install.py                        # sets up a shared host with Python: configuration, web entry point, cron lines, checks
serve.py, Dockerfile              # Tidesight as one program or one container, with its own HTTP server and jobs
config/tidesight.example.toml     # annotated example configuration
docs/                             # see the table above
tools/sqlite_host_test.py         # Phase 0 hosting test (single file, stdlib only, any Python 3)
tools/demo.py                     # demo data: three made-up properties through the real collector and jobs
tools/screenshots.mjs             # docs/images from the demo data (Playwright)
tools/build_site.py               # the website and its in-browser live demo (Pyodide) → _site/
tools/py2php/                     # server/python → PHP: the translator, Python's standard library in PHP, their tests
tools/build_php.py                # the PHP edition → _php/, tidesight-php.zip
tools/build_wordpress.py          # the WordPress plugin → _wordpress/, tidesight-wordpress.zip
site/                             # the website (GitHub Pages); site/demo: the live demo's boot, worker and bridge
.github/workflows/                # pages.yml (website, every 6 h), release.yml (a release for every vX.Y.Z tag)
tracker/
  src/core.js                     # pageviews, events, identity, sessions, engagement, delivery, plugin API
  src/plugins/*.js                # fp, clicks, scroll, forms, perf, errors, ux, mouse, replay, adblock
  src/lib/*.js                    # helpers bundled into plugins (selectors, chunk upload)
  build.mjs                       # esbuild → build/ (core budget 20 KB gzip, enforced)
  rrweb/slices.js                 # our addition to the rrweb recorder: the page is copied in slices (build.mjs puts it in)
  build/                          # committed bundles, deployed as-is (incl. vendored rrweb recorder)
  test/                           # Playwright specs, fixture site, test config
  test/dashboard/                 # dashboard browser tests (playwright.dashboard.config.mjs, serve.py)
server/python/
  tidesight/collect.py            # WSGI ingest app (stdlib only)
  tidesight/storage.py            # SQLite + spool writers, raw migrations (stdlib only)
  tidesight/config.py, _toml.py   # config loading, defaults, resolved JSON; TOML fallback parser
  tidesight/anonymize.py          # IP truncation/hashing (collector and privacy-clean)
  tidesight/enrich/               # pipeline, sessions, identity, rollup, geo/mmdb, ua, bots, sources, db
  tidesight/api.py, query.py, tabular.py  # reports API, filter/breakdown engine, report files (CSV/TSV/JSON/XLSX)
  tidesight/wsgi.py, auth.py, webdb.py    # web app (dashboard + share pages + collector), sign-in sessions, web.db
  tidesight/admin.py, properties.py       # properties, people, segments, annotations (properties.json is stdlib-only: config loads it)
  tidesight/jobs.py, maintenance.py    # cron CLI: enrich, rollup, backup, privacy-clean, archive, export…
  tidesight/space.py                   # disk space per property, deleting old history
  tidesight/states.py             # what Tidesight is doing, in one place: the `state` of `jobs.py status` and the API
  tidesight/fcgi.py               # standard-library FastCGI server (mod_fcgid), CGI fallback, code-change restart
  tidesight/users.py              # people (users.json: hashes, roles), the first account's setup code
  tidesight/webcheck.py           # data inside the website's folder: its .htaccess, the outside download check (cron)
  tidesight/updates.py            # the latest GitHub release (daily), in-place install by itself or on request, rollback
  tidesight/runtime.py            # the Python (or PHP) versions a new installation needs, and what is said on another one
  tidesight/searchengines.py      # Google Search Console and Bing Webmaster Tools: accounts, imports (cron) into search.db, reports
  tidesight/rs256.py              # RS256 signatures and JWTs (Google's service accounts), standard library only
  tidesight/history.py            # history imported from GA4, Plausible, Matomo: jobs (cron), history.db, what reports add
  tidesight.fcgi, collect.cgi, passenger_wsgi.py   # hosting entry points (copy into the web directory)
  web.htaccess                    # the web folder's .htaccess: every request to the app
  devserver.py                    # local server (--no-auth, --test-api, --static)
  tests/                          # pytest, incl. test_conformance.py for every connector
server/php/  server/node/  server/worker/   # other connectors (same protocol and schema)
server/php-app/                   # what the PHP edition adds to the translated code: Engine.php (also WordPress's way in), the front page, trial.php (an update that fails)
wordpress/                        # what only WordPress needs: activation, wp-admin, the tag, imports from other plugins; tests/; directory/: its page on wordpress.org
dashboard/
  index.html, app.css, js/        # static dashboard, ES modules, no build step (views/ one module per page; replay.js plays recordings)
  vendor/                         # committed: fonts, rrweb-player, world map (refresh: npm run vendor)
```

## Setup and commands

Python 3.11+; Node 18+ for the tracker build and browser tests (22.13+ for the Node connector); PHP 8.3 or later for what is in PHP (`server/php/requires.php`; an installation goes on with 7.4 or later, which the tests check).

| Task | Command (from the repo root unless noted) |
|---|---|
| Python tests | `python -m pytest` (all of `server/python/tests`) |
| Connector conformance | `TIDESIGHT_CONNECTORS=php python -m pytest server/python/tests/test_conformance.py` |
| Install tracker tooling | `cd tracker && npm install && npx playwright install chromium` |
| Build the tracker | `cd tracker && npm run build` |
| Tracker tests | `cd tracker && npm test` (builds first; starts the dev server on ports 8787/8788) |
| Dashboard tests | `cd tracker && npm run test:dashboard` (demo data, in 3 shards side by side; each has four servers from 8795, 8805, 8815: open, with sign-in, without any user, read-only demo). Options go through: `-- --shards 1 -g "properties"` |
| Demo data + dashboard | `python tools/demo.py --out demo-data` then `python server/python/devserver.py --config demo-data/tidesight.toml --no-auth --port 8790` → `/dashboard/` |
| Screenshots (`docs/images`) | `python tools/demo.py --out demo-data --public-url https://stats.example.com/` then `node tools/screenshots.mjs --data demo-data` (Playwright from `tracker/`; `PYTHON` names the interpreter) |
| Website and live demo | `cd site && npm ci && cd ..` then `python tools/build_site.py --out _site`; serve `_site/` (`.mjs` as JavaScript, `.wasm` as `application/wasm`) |
| Refresh dashboard vendor files | `cd dashboard && npm install && npm run vendor` |
| Jobs (cron) | `cd server/python && python -m tidesight.jobs --config <file> cron` (also `enrich`, `status`, `backup`, …) |
| Python tests, in PHP | `python tools/py2php/tests/run.py --php php` (`--only test_api --filter name`) |
| Python and PHP on the same data | `python tools/py2php/tests/parity.py --php php --data demo-data` |
| PHP edition | `python tools/build_php.py`, then `python server/php-app/tests/check.py --php php` |
| WordPress plugin | `python tools/build_wordpress.py`, then `python wordpress/tests/check.py --url URL --path FOLDER --wp wp` (a WordPress for tests); wp-admin in a browser: `node wordpress/tests/browser.mjs --url URL --user NAME --password PASSWORD` |
| Phase 0 hosting test | `python tools/sqlite_host_test.py --help` |

## Hard rules

These are non-negotiable. The reasoning is in `docs/design.md`.

1. **Raw first.** Store every hit as received (raw IP, headers, full payload). Derive everything else in re-runnable, versioned jobs. Never make ingest depend on enrichment, and never discard raw fields at ingest unless a config switch says so.
2. **Never lose data, never break the host site.** The tracker must never let an exception reach the page. The collector answers fast, validates and bounds input, and stores malformed or unknown-site hits flagged rather than dropping them.
3. **Standard library only** in `collect.py`, `storage.py`, `config.py` and anything they import. No pip dependencies for the collector. Optional libraries are allowed only in enrichment jobs and must degrade gracefully when absent.
4. **No heavy work in the request path:** no enrichment, network calls, or slow parsing in `collect.py`.
5. **Never store secrets** from request headers: keep only Tidesight's own cookie values, a presence flag for `Authorization`, and redact headers matching the secret patterns.
6. **Everything is configurable per site.** New data-point families and features get a switch (and a sampling rate for behaviour plugins), with defaults that follow `docs/datapoints.md`.
7. **Privacy mode is a config change plus a script**, never a rewrite. Keep raw IP, visitor id and fingerprint data in places a clean-up job can find.
8. **Generic, multi-site.** Never hard-code anything about a particular site.
9. **Neutral visitor-visible names** with the `ts` prefix (`ts.js`, `ts_vid`). Nothing that sounds like surveillance.
10. **No third-party CDNs** in the tracker or dashboard: everything is served from the Tidesight host. Vendored libraries keep their licence file.

## Conventions

**Python**
- A new installation needs Python 3.11 or later (`MIN` in `runtime.py`), and one that is there goes on with 3.9 (`RUNS`, which the tests check): no `match`, no `X | Y` type unions at runtime, no `tomllib` without the bundled fallback.
- Type hints, small functions, module docstrings. `pytest` for tests.

- **It is also translated to PHP.** Run `python tools/build_php.py` after a change in `server/python/tidesight`: it names the file and line of anything it does not know. Annotate parameters and results (the translation is faster and safer with types), and keep long work in slices that stop at `max_seconds` and go on at the next call: hosts stop PHP scripts.

**JavaScript tracker**
- Plain ES2019 in `src/`, no runtime dependencies in core. Each plugin is a separate file registered through the core plugin API.
- Every handler and public function is wrapped so it cannot throw into the host page.
- Trust nothing on the host page: user content can shadow globals and `document` properties (DOM clobbering). Accept `window.tidesightConfig` only as a plain object, read `document` properties through their accessors (`dget` in `core.js`; tests fake visibility on `Document.prototype`, see `hidePage`), and load scripts only from the core's base (`api.load`).
- Never build a regular expression from configured patterns or page data: globs are matched in linear time (`spans` in `core.js`, `redact.py` on the server); URL redaction follows `server/python/tests/redact_vectors.json` everywhere.
- The build fails above 20 KB gzip for `ts.js`: the owner's budget (ask before going over it). Size never justifies weaker functionality or robustness; heavy or optional behaviour still belongs in a plugin, loaded only where it is used.
- Rebuild (`npm run build`) and commit `tracker/build/` with any change to `tracker/src/`.

**SQLite**
- Parameterised queries only.
- Each schema change is a new numbered migration in `storage.py` (raw databases) or `enrich/db.py` (`derived.db`), applied automatically and idempotently. Document it in `docs/schema.md`. Raw-schema changes must be mirrored in the PHP, Node and Worker connectors (the conformance suite compares schemas).
- API queries joining a typed table to `sessions` drive from the typed table (`CROSS JOIN`) and constrain its `site_id` and `day`; check `EXPLAIN QUERY PLAN` on demo data (`tools/demo.py`) for anything new.
- Heavy data goes to `replay.db`; derived data goes to `derived.db`; `events.db` stays raw.
- Timestamps are UTC milliseconds (integers). Keep both server receive time and client time.
- Raw payloads and header maps are JSON text. Promote a field to a real column only when queries need it.

**Wire protocol**
- Versioned (`v` field). Document every change in `docs/protocol.md`. Stay backward compatible with older trackers that may sit in browser caches.

**Documentation**
- English. When behaviour changes, update the matching doc in `docs/` in the same commit, and the status in `docs/roadmap.md` when a roadmap item lands.

## Testing

- **Collector:** pytest covers malformed input, oversize payloads, unknown sites, concurrent writes from multiple processes, gzip and beacon content types.
- **Tracker:** Playwright on the fixture site covers pageviews, SPA route changes (History API and `#hash` routes), clicks, scroll, Web Vitals, errors, unload delivery, offline retry, and asserts that no exception reaches the host page.
- **Enrichment:** fixture-based; re-running a job is idempotent and gives the same output.
- **Connectors:** every connector passes the shared conformance suite.

## Releases

Installations look for new versions in the repository's GitHub releases (`__repository__` in `server/python/tidesight/__init__.py`; the dashboard links to it too). To release: set `PHP_MIN` in `server/php/requires.php` to the oldest PHP that [php.net](https://www.php.net/supported-versions.php) still supports that day (the builders then name every page that says another number), and `MIN` in `server/python/tidesight/runtime.py` to the oldest Python that [python.org](https://devguide.python.org/versions/) still supports (`test_runtime.py` checks the pages); `PHP_TESTED` and `TESTED` are the newest ones the tests ran on (`.github/workflows/tests.yml`). Installations take the release by themselves two days later, so: raise the first number of the version when people have to know or do something before; and within one first number, the version before must be able to go on with the databases and files that the new one leaves (add columns and files, change none), because it comes back when the website stops answering. A migration ends within some seconds, too (longer work goes in slices, in the jobs): a website that is silent for twenty is taken for a broken one. The version that is installed tries the next one with `serve.py --check` (0: it serves; 75: this server let it try nothing), and with `server/php-app/trial.php` and the files `on-trial` and `put-back` in the PHP edition: they keep their names and their meaning. A bad release is withdrawn by deleting it on GitHub, or by making the one before the latest again. Then set `__version__` in `__init__.py` (`X.Y.Z`), commit, tag `vX.Y.Z` and push the tag: `.github/workflows/release.yml` checks that the tag is the code's version, creates the release with its notes and attaches `tidesight.tar.gz` (the code, unpacked as `app/`: the first install's download), `tidesight-php.zip` and `tidesight-wordpress.zip`; the container image goes to `ghcr.io`. The plugin's copy on wordpress.org follows by hand (`wordpress/directory/README.md`). `updates.py` installs the tag's source archive and checks that it announces that version. The live demo shows the dashboard of `main`; regenerate `docs/images` when the dashboard's look changes. The tracker's own `VERSION` (`tracker/src/core.js`) is separate: bump it with any change to the core, so plugins are fetched afresh.

## Workflow

- Small, descriptive commits. Run the relevant tests before committing.
- Do not commit real data, databases, GeoIP files or secrets (`.gitignore` covers the usual paths).
- The dashboard runs in three hosts: the web app; the website's live demo, where `js/api.js` sends its calls to Pyodide (`globalThis.tidesightDemo`); and wp-admin, where they go through WordPress (`globalThis.tidesightHost`, from `wordpress/assets/frame.js`). Keep every API call and download going through `api.js` (`transport`, `downloadUrl`), and check the demo (`tools/build_site.py`) after changing them.
