# Installing Tidesight

For people, and for the AI agents they ask. **To let your agent do it, paste this:**

```
Install Tidesight, a self-hosted web analytics program, for my website, and check that it counts visits.
Follow https://raw.githubusercontent.com/tidesight-analytics/tidesight/main/INSTALL.md
Ask me for what you cannot find out yourself, such as how to reach my hosting.
```

## Choose the way

| The website, or its hosting | Way | What it takes |
|---|---|---|
| WordPress | [A. The plugin](#a-wordpress) | Two clicks in wp-admin |
| Any host with PHP (cPanel, Plesk, hPanel, FTP…) | [B. The PHP edition](#b-a-host-with-php) | A zip to unpack in a folder |
| A shared host with SSH, Python 3.11+ and Apache (Dreamhost…) | [C. The Python edition](#c-a-shared-host-with-python) | Two commands |
| A server of one's own, a VPS, Docker | [D. One program or one container](#d-a-server-of-your-own) | One command, and HTTPS in front |
| Where nothing can be installed (GitHub Pages, Netlify, Vercel, Shopify, Wix…) | B on any host with PHP, or D | Then only the tag goes on the website |
| Only a look, on one's computer | [E. The demo](#e-a-look-first) | Three commands |

All of them are the whole of Tidesight, with the same dashboard. When two fit, take the first. Tidesight counts any number of websites, wherever they are hosted: it needs one home, not one per website.

It should answer over HTTPS, on a subdomain of the website such as `stats.example.com` (A needs none: it uses the website's own address).

## For agents

- **Ask before** you change DNS, create a subdomain, upload to a server or edit a website that is online, unless you were told to go ahead. Never print or store passwords; the setup link of steps B, C and D is for its owner: give it to them, and do not open it yourself.
- **Never overwrite** a folder that already serves something. Tidesight goes in an empty folder or subdomain of its own (A: in WordPress's plugins).
- **The first account is the owner's.** Give them the setup link (C, D), or for B the address `https://stats.example.com/dashboard/#setup=CODE`, with the code of `setup-code.txt`; they choose the password.
- **The website is added in the dashboard**, which they are signed in to: ask them for what **Properties → Add property** shows under "Or have your AI agent add it". With C and D you can do it yourself, before there is any account:
  ```sh
  cd app/server/python
  python3 -m tidesight.jobs --config …/tidesight.toml property add example.com www.example.com     # prints the tag
  python3 -m tidesight.jobs --config …/tidesight.toml property list                                 # last_hit, and what was refused
  docker exec -w /app/server/python tidesight python -m tidesight.jobs --config /data/tidesight.toml property list
  ```
- **You are done when** `<Tidesight's address>/health` answers `{"status": "ok", …}`, the website's pages carry the tag, and a visit has arrived: the dialog turned green, or `property list` gives a `last_hit`. In WordPress: `wp tidesight status` succeeds, and a signed-out visit shows in Tidesight → Realtime. Reports leave out a headless browser's visit, as a bot's; Realtime shows it. Say which of these you checked.
- **New versions install themselves** (B, C, and D without Docker), when the server's PHP or Python takes them. The owner has the switch on the Status page; from the command line, `python3 -m tidesight.jobs --config …/tidesight.toml update --automatic off`. In WordPress, the plugin follows WordPress's own auto-updates.
- Everything the dashboard shows and changes is also a [JSON API](docs/api.md).

## A. WordPress

1. In wp-admin: Plugins → Add New → search for "Tidesight" → Install Now → Activate. With WP-CLI: `wp plugin install tidesight --activate`. If the search does not show it, download the zip from [its page](https://wordpress.org/plugins/tidesight/) and use Upload Plugin there.
2. Open **Tidesight** in the menu. There is no tag to paste and no account to create.

The same plugin is a zip on GitHub too, with updates from there: <https://github.com/tidesight-analytics/tidesight/releases/latest/download/tidesight-wordpress.zip>, for Plugins → Add New → Upload Plugin.

Check: `wp tidesight status`, or Tools → Site Health. Visits of administrators and editors do not count: look at the website signed out. More: [`docs/wordpress.md`](docs/wordpress.md).

## B. A host with PHP

PHP 8.3 or later with SQLite, which nearly every host offers. It does not install on an older PHP: choose the version in the host's control panel first.

1. Create a subdomain (`stats.example.com`) with an empty folder and HTTPS, or an empty folder of the website (`example.com/stats`).
2. Unpack <https://github.com/tidesight-analytics/tidesight/releases/latest/download/tidesight-php.zip> there: the file manager's Upload and Extract, FTP, or over SSH:
   ```sh
   cd ~/stats.example.com && curl -LO https://github.com/tidesight-analytics/tidesight/releases/latest/download/tidesight-php.zip && unzip -q tidesight-php.zip && rm tidesight-php.zip
   ```
3. Open the address. It asks for a setup code, which is in the file `setup-code.txt` of the folder `data-…` that has just appeared there (`cat data-*/setup-code.txt`), then for a name and a password.
4. [Put the tag on the website](#put-the-tag-on-the-website).

No database, no cron job. nginx, updates and details: [`docs/install-php.md`](docs/install-php.md).

## C. A shared host with Python

1. Create a subdomain (`stats.example.com`) with an empty folder and HTTPS.
2. Over SSH:
   ```sh
   cd ~/stats.example.com
   curl -L https://github.com/tidesight-analytics/tidesight/releases/latest/download/tidesight.tar.gz | tar xz
   python3 app/install.py
   ```
   It asks for the address and for leave to add cron lines. Asking nothing: `python3 app/install.py --url https://stats.example.com --cron --yes`. It exits with 0 when all is in place, and with 3 when only the cron lines are left to add in the host's panel; run it again at any time, it changes nothing that is there.
3. Open the link it prints, and create the first account.
4. [Put the tag on the website](#put-the-tag-on-the-website).

Each step by hand, and troubleshooting: [`docs/deploy-dreamhost.md`](docs/deploy-dreamhost.md).

## D. A server of your own

```sh
docker run -d --name tidesight --restart unless-stopped -p 127.0.0.1:8080:8080 -v tidesight:/data \
  -e TIDESIGHT_URL=https://stats.example.com ghcr.io/tidesight-analytics/tidesight
sleep 5; docker logs tidesight          # the link that creates the first account
```

or, with Python 3.11+ and without Docker:

```sh
curl -L https://github.com/tidesight-analytics/tidesight/releases/latest/download/tidesight.tar.gz | tar xz
python3 app/serve.py --data ~/tidesight-data --url https://stats.example.com
```

It prints the link that creates the first account.

Then pass the subdomain to port 8080 in the HTTPS server you have; [`docs/deploy-server.md`](docs/deploy-server.md) has the lines for Caddy, nginx and Cloudflare, a Compose file and a systemd service. Then [put the tag on the website](#put-the-tag-on-the-website).

## E. A look first

The [live demo](https://tidesight-analytics.github.io/demo/) runs in the browser. On one's computer, with Python 3.11 or later:

```sh
git clone https://github.com/tidesight-analytics/tidesight.git && cd tidesight
python tools/demo.py --out demo-data
python server/python/devserver.py --config demo-data/tidesight.toml --no-auth --port 8790
```

Then <http://127.0.0.1:8790/dashboard/>. (Windows: `py` instead of `python`.)

With pages of your own, before you put it online: `python serve.py`, the link it prints, then **Add property** with `localhost:3000` or wherever your pages are.

## Put the tag on the website

In the dashboard: **Properties → Add property**, with the website's address. It gives one line, for the `<head>` of every page:

```html
<script async src="https://stats.example.com/ts.js" data-site="example-com"></script>
```

- Put it in the template, layout or header that every page shares: `app/layout.tsx` (Next.js), `index.html` (Vite, plain sites), `nuxt.config` → `app.head.script`, `_layouts/default.html` (Jekyll), `theme.liquid` (Shopify), the "custom code" setting of site builders. Single-page apps need nothing more: changes of route are followed.
- With a Content Security Policy, allow Tidesight's address in `script-src` and `connect-src`.
- Events that matter, such as a sign-up or an order: `tidesight('track', 'signup', { plan: 'pro' })`, then make a goal of them in the dashboard. All commands: [`docs/tracker.md`](docs/tracker.md).
- Your own visits: run `tidesight('ignore')` once in your browser's console.

The dialog turns green when the first visit arrives.
