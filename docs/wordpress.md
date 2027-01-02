# Tidesight in WordPress

The plugin is all of Tidesight, installed as any other plugin: the tracker, the collector, the analysis and the dashboard, on the website's own PHP. It works with WordPress 6.3 or later, on ordinary shared hosting (PHP 8.3 or later with SQLite, which nearly every host offers), and needs neither Python, nor cron, nor a command line. **It does not install on an older PHP**, which gets no more security fixes: WordPress refuses to activate it and says why. The version is one setting in the host's control panel. If the host goes back to an older one later, the plugin goes on recording and reporting, on PHP 7.4 and later, and wp-admin says what to choose. Leave it activated until then: WordPress would not let you activate it again on the older one.

## Install

1. In WordPress: **Plugins → Add New**, search for **Tidesight** ([its page on wordpress.org](https://wordpress.org/plugins/tidesight/)), **Install Now**, **Activate**. If the search does not show it, download the zip from that page and use **Upload Plugin**.
2. Open **Tidesight** in the menu. Visits appear within seconds.

There is no code to paste and nothing to configure. If the host's PHP lacks something, WordPress says what when you click Activate, and nothing is left half installed. Visits of administrators and editors do not count: open the website in a private window to see one arrive. For countries and cities, allow the download of the location databases in **Tidesight → Settings** (about 60 MB).

New versions appear on WordPress's **Updates** page, as for every plugin. To have them installed by themselves, choose **Enable auto-updates** next to Tidesight on the Plugins page: WordPress has that switch, and the plugin leaves it to you.

The same plugin is on GitHub too, as [tidesight-wordpress.zip](https://github.com/tidesight-analytics/tidesight/releases/latest/download/tidesight-wordpress.zip), for **Plugins → Add New → Upload Plugin**. Installed that way, it gets its new versions from GitHub.

## Where the statistics are

| | |
|---|---|
| **Tidesight** in the menu | The whole dashboard |
| WordPress's dashboard | A summary: visitors, views, pages, sources, who is there now |
| The toolbar, on the website | The current page's views, readers and reading time |
| Lists of posts and pages | A **Views** column that sorts |
| Next to a post's editor | The post's statistics |
| By email | A report every Monday or on the first of the month, once you choose one in the settings, and a message when visits stop arriving |
| On the website | The block **Popular posts**, `[tidesight_popular count="5" type="post" views="yes"]` and `[tidesight_views]` |
| Command line | `wp tidesight stats page --days=7`, `wp tidesight status`, `wp tidesight work` |
| AI assistants and automations | WordPress's Abilities API: `tidesight/get-overview`, `get-breakdown`, `get-realtime`, `get-goals` (reading only) |

Who sees them, and whose visits do not count, is chosen by role in **Tidesight → Settings**. Only administrators change settings.

## Cookies and consent

**Tidesight → Settings → Cookies** has three choices:

- **Never** (the default): nothing is kept in the visitor's browser. Someone who comes back another day counts as a new visitor.
- **Once a visitor accepts statistics:** everybody is counted, and those who accept in the consent banner are recognised when they come back. It works with banners that support the [WP Consent API](https://wordpress.org/plugins/wp-consent-api/).
- **Always:** the most precise; in many countries visitors must be asked first.

IP addresses are shortened before they are stored, unless you change it in the property's settings. A text for the website's privacy policy is in **Settings → Privacy → Policy Guide**. More in [`privacy.md`](privacy.md).

## Shops and forms

With WooCommerce, products added to the cart, checkouts and orders become the events `add_to_cart`, `begin_checkout` and `purchase`, with GA4's names and parameters and the amounts. Messages sent with Contact Form 7, WPForms, Gravity Forms, Elementor, Fluent Forms, Ninja Forms, Formidable and Forminator become `generate_lead`. Make goals of them in the dashboard (Goals).

## How it works

```
visitor ── ts.js ──▶ receive.php        a small file of the plugin that does not load WordPress
                          │ appends the visit
                          ▼
        wp-content/uploads/tidesight/.ht.…/events.db   a private folder, random name, checked by Site Health
                          │ once a minute at most, apart from visitors' requests
                          ▼
                       derived.db ──▶ WordPress (admin-ajax.php) ──▶ the dashboard, widgets, toolbar
```

- **Page caches:** the tag is the same on every page and for every visitor, so cached pages count too. The plugin empties the caches it knows when it is activated and when the tag changes, and asks plugins that delay or merge scripts to leave this one alone.
- **Ad blockers:** the script and the address visits go to (`…/receive.php?site-data-…`) are on the website's own domain.
- **Firewalls** (ModSecurity, on many shared hosts) take some of what an analytics tool sends for an attack. Visits, recordings and the dashboard's requests that one refuses go out again in a form that passes, and from then on at once.
- **Where that file cannot run** (some hosts and security plugins allow no PHP file in the plugins' folder) or the uploads are not in their usual place, WordPress receives the visits itself, before it loads the theme or makes a page. Site Health says which of the two is in use; it is looked at again once a day.
- **The WordPress database** holds only the plugin's settings and each post's number of views. Everything else is in SQLite files of the private folder, which backups of `wp-content/uploads` include.
- **A site that moves**, to another folder, host or address, needs nothing: the next page puts things in place. After a restored backup of the database, the statistics are found again in `wp-content/uploads`.
- **A copy of the site** (staging), or another website in the same WordPress folder, keeps to its own statistics, even when it shares the original's uploads folder: it starts with none, and never writes into the original's.
- **In a network of websites** (multisite), each has its own statistics and its own people. Imports from a Matomo on the server's own network are for the network's administrators.
- **Other servers** are asked only for what you switch on (location databases, search engines, imports), and always through WordPress, so its proxy settings and what it blocks apply. Its scheduled tasks do that work, so it needs WordPress's own cron to run.
- **Public pages** of a property carry neither Tidesight's name nor a link to it (`credit` in [`configuration.md`](configuration.md); the filter `tidesight_config` below can change it).
- **Network disks**, which some hosts use, are recognised, and SQLite set to the way of writing that is safe on them.
- **On nginx**, which ignores `.htaccess`, add `location ~ /\.ht { deny all; }` to the site's configuration if Site Health asks for it (most hosts have it already).

## Coming from another plugin

**Koko Analytics, Burst Statistics, Independent Analytics, WP Statistics**: the figures they have are found by themselves. In the dashboard, **the property's settings → Import history → Import**, and the reports go back as far as they do. Google Analytics 4, Plausible and Matomo are on the same page ([docs/history.md](history.md)). Then the other plugin can go.

## Other websites

One WordPress can count other websites as well: add a property in the dashboard, and paste its line in their pages.

## Delete

Deleting the plugin removes its files, its settings in the posts, and its scripts. The statistics stay, and are found again by a reinstalled Tidesight, unless **Delete the statistics too** is on in its settings.

## For developers

| Filter or action | |
|---|---|
| `tidesight_track` (bool) | Whether this page carries the tag |
| `tidesight_inline` (string) | The script before the tag: `tidesight('identify', …)`, `tidesight('track', …)` |
| `tidesight_config` (lines) | The lines of `tidesight.toml` |
| `tidesight_clear_caches` | A cache the plugin does not know: empty it here |

`tidesight_view` and `tidesight_manage` are the capabilities; `user_has_cap` can grant them to anyone.

The plugin is made from this repository, not written beside it: `python tools/build_wordpress.py` translates `server/python` to PHP ([`tools/py2php`](../tools/py2php/README.md)), adds the PHP collector, the dashboard and the tracker as they are, and `wordpress/`, which holds only what WordPress needs. `wordpress/tests/check.py` tries it in a real WordPress, `browser.mjs` its pages in wp-admin, `network.py` in a network of sites, and `import.php` with the other statistics plugins' own tables.
