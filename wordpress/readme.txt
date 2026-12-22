=== Tidesight Analytics ===
Contributors: erwinmayer
Tags: analytics, statistics, stats, privacy, heatmap
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.2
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
* Loads after your page, in about 9 KB. Visits are received by one small file that does not load WordPress
* Keeps its statistics in files of its own, so your WordPress database stays small
* Counts orders and carts in WooCommerce, with their amounts
* Counts messages sent with Contact Form 7, WPForms, Gravity Forms, Elementor, Fluent Forms, Ninja Forms, Formidable and Forminator
* Checks itself in Site Health, and can write to you when visits stop arriving
* Does not count administrators and editors, unless you want it to
* Multisite, WP-CLI (`wp tidesight stats`) and the Abilities API, for AI assistants, are supported

**Privacy**

Out of the box, Tidesight keeps nothing in your visitors' browsers and shortens their IP addresses. If you have a consent banner that supports the WP Consent API, Tidesight can recognise the visitors who accept, and still count the others without cookies. A suggested text for your privacy policy is in Settings > Privacy.

**Not only for WordPress**

Tidesight is free software (MIT). The same program runs without WordPress, on any host with Python or PHP: [source code and documentation](https://github.com/tidesight-analytics/tidesight), [live demo](https://tidesight-analytics.github.io/demo/).

== Installation ==

1. In WordPress, open Plugins > Add New, search for "Tidesight Analytics", then click Install Now and Activate. (With a downloaded zip: Plugins > Add New > Upload Plugin.)
2. Open Tidesight in the menu. The first visit appears there within seconds.

Visits of administrators and editors are not counted: to see one arrive, open your site in a private window.

== Frequently Asked Questions ==

= Will it work with my host? =

It needs PHP 8.2 or later with SQLite, which nearly every host offers. Older versions of PHP get no more security fixes, and Tidesight does not run on them: choose a newer one in your host's control panel. It checks when you activate it, and tells you what is missing if anything is.

= Does it slow my site down? =

The script loads after your page and never holds it back. Visits go to a small file that answers in a few milliseconds without loading WordPress, and reports are prepared apart from your visitors' requests.

= Do I need a cookie banner? =

With the setting it comes with, Tidesight stores nothing in the browser and shortens IP addresses. Whether you must inform or ask your visitors depends on your country and on what you switch on: have a look at the privacy text it suggests, and at your local rules.

= I use a cache plugin. Do I have to do anything? =

No. When it is activated, Tidesight empties the caches it knows, so that every page carries its script. If your host has a cache of its own that Tidesight does not know, it tells you to empty it once.

= Can I bring my old statistics? =

Yes. Figures of Koko Analytics, Burst Statistics, Independent Analytics and WP Statistics are found by themselves: Tidesight > the property's settings > Import history, one click each. Google Analytics 4, Plausible and Matomo are on the same page.

= Where are my statistics kept? =

In a private folder with a random name in wp-content/uploads, which your backups of the site include. Tidesight checks that nobody can download it. When you delete the plugin they stay, unless you choose otherwise in its settings.

= How do I count other websites too? =

Add a property in the dashboard: it gives you the line to paste in the other website's pages.

= Where is the source of the minified scripts? =

In the public repository: https://github.com/tidesight-analytics/tidesight, in tracker/src. `npm run build` in tracker/ makes them. The PHP in engine/ is made from server/python by tools/build_wordpress.py.

== External services ==

Tidesight sends no visitor data anywhere. It contacts these services only once you switch on what needs them:

* **ip-location-db on GitHub** (github.com/sapics/ip-location-db), when you allow "Countries and cities": your server downloads free location databases, every two weeks. They contain GeoLite2 data created by MaxMind and [IP Geolocation by DB-IP](https://db-ip.com). [GitHub's terms](https://docs.github.com/site-policy/github-terms/github-terms-of-service), [privacy statement](https://docs.github.com/site-policy/privacy-policies/github-general-privacy-statement).
* **Google Search Console and Google Analytics**, when you connect them with a key you create: your server asks Google for your own reports. [Terms](https://developers.google.com/terms), [privacy policy](https://policies.google.com/privacy).
* **Bing Webmaster Tools**, when you connect it with your key: your server asks Microsoft for your own reports. [Terms](https://www.microsoft.com/servicesagreement), [privacy statement](https://privacy.microsoft.com/privacystatement).

== Screenshots ==

1. The statistics, in WordPress
2. The summary on the WordPress dashboard
3. The current page's visits in the toolbar
4. The settings

== Changelog ==

The changes of each version are in its [release notes](https://github.com/tidesight-analytics/tidesight/releases).
