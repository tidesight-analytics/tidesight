# Privacy mode and clean-up jobs

Tidesight is data-rich by default: it stores raw IP addresses, a persistent visitor id (cookie and localStorage) and device fingerprints, because the owner wants maximum insight and consent is not a concern today. When a site needs to collect less, privacy mode is **a configuration change plus a clean-up job**, mirroring what Plausible, Matomo and Google Analytics offer. Nothing needs to be rewritten.

This page describes the tools. It is not legal advice: what a given law requires (consent banners, records, data-subject requests) depends on the site and its audience.

## Going forward: configuration switches

Set them in `[privacy]` (all sites) or `[sites.<id>.privacy]` (one site). They apply to new data as soon as the collector reloads the configuration (within seconds).

| Switch | Effect at collection time |
|---|---|
| `truncate_ip = true` | Only the /24 (IPv4) or /48 (IPv6) network is stored, in `raw_requests.ip` and in every IP-bearing header (`X-Forwarded-For`, `Forwarded`, `CF-Connecting-IP`, and any header whose name contains `ip`, `forwarded`, `client` or `address`). City-level geolocation keeps working approximately. |
| `hash_ip = true` | A keyed hash (`h:` + 16 hex digits, HMAC-SHA256 with the deployment secret) replaces each address. Combined with `truncate_ip`, the network is hashed. Geolocation is no longer possible for new hits. |
| `honour_dnt = true` | Browsers sending Do Not Track are not tracked: the tracker stays silent and the collector drops such requests (counted in `counters` as `dropped_dnt`). |
| `honour_gpc = true` | Same for Global Privacy Control (`dropped_gpc`). |
| `drop_fingerprint = true` | Every fingerprint feature is turned off for the tracker, and `fp` events are dropped at ingest. |
| `cookieless = true` | No cookie, nothing in the browser's storage, no id: see "Without cookies" below. |

Features can also be switched off one by one (`features.replay = false`, `features.mouse_moves = false`, `features.fingerprint = false`, …), and `exclude_paths` keeps the tracker silent on chosen pages. A visitor can opt out on their own browser with `tidesight('ignore')`.

### Without cookies

With `cookieless = true` (the **No cookies** switch of a property's Privacy page; on in the Privacy-first preset), the tracker writes nothing in the browser (no cookie, no localStorage, no sessionStorage), removes what it kept there before, and sends no visitor or session id. Enrichment then tells visits apart as Plausible does: with a hash of the address, the browser's name and the property, keyed with a salt that changes every day, so nothing links a visitor's days together.

What changes in the reports: someone who comes back another day counts as a new visitor (retention, and new or returning visitors, mean little); two people behind the same address with the same browser count as one; session replays are off, and fingerprints too. Pages, sources, campaigns, places, devices, events, goals, funnels within a visit, engaged time, scroll depth, Web Vitals and errors are as complete as with cookies.

**With a consent banner**, both can be had: visits are counted from the first page without storing anything, and `tidesight('consent', true)`, called when the visitor agrees, keeps ids from then on (the visit goes on, it is not counted twice). `tidesight('consent', false)` takes the agreement back and erases the ids. The choice is remembered. A site without `cookieless` can call `tidesight('consent', false)` too, for visitors who object.

## Looking back: `jobs.py privacy-clean`

Rewrites data already stored. Every step is opt-in; the job is a **dry run unless `--apply` is given**, and with `--apply` it takes a backup first (unless `--no-backup`).

```sh
cd ~/stats.example.com/app/server/python
python3 -m tidesight.jobs --config ~/stats.example.com/tidesight.toml privacy-clean --truncate-ip            # what would change
python3 -m tidesight.jobs --config ~/stats.example.com/tidesight.toml privacy-clean --truncate-ip --apply    # do it
```

| Option | Effect |
|---|---|
| `--truncate-ip`, `--hash-ip` | Anonymise stored IPs (requests and chunks) and IP-bearing headers (`X-Forwarded-For`, `Via`, any header whose name contains `ip`, `forwarded`, `client` or `addr`…; a 6to4 IPv6 address is cut to its /40, the /24 of the IPv4 address inside it). Before that, each request's derived geolocation is saved in `raw_requests.geo`, so locations survive the anonymisation and later rebuilds. |
| `--drop-fingerprint` | Delete every `fp` event (fingerprints and automation signals). |
| `--drop-replay` | Delete session-replay chunks and DOM snapshots. |
| `--drop-mouse` | Delete mouse-movement chunks. |
| `--retention` | Apply the `[retention]` windows (`raw_days`, `replay_days`, `mouse_days`). Daily aggregates of deleted days are kept. |

Every option covers the yearly archive files (`jobs.py archive`) as well as the live databases.

After an `--apply`, `derived.db` is marked stale (`cleaned_at` in the `meta` table of `events.db`, so that a rebuild under way meanwhile is made again too); the next `enrich` run rebuilds it from the cleaned raw data (the rebuild keeps the rollups of days whose raw data is gone). The databases are vacuumed so deleted data does not linger in free pages; backups taken before the clean-up still contain it, so rotate or delete them as needed (`data_dir/backups`).

Run the retention step from cron to enforce a window continuously:

```cron
0 5 * * * cd ~/stats.example.com/app/server/python && python3 -m tidesight.jobs -q --config ~/stats.example.com/tidesight.toml privacy-clean --retention --apply --no-backup
```

## Disk space

**Status → By property, and delete old history** opens the Storage page (admins only): what each property takes on the disk, as visits (what was received), reports (its share of `derived.db`), replays and other recordings (mouse trails, page snapshots). A property's own settings have a **Storage** tab with the same, month by month. Nothing is measured until **Measure** is clicked: it reads every stored row once, two seconds at a time, and the result is kept (`data_dir/space.json`) for the next visit to the page. A database cannot say what one property takes in it, so its rows are weighed and the size of the file is shared out by weight: the figures are estimates that add up to the files.

The same two places delete what is older than a day, for one property or for several at once:

| Choice | What goes | What stays |
|---|---|---|
| **Replays** | Session replays | Visits, reports, heatmaps, mouse trails |
| **All recordings** | Replays, mouse trails, page snapshots | Visits and reports |
| **Everything** | The above, and the visits with their reports | Figures imported from other tools, search engine figures |

The day starts at 00:00 UTC. A deletion waits for the next scheduled jobs (`jobs.py cron`) and can be cancelled until then; a long one goes on over several runs, and stopping it keeps what it has not reached. After **Everything**, the reports are rebuilt from what remains, daily figures of the deleted days included. Databases that are left a twentieth empty or more are made smaller, where the disk has room for the copy this takes. Yearly archives are covered; backups made before keep the visits until they rotate out.

On the server, `--all` is every property, and nothing is deleted without `--apply`:

```sh
python3 -m tidesight.jobs --config ~/stats.example.com/tidesight.toml space
python3 -m tidesight.jobs --config ~/stats.example.com/tidesight.toml prune --all --before 2026-10-01 --what replays            # what would go
python3 -m tidesight.jobs --config ~/stats.example.com/tidesight.toml prune --site blog --before 2026-10-01 --what all --apply  # do it
```

To delete by age continuously, use the `[retention]` windows above.

## What is never stored

- Values typed, copied, pasted or selected by visitors (forms, clipboard, selection: only lengths and timings).
- Password fields in session replays (always masked); other inputs and the text of rich-text editors (`contenteditable`, `role="textbox"`), with the links, images, labels and data attributes inside them, are masked by default (`replay.mask_all_inputs`); elements with the `ts-mask` class (text and those attributes masked) or `ts-block` class (not recorded) can be excluded, and `replay.mask_all_text` masks every text node (for code editors that draw what visitors type outside inputs). Click text never includes masked, editable or form content.
- Cookie values other than Tidesight's own (`ts_*`), and the values of `Authorization` and any header matching `headers.secret_patterns` (by default also `*auth*`, `*session*`, `*jwt*`, `*cookie*`…).
- Client addresses in the per-minute allowances (`rate_limits`): they are keyed by a keyed hash of the client, whatever the privacy settings.
- Secrets in URLs: the values of parameters matching `redact_params` (tokens, passwords, keys, session ids, signatures…), the parts of paths matching `redact_paths` and credentials before a host become `redacted` in every URL the tracker sends (pages, referrers, links, form actions, error messages and stacks, the URLs inside replays and snapshots) and in the `Referer` header the collector stores. Error reports (and error clicks) never include the data of a rejected promise, only its type and message. Two things are stored as sent: URLs from trackers older than 0.3 (the redaction then is that of the tracker that sent them), and the parameters of a pixel URL (`/p.gif?u=…`), which the site builds itself.

## Deleting one visitor's data

Find their visitor key in the dashboard (Visitor page) or by user id, then delete the raw hits of the linked visitor ids (`vid_map`), and rebuild:

```sh
sqlite3 ~/stats.example.com/data/events.db "DELETE FROM raw_hits WHERE visitor_id IN ('…','…');"
python3 -m tidesight.jobs --config ~/stats.example.com/tidesight.toml enrich --rebuild
```

Replay chunks are keyed by `visitor_id` and `session_id` in `replay.db` (`DELETE FROM chunks WHERE visitor_id IN (…)`).

## Deleting a whole property's data

In the dashboard, the property's **Settings** → Delete → "Delete its data": the property is removed at once, and the next `jobs.py cron` run deletes everything stored under its id (raw requests and hits, archives included, recordings, derived rows, its segments and notes), in short transactions. The deletion is noted before the property goes, so data never stays behind without a request: if anything fails half-way, the property is still there to delete again. The Properties page lists the deletions that wait. From the command line, once the site is no longer configured:

```sh
python3 -m tidesight.jobs --config ~/stats.example.com/tidesight.toml purge-site OLD_ID            # dry run: what would go
python3 -m tidesight.jobs --config ~/stats.example.com/tidesight.toml purge-site OLD_ID --apply
```

Backups made before keep the data until they are rotated out.
