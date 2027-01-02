=== Tidesight ===
Contributors: mayerwin
Tags: analytics, statistics, stats, privacy, heatmap
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 0.0.0
License: MIT
License URI: https://opensource.org/licenses/MIT

Complete web analytics on your own site: visits, sources, goals, funnels, heatmaps, session replays. No cookies needed, no account, no other company.

== Description ==

Tidesight counts your visitors and shows what they do, inside WordPress. Everything runs on your own hosting: there is no account to create, no script from another company, and no limit on visits or features.

Activate it, and it counts. There is nothing to configure and no code to paste.

**What you see**

* Visitors, visits, pageviews, time per visit and bounce rate, compared with the days before
* Who is on the site right now, and on which pages
* Where visits come from: search engines, AI assistants, social networks, campaigns (UTM), and the exact pages that link to you
* Pages, entry and exit pages, error pages, site search, outbound links and downloads
* Countries, regions and cities on a map (once you allow the location database's download)
* Browsers, systems, devices, languages and screens
* Goals and conversions, funnels, the paths people take, and how many come back
* Heatmaps of clicks and of how far people scroll
* Mouse movement, once you switch it on, and session replays of visitors who accept cookies, with everything typed masked
* Web Vitals and JavaScript errors as real visitors meet them
* Google Search Console and Bing Webmaster Tools: the words people searched for (optional)
* Filters on anything, segments, notes on the calendar, and exports to Excel, CSV and JSON

**Where you see it**

* A full dashboard in the WordPress menu
* A summary on WordPress's own dashboard
* The current page's visits in the toolbar while you browse your site
* A sortable Views column in the lists of posts and pages
* A post's statistics next to its editor
* A weekly or monthly report by email
* A block and shortcodes for your visitors: `[tidesight_popular]`, `[tidesight_views]`

**Made for WordPress sites**

* Works behind page caches, and leaves cached pages cached
* Loads without holding your page back, in about 9 KB. Visits are received by one small file of the plugin that does not load WordPress
* Keeps its statistics in files of its own, so your WordPress database stays small
* Counts orders and carts in WooCommerce, with their amounts
* Counts messages sent with Contact Form 7, WPForms, Gravity Forms, Elementor, Fluent Forms, Ninja Forms, Formidable and Forminator
* Checks itself in Site Health, and can write to you when visits stop arriving
* Does not count administrators and editors, unless you want it to
* Multisite, WP-CLI (`wp tidesight stats`) and the Abilities API, for AI assistants, are supported

**Privacy**

Out of the box, Tidesight keeps nothing in your visitors' browsers and shortens their IP addresses. Recognising browsers by their characteristics (fingerprinting) is off, and stays off unless you switch it on in the property's settings. If you have a consent banner that supports the WP Consent API, Tidesight can recognise the visitors who accept, and still count the others without cookies. A suggested text for your privacy policy is in Settings > Privacy.

**Not only for WordPress**

Tidesight is free software (MIT). The same program runs without WordPress, on any host with Python or PHP: [source code and documentation](https://github.com/tidesight-analytics/tidesight), [live demo](https://tidesight-analytics.github.io/demo/).

== Installation ==

1. In WordPress, open Plugins > Add New, search for "Tidesight", then click Install Now and Activate. (With a downloaded zip: Plugins > Add New > Upload Plugin.)
2. Open Tidesight in the menu. The first visit appears there within seconds.

Visits of administrators and editors are not counted: to see one arrive, open your site in a private window.

== Frequently Asked Questions ==

= Will it work with my host? =

It needs PHP 8.3 or later with SQLite, which nearly every host offers. Older versions of PHP get no more security fixes, and Tidesight does not install on them: choose a newer one in your host's control panel. It checks when you activate it, and tells you what is missing if anything is.

= Does it slow my site down? =

The script loads beside your page and never holds it back. Visits go to a small file of the plugin that answers in a few milliseconds without loading WordPress. (Where a host allows no such file, WordPress receives them.) Reports are prepared apart from your visitors' requests.

= Do I need a cookie banner? =

With the setting it comes with, Tidesight stores nothing in the browser and shortens IP addresses. Whether you must inform or ask your visitors depends on your country and on what you switch on: have a look at the privacy text it suggests, and at your local rules.

= I use a cache plugin. Do I have to do anything? =

No. When it is activated, Tidesight empties the caches it knows, so that every page carries its script. If your host has a cache of its own that Tidesight does not know, it tells you to empty it once.

= Can I bring my old statistics? =

Yes. Figures of Koko Analytics, Burst Statistics, Independent Analytics and WP Statistics are found by themselves: Tidesight > the property's settings > Import history, one click each. Google Analytics 4, Plausible and Matomo are on the same page.

= Where are my statistics kept? =

In a private folder with a random name in wp-content/uploads/tidesight, which your backups of the site include. Tidesight checks that nobody can download it. When you delete the plugin they stay, unless you choose otherwise in its settings.

= How do I count other websites too? =

Add a property in the dashboard: it gives you the line to paste in the other website's pages.

= Which files does it write outside its own folder? =

Only `wp-content/uploads/tidesight`, besides temporary files: in it, a private folder with a random name (`.ht.…`) holds your statistics, the plugin's settings for them, and its log.

= How does the dashboard work inside WordPress? =

It is a page of the plugin's own folder, shown in a frame so that its styles and WordPress's never meet. Nothing in it comes from another website. It asks for its figures through admin-ajax.php, and WordPress decides who may see them.

= Do my public statistics pages link to Tidesight? =

No, and they do not carry its name either. If you publish a property's statistics, the page names the location databases once you use them, as their licences ask.

== External services ==

Tidesight sends no visitor data anywhere. It contacts these services only once you switch on what needs them, and tells them nothing about your visitors:

* **ip-location-db on GitHub** (github.com/sapics/ip-location-db), when you allow "Countries and cities": your server downloads two free databases of cities, GeoLite2 data created by MaxMind, and one of countries, every two weeks. The downloads carry no information about your site besides your server's address. [GitHub's terms](https://docs.github.com/site-policy/github-terms/github-terms-of-service), [privacy statement](https://docs.github.com/site-policy/privacy-policies/github-general-privacy-statement).
* **DB-IP** (download.db-ip.com), with the same setting: your server downloads their free database of networks, [IP Geolocation by DB-IP](https://db-ip.com), every two weeks, in the same way. [Terms](https://db-ip.com/tos.php), [privacy policy](https://db-ip.com/privacy.php).
* **Google Search Console and Google Analytics**, when you connect them with a key you create: your server asks Google for your own reports. [Terms](https://developers.google.com/terms), [privacy policy](https://policies.google.com/privacy).
* **Bing Webmaster Tools**, when you connect it with your key: your server asks Microsoft for your own reports. [Terms](https://www.microsoft.com/servicesagreement), [privacy statement](https://privacy.microsoft.com/privacystatement).
* **Your own Matomo**, when you import its history: your server asks the address you type, with the token you give, for that website's reports. [Matomo's terms](https://matomo.org/terms/), [privacy policy](https://matomo.org/privacy-policy/), for those whose Matomo is in its cloud.

== Source code ==

All of it is public, at [github.com/tidesight-analytics/tidesight](https://github.com/tidesight-analytics/tidesight), under the MIT licence. This plugin is one program that also runs without WordPress, so parts of it are made from others by `python tools/build_wordpress.py --org`, which writes exactly this plugin:

* `includes/`, `assets/`, `tidesight.php`, `receive.php`, `hit.php`, `uninstall.php`: written for WordPress, in `wordpress/`.
* `engine/` and `Engine.php`: PHP translated from the Python of `server/python` by `tools/py2php`. It is readable, neither minified nor hidden; to change it, change the Python. It keeps the statistics in SQLite files of its own, which `$wpdb` cannot open: that is why it uses PDO, and only for them. `Engine.php`, which starts it, is in `server/php-app/`; `engine/core/updates.php` is written for WordPress, which installs new versions itself, in `wordpress/engine/`.
* `collector/`: from `server/php`.
* `tracker/build/`: minified from `tracker/src` by `npm ci` and `npm run build` in `tracker/`. `rrweb-record.js` is [rrweb](https://github.com/rrweb-io/rrweb) 2.1.7 (MIT).
* `dashboard/`: from the repository's `dashboard/`. `wordpress.html` is its `index.html` with three lines more, for the frame in wp-admin. `dashboard/vendor.mjs` fetches what is in `dashboard/vendor/`: the player of [rrweb](https://github.com/rrweb-io/rrweb) 2.1.7 (MIT), the fonts [Fraunces](https://github.com/undercasetype/Fraunces) and [IBM Plex](https://github.com/IBM/plex) (SIL Open Font License) from [Fontsource](https://github.com/fontsource/fontsource), and the outlines of countries from [world-atlas](https://github.com/topojson/world-atlas) (ISC; Natural Earth, public domain).

== Screenshots ==

1. The statistics, in WordPress
2. The summary on the WordPress dashboard
3. The current page's visits in the toolbar
4. The settings

== Changelog ==

= 1.6.0 =
* A replay plays at once, however long the visit, with controls of its own: what happened is marked on its track, pauses can be skipped, and the visit's events beside it lead to their moment.
* A recording has a size limit.

= 1.5.0 =
* A Storage page shows what each property takes on the disk, and deletes what is older than a day you choose: replays only, all recordings, or everything.

= 1.4.3 =
* Session replays no longer hold up the page: it is read a few milliseconds at a time. They start as soon as the page is there, on pages that never stop moving too.
* The canvas check is off unless you switch it on, and the other checks wait for a quiet moment.
* A visitor who leaves within the first seconds is counted.
* A new installation needs PHP 8.3, because PHP 8.2 gets no more security fixes. One that is there already goes on.

= 1.4.2 =
* Everything the plugin writes is in wp-content/uploads/tidesight. The small file that receives the visits is in the plugin's own folder, no longer in the website's. An installation of 1.4.1 is moved by itself, with its statistics.
* Tidesight's menu is at the end of WordPress's.

= 1.4.1 =
* The first version for WordPress.

The changes of every version are in the [release notes](https://github.com/tidesight-analytics/tidesight/releases).
