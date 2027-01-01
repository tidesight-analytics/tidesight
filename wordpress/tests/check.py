#!/usr/bin/env python3
"""Tries the plugin in a real WordPress, from activation to deletion, the way browsers and people use it.

    python tools/build_wordpress.py
    python wordpress/tests/check.py --url http://localhost:8080 --path /srv/wordpress --wp "wp" [--only cookies] [--keep]

--path is a WordPress made for tests: this activates and deletes the plugin, writes posts, and changes settings there. It
signs in as admin / admin-test (--user, --password). The plugin is copied from _wordpress/tidesight (--plugin). --wp is how
to run WP-CLI ("php wp-cli.phar"). --apache: the web server obeys .htaccess, so the private folder must be refused.
.github/workflows/tests.yml runs it on the oldest and newest PHP.
"""
from __future__ import annotations

import argparse
import base64
import html
import http.cookiejar
import io
import json
import os
import re
import shlex
import shutil
import subprocess
import sys
import tempfile
import time
import traceback
import urllib.error
import urllib.parse
import urllib.request
import zipfile

HERE = os.path.dirname(os.path.abspath(__file__))
CHROME = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36"
HELPER = """<?php
// Written by wordpress/tests/check.py: emails go to a file.
add_filter('pre_wp_mail', function ($no, $mail) {
    file_put_contents(WP_CONTENT_DIR . '/tidesight-mail.json', json_encode($mail) . "\\n", FILE_APPEND);
    return true;
}, 10, 2);
"""


class Browser:
    """Somebody with cookies."""

    def __init__(self, base: str) -> None:
        self.base = base.rstrip("/")
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))

    def ask(self, path: str, data: object = None, headers: dict | None = None, method: str | None = None) -> tuple:
        url = path if path.startswith("http") else self.base + path
        body = data.encode() if isinstance(data, str) else urllib.parse.urlencode(data).encode() if isinstance(data, (dict, list)) else data
        req = urllib.request.Request(url, data=body, method=method, headers={"User-Agent": CHROME, "Accept-Language": "en", **(headers or {})})
        try:
            with self.opener.open(req, timeout=90) as r:
                return r.status, r.headers, r.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as e:
            return e.code, e.headers, e.read().decode("utf-8", "replace")

    def page(self, path: str) -> str:
        status, _, text = self.ask(path)
        assert status == 200, "%s answered %d" % (path, status)
        return text

    def sign_in(self, user: str, password: str) -> "Browser":
        self.ask("/wp-login.php")
        self.ask("/wp-login.php", {"log": user, "pwd": password, "wp-submit": "Log In", "testcookie": "1"})
        assert any(c.name.startswith("wordpress_logged_in") for c in self.jar), "could not sign in as " + user
        return self


def pack(text: str) -> str:
    """As assets/api.js."""
    return base64.urlsafe_b64encode(text.encode()).decode().rstrip("=")


class Check:
    def __init__(self, a: argparse.Namespace) -> None:
        self.a = a
        self.url = a.url.rstrip("/")
        self.wp = shlex.split(a.wp, posix=os.name != "nt") + ["--path=" + a.path, "--url=" + self.url]
        self.folder = os.path.join(a.path, "wp-content", "plugins", "tidesight")
        self.mail = os.path.join(a.path, "wp-content", "tidesight-mail.json")
        self.uploads = os.path.join(a.path, "wp-content", "uploads")
        self.up = os.path.join(self.uploads, "tidesight")  # everything the plugin writes
        self._admin: Browser | None = None
        self._access: dict = {}

    # -- tools -------------------------------------------------------------------------------------------------------

    def cli(self, *args: str, ok: bool = True) -> str:
        r = subprocess.run(self.wp + list(args), capture_output=True, text=True, encoding="utf-8", errors="replace")
        assert not ok or r.returncode == 0, "wp %s: %s" % (" ".join(args)[:200], (r.stdout + r.stderr)[-1500:])
        return r.stdout + ("" if ok else r.stderr)

    def php(self, code: str) -> object:
        """What $code (PHP, with `return`) gives, through JSON."""
        out = self.cli("eval", "echo '@@' . json_encode((function () { %s })());" % code)
        assert "@@" in out, out[-1500:]
        return json.loads(out.rsplit("@@", 1)[1])

    def option(self) -> dict:
        got = self.php("return get_option('tidesight');")
        assert isinstance(got, dict)
        return got

    @property
    def admin(self) -> Browser:
        if self._admin is None:
            self._admin = Browser(self.url).sign_in(self.a.user, self.a.password)
        return self._admin

    def access(self, who: Browser | None = None) -> dict:
        page = (who or self.admin).page("/wp-admin/admin.php?page=tidesight")
        m = re.search(r"window\.tidesightAccess=(\{.*?\});\s*\n?//# sourceURL|window\.tidesightAccess=(\{.*\});", page)
        assert m, "the statistics page has no access data: " + page[:300]
        return json.loads(m.group(1) or m.group(2))

    def api(self, endpoint: str, query: dict | None = None, method: str = "GET", body: object = None, who: Browser | None = None,
            nonce: str | None = None) -> tuple:
        if nonce is None:
            if who is None:
                self._access = self._access or self.access()
            nonce = (self._access if who is None else self.access(who))["nonce"]
        q = urllib.parse.urlencode({k: json.dumps(v) if isinstance(v, (list, dict)) else v for k, v in (query or {}).items()})
        to = "/wp-admin/admin-ajax.php?action=tidesight&r=" + pack(endpoint + ("?" + q if q else "")) + ("&m=" + method if method != "GET" else "")
        data = None if method == "GET" else {"b": pack(json.dumps(body))}
        status, headers, text = (who or self.admin).ask(to, data, {"X-Tidesight-Nonce": nonce})
        inner = int(headers.get("X-Tidesight-Status") or 0)
        try:
            return inner or -status, json.loads(text)
        except ValueError:
            return inner or -status, text

    def config(self, page: str) -> dict:
        m = re.search(r"window\.tidesightConfig=(\{.*?\});", html.unescape(page))
        assert m, "no tag on the page"
        return json.loads(m.group(1))

    def beacon(self, path: str = "/", c: dict | None = None, ids: dict | None = None, name: str = "pageview", props: dict | None = None, ago: int = 0) -> tuple:
        """What the tracker sends for a view of the page at $path (made $ago seconds before: a batch that had to wait)."""
        c = c or self.config(Browser(self.url).page("/"))
        now = int(time.time() * 1000)
        event = {"t": name, "id": "e%x" % time.time_ns(), "ts": now - ago * 1000, "pid": "p%x" % time.time_ns(), "url": self.url + path, **(props or {})}
        body = {"v": 1, "site": c["site"], "sent": now, "lib": "ts.js/check", "events": [event], **(ids or {})}
        return Browser(self.url).ask(c["api"] + "collect&site=" + c["site"], {"b": pack(json.dumps(body)).replace("_", ".").replace("-", "_")}, {"Origin": "/".join(self.url.split("/")[:3]), "Referer": self.url + path})

    def work(self) -> None:
        self.cli("tidesight", "work", "--seconds=30")

    def views(self) -> int:
        status, d = self.api("overview", {"site": self.option()["site"], "period": "today"})
        assert status == 200, (status, d)
        return d["totals"]["pageviews"]

    # -- the checks, in this order -----------------------------------------------------------------------------------

    def check_activation(self) -> None:
        os.makedirs(os.path.join(self.a.path, "wp-content", "mu-plugins"), exist_ok=True)
        with open(os.path.join(self.a.path, "wp-content", "mu-plugins", "tidesight-test.php"), "w", encoding="utf-8") as fh:
            fh.write(HELPER)
        self.php("global $wp_rewrite; $wp_rewrite->set_permalink_structure('/%postname%/'); flush_rewrite_rules(false); return 1;")
        if self.a.apache and not os.path.exists(os.path.join(self.a.path, ".htaccess")):
            with open(os.path.join(self.a.path, ".htaccess"), "w", encoding="utf-8") as fh:
                fh.write("RewriteEngine On\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\n"
                         "RewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . /index.php [L]\n")
        out = self.cli("plugin", "activate", "tidesight")
        assert "Warning" not in out and "Notice" not in out, out
        o = self.option()
        assert re.fullmatch(r"site-data-[0-9a-f]{8}", o["name"]) and re.fullmatch(r"\.ht\.[0-9a-f]{32}", o["dir"]) and o["site"], o
        assert o["door"] == o["name"], o
        data = os.path.join(self.up, o["dir"])
        assert not [f for d in (self.a.path, self.uploads) for f in os.listdir(d) if f.startswith(("site-data-", o["dir"]))], "files outside uploads/tidesight"
        assert os.path.isfile(os.path.join(data, "tidesight.toml")) and os.path.isfile(os.path.join(data, "properties.json")), os.listdir(data)
        if self.a.apache:
            for f in ("private.txt", "tidesight.toml", "properties.json"):
                status = Browser(self.url).ask("/wp-content/uploads/tidesight/%s/%s" % (o["dir"], f))[0]
                assert status in (403, 404), "%s can be downloaded (%d)" % (f, status)

    def check_tag(self) -> None:
        page = Browser(self.url).page("/")
        c = self.config(page)
        assert c["cookieless"] == 1 and c["api"].startswith("/") and "/receive.php?" + self.option()["name"] + "=" in c["api"], c
        script = re.search(r"""<script[^>]+src=["']([^"']+/ts\.js[^"']*)["']""", page)
        assert script and "://" not in script.group(1), "no tracker script, or one that names the host: " + str(script)
        for f in (html.unescape(script.group(1)), c["api"] + "config.js&site=" + c["site"]):
            status, h, text = Browser(self.url).ask(f)
            assert status == 200 and "javascript" in h["Content-Type"], (f, status, h["Content-Type"])
        assert '"cookieless":true' in text.replace(" ", ""), text[:300]
        assert "tidesightConfig" not in self.admin.page("/"), "an administrator's visits are counted"
        assert "tidesight-bar" in self.admin.page("/") and "tidesight-bar" not in page
        status, _, page = Browser(self.url).ask("/nothing-is-here/")
        assert status == 404 and 'name="ts:status" content="404"' in page
        # What other plugins may pass on: nothing at all, or no name.
        assert self.php("return [Tidesight\\WP\\Tag::leave(null, 'tidesight'), Tidesight\\WP\\Tag::leave('<b>'), Tidesight\\WP\\Tag::here('/a.js')];") == [None, "<b>", "/a.js"]

    def check_visits(self) -> None:
        self.php("if (!get_page_by_path('hello-world', OBJECT, 'post')) { wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'hello-world', "
                 "'post_title' => 'Hello world!', 'post_content' => 'Welcome.']); } return 1;")
        before = self.views()
        for path in ("/", "/hello-world/", "/hello-world/"):
            status, _, text = self.beacon(path)
            assert status in (200, 202, 204), (status, text)
        self.work()
        assert self.views() == before + 3, (before, self.views())

    def check_who_may(self) -> None:
        site = self.option()["site"]
        self.cli("user", "delete", "ts-editor", "ts-reader", "--yes", ok=False)
        for user, role in (("ts-editor", "editor"), ("ts-reader", "subscriber")):
            self.cli("user", "create", user, user + "@example.com", "--role=" + role, "--user_pass=pass-" + user)
        assert self.api("overview", {"site": site}, nonce="wrong")[0] == 403
        assert Browser(self.url).ask("/wp-admin/admin-ajax.php?action=tidesight&r=" + pack("sites"))[0] == 400
        editor = Browser(self.url).sign_in("ts-editor", "pass-ts-editor")
        assert self.api("overview", {"site": site}, who=editor)[0] == 200
        assert self.api("property", {"site": site}, "PUT", {"name": "Changed by an editor"}, who=editor)[0] in (401, 403, 404)
        assert editor.ask("/wp-admin/admin.php?page=tidesight-settings")[0] == 403
        reader = Browser(self.url).sign_in("ts-reader", "pass-ts-reader")
        assert reader.ask("/wp-admin/admin.php?page=tidesight")[0] == 403
        nonce = self.php("wp_set_current_user(get_user_by('login', 'ts-reader')->ID); return wp_create_nonce('tidesight');")
        assert self.api("overview", {"site": site}, who=reader, nonce=str(nonce))[0] == 403
        assert "tidesight-bar" not in reader.page("/") and "tidesightConfig" in reader.page("/")

    def form(self, **changes: object) -> str:
        """Saves the settings page with some fields changed, as its button does."""
        page = self.admin.page("/wp-admin/admin.php?page=tidesight-settings")
        page = page[page.index('action="options.php"'):page.index('name="submit"')]
        fields = []
        for tag in re.findall(r"<input[^>]+>", page):
            at = dict((k, html.unescape(v)) for k, v in re.findall(r'(\w+)=["\']([^"\']*)["\']', tag))
            if "name" not in at or " disabled" in tag:
                continue
            key = at["name"].replace("tidesight[", "").rstrip("]").replace("][", "")
            if key in changes:
                continue
            if at.get("type") in ("checkbox", "radio") and not re.search(r"\schecked", tag):
                continue
            fields.append((at["name"], at.get("value", "")))
        for key, value in changes.items():
            for v in value if isinstance(value, list) else [value] if value else []:
                fields.append(("tidesight[%s]%s" % (key, "[]" if isinstance(value, list) else ""), str(v)))
        status, _, page = self.admin.ask("/wp-admin/options.php", fields)
        assert status == 200 and "Settings saved" in page, (status, re.sub(r"<[^>]+>", " ", page)[:500])
        return page

    def check_dashboard(self) -> None:
        self._access = self._access or self.access()
        page = self.admin.page("/wp-admin/admin.php?page=tidesight")
        m = re.search(r'<iframe id="tidesight"[^>]*data-src="([^"]+)"', page)
        assert m, "no frame on the statistics page"
        status, _, text = Browser(self.url).ask(html.unescape(m.group(1)).split("#")[0])
        assert status == 200 and "frame.js" in text and self._access["nonce"] not in text, status  # the page alone knows nothing
        policy = self.access()["policy"]  # set by assets/frame.js
        assert "default-src" in policy and "object-src 'none'" in policy and "'unsafe-eval'" not in policy, policy
        # A file, here an export of Plausible, goes to Tidesight through WordPress as a file.
        z = io.BytesIO()
        with zipfile.ZipFile(z, "w") as f:
            f.writestr("imported_visitors_20250101_20250102.csv", "date,visitors,pageviews,bounces,visits,visit_duration\n2025-01-01,7,12,3,8,400\n2025-01-02,5,6,2,5,90\n")
        body = b'--x1y2\r\nContent-Disposition: form-data; name="f"; filename="export.zip"\r\nContent-Type: application/zip\r\n\r\n' + z.getvalue() + b"\r\n--x1y2--\r\n"
        site = self.option()["site"]
        status, headers, text = self.admin.ask("/wp-admin/admin-ajax.php?action=tidesight&m=POST&r=" + pack("history_upload?site=" + site), body,
                                               {"X-Tidesight-Nonce": self._access["nonce"], "Content-Type": "multipart/form-data; boundary=x1y2"})
        assert headers.get("X-Tidesight-Status") in ("200", "201"), (status, headers.get("X-Tidesight-Status"), text[:400])
        self.work()
        s = self.api("overview", {"site": site, "from": "2025-01-01", "to": "2025-01-02"})
        assert s[0] == 200 and s[1]["totals"]["pageviews"] == 18, s
        jobs = self.api("history", {"site": site})[1]["jobs"]
        assert self.api("history", {"site": site, "id": jobs[0]["id"]}, "DELETE")[0] == 200

    def check_settings(self) -> None:
        site = self.option()["site"]
        self.form(cookies="always", skip=["editor"], bar=0, report="weekly", report_to="one@example.com two@example.com")
        o = self.option()
        assert o["cookies"] == "always" and o["skip"] == ["editor"] and o["bar"] is False and o["widget"] is True and o["report_to"] == "one@example.com, two@example.com", o
        assert self.api("property", {"site": site})[1]["privacy"]["cookieless"] is False
        page = self.admin.page("/")
        assert "cookieless" not in self.config(page) and "tidesight-bar" not in page, "settings not applied"
        # The same switch in the dashboard: the plugin follows it.
        assert self.api("property", {"site": site}, "PUT", {"privacy": {"cookieless": True}})[0] == 200
        assert self.option()["cookies"] == "never" and self.config(self.admin.page("/")).get("cookieless") == 1
        self.form(cookies="consent", skip=["administrator", "editor"], bar=1, report="never", report_to="")
        page = Browser(self.url).page("/")
        assert "wp_has_consent" in page and self.config(page)["cookieless"] == 1

    def check_title(self) -> None:
        named = lambda: self.php("return [get_option('blogname'), \\Tidesight\\WP\\Stats::ask('GET', 'property', ['site' => \\Tidesight\\WP\\Store::get('site')])['name']];")
        before = named()
        assert before[0] == before[1], before
        try:
            self.php("update_option('blogname', 'Fish &amp; Chips'); return 1;")
            assert named()[1] == "Fish & Chips", named()
            self.php("\\Tidesight\\WP\\Stats::ask('PUT', 'property', ['site' => \\Tidesight\\WP\\Store::get('site')], ['name' => 'Mine']); return 1;")
            self.php("update_option('blogname', 'Something else'); return 1;")
            assert named()[1] == "Mine", named()  # a name of its own stays
        finally:
            self.php(f"update_option('blogname', {json.dumps(before[0])}); \\Tidesight\\WP\\Stats::ask('PUT', 'property', ['site' => \\Tidesight\\WP\\Store::get('site')], ['name' => {json.dumps(before[0])}]); return 1;")

    def check_posts(self) -> None:
        # One that nobody saw, and that somebody edits: WordPress keeps the time with it, a large number.
        unseen = self.php("delete_transient('tidesight_synced'); \\Tidesight\\WP\\Posts::sync(5); $id = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', "
                          "'post_name' => 'unseen', 'post_title' => 'Unseen']); update_post_meta($id, '_edit_lock', time() . ':1'); return $id;")
        try:
            for order in ("desc", "asc"):
                page = self.admin.page("/wp-admin/edit.php?orderby=tidesight&order=" + order)
                cells = re.findall(r'''class=["']tidesight column-tidesight["'][^>]*><a[^>]*>([\d,.]+)</a></td>''', page)
                views = [int(re.sub(r"\D", "", x)) for x in cells]
                assert len(views) > 1 and max(views) > 1 and views == sorted(views, reverse=order == "desc"), (order, cells)
        finally:
            self.php(f"wp_delete_post({unseen}, true); return 1;")
        # Visited before it was there, then published at its time.
        assert self.beacon("/later/")[0] in (200, 204)
        self.work()
        seen = self.php("$id = wp_insert_post(['post_type' => 'post', 'post_status' => 'future', 'post_name' => 'later', 'post_title' => 'Later', 'post_date' => '2099-01-01 00:00:00']); "
                        "$views = function () use ($id) { delete_transient('tidesight_synced'); \\Tidesight\\WP\\Posts::sync(5); return get_post_meta($id, '_tidesight_views', true); }; "
                        "$before = $views(); wp_publish_post($id); $after = $views(); wp_delete_post($id, true); return [$before, $after];")
        assert seen[0] == "" and int(seen[1]) > 0, seen
        out = self.php("return [do_shortcode('[tidesight_popular views=yes]'), do_blocks('<!-- wp:tidesight/popular {\"count\":3} /-->')];")
        assert isinstance(out, list) and all("hello-world" in x for x in out), out

    def check_report(self) -> None:
        assert self.beacon("/", ago=86400)[0] in (200, 202, 204)  # the report ends yesterday
        self.work()
        if os.path.exists(self.mail):
            os.remove(self.mail)
        assert self.php("return \\Tidesight\\WP\\Report::send('weekly', 'someone@example.com');") is True
        with open(self.mail, encoding="utf-8") as fh:
            mail = json.loads(fh.readline())
        assert mail["to"] == ["someone@example.com"] and "visitors on" in mail["subject"] and "admin.php?page=tidesight" in mail["message"], mail
        assert "Home page" in mail["message"] or "Hello world!" in mail["message"], mail  # by their titles, not their addresses

    def check_abilities(self) -> None:
        got = self.php("""if (!function_exists('wp_get_ability')) { return 'none'; } wp_set_current_user(1); $out = [];
            foreach (['get-overview' => [], 'get-breakdown' => ['dimension' => 'page'], 'get-realtime' => [], 'get-goals' => []] as $n => $in) {
                $r = wp_get_ability('tidesight/' . $n)->execute($in); $out[$n] = is_wp_error($r) ? $r->get_error_message() : array_keys($r); }
            wp_set_current_user(0); $r = wp_get_ability('tidesight/get-overview')->execute([]); $out['nobody'] = is_wp_error($r); return $out;""")
        assert got == "none" or (isinstance(got, dict) and "totals" in got["get-overview"] and "rows" in got["get-breakdown"]
                                 and isinstance(got["get-realtime"], list) and "goals" in got["get-goals"] and got["nobody"] is True), got

    def check_command(self) -> None:
        assert "pageviews" in self.cli("tidesight", "stats")
        assert "/hello-world/" in self.cli("tidesight", "stats", "page", "--days=7", "--limit=1000", "--format=csv")
        out = self.cli("tidesight", "status", ok=False)
        assert "Error" not in out and (not self.a.apache or "Warning" not in out), out

    def check_health(self) -> None:
        got = self.php("$t = \\Tidesight\\WP\\Health::tests(['direct' => []]); return array_map(function ($x) { return call_user_func($x['test'])['status']; }, $t['direct']);")
        assert isinstance(got, dict) and got["tidesight_works"] == "good" and got["tidesight_visits"] == "good" and got["tidesight_jobs"] == "good", got
        assert not self.a.apache or got["tidesight_private"] == "good", got

    def check_public_page(self) -> None:
        site = self.option()["site"]
        to = "/%s/share/%s/" % (self.option()["name"], site)
        self.api("property", {"site": site}, "PUT", {"public": False})  # it is after an earlier run
        got = Browser(self.url).ask(to)
        assert got[0] == 404, got[:1]
        status, d = self.api("property", {"site": site}, "PUT", {"public": True})
        assert status == 200, (status, d)
        status, _, page = Browser(self.url).ask(to)
        assert status == 200 and "<script" in page, (status, page[:200])
        files = re.findall(r'(?:src|href)="([^"#]+\.(?:js|css))"', page)
        assert files
        for f in files:
            assert Browser(self.url).ask(urllib.parse.urljoin(self.url + to, f))[0] == 200, f
        status, _, text = Browser(self.url).ask(to + "api/overview?period=7d")
        assert status == 200 and "totals" in text, (status, text[:200])
        assert Browser(self.url).ask(to + "api/sessions?period=7d")[0] in (403, 404)
        status, _, text = Browser(self.url).ask(to + "api/sites")
        assert status == 200 and "repository" not in json.loads(text), "a public page links to Tidesight without being asked: " + text[:200]
        assert Browser(self.url).ask(to + "api/overview?period=7d", {}, method="POST")[0] == 405

    def check_services(self) -> None:
        """Requests to others go through WordPress, only once somebody allowed them, and to no one the readme does not name."""
        ask = ("$to = []; add_filter('pre_http_request', function ($no, $args, $url) use (&$to) { $to[] = wp_parse_url($url, PHP_URL_HOST); return new WP_Error('no', 'not now'); }, 10, 3);"
               "\\Tidesight\\WP\\Stats::run(function () { \\Tidesight\\App\\Engine::modules(['tidesight.jobs', 'tidesight.updates']); $c = \\Tidesight\\config\\load(\\Tidesight\\WP\\Store::config());"
               " %s });"
               "return [array_values(array_unique($to)), (string)(get_transient('tidesight_error')['text'] ?? '')];")
        cron = "if (\\Tidesight\\jobs\\geo_refresh_due($c)) { \\Tidesight\\jobs\\geo_refresh($c); } \\Tidesight\\updates\\check($c);"
        assert self.php(ask % cron) == [[], ""], "somebody is asked although nothing was allowed"
        due = ("$f = \\Tidesight\\WP\\Store::config(); $was = file_get_contents($f); file_put_contents($f, str_replace('geo_refresh_days = 0', 'geo_refresh_days = 14', $was)); @unlink(dirname($f) . '/geo-update.json');"
               " \\Tidesight\\jobs\\cmd_cron(\\Tidesight\\config\\load($f), (object)['max_seconds' => 5.0, 'offline' => %s]); file_put_contents($f, $was);")
        assert self.php(ask % due % "true") == [[], ""], "the jobs that run without WordPress ask somebody"
        assert self.php(ask % due % "false")[0], "nobody is asked for the location databases"
        got = self.php(ask % "\\Tidesight\\jobs\\geo_refresh($c);")
        assert isinstance(got, list) and sorted(got[0]) == ["download.db-ip.com", "github.com"], got
        with open(os.path.join(HERE, "..", "readme.txt"), encoding="utf-8") as fh:
            named = fh.read().split("== External services ==")[1].split("\n== ")[0]
        assert all(host in named for host in got[0]), "the readme does not say who is asked"

    def check_without_receive(self) -> None:
        """Where receive.php cannot run, WordPress receives the visits; a host that lets it run again is noticed."""
        o = self.option()
        before = self.views()
        at = os.path.join(self.folder, "receive.php")
        with open(at, "rb") as f:
            ours = f.read()
        look = "delete_transient('tidesight_door'); \\Tidesight\\WP\\Setup::door_again(); return 1;"
        for unknown in ("site-data-00000000=health", "site-data-00000000.7=collect", "../../../wp-config.php", o["name"] + ".9=health", ""):
            assert Browser(self.url).ask("/wp-content/plugins/tidesight/receive.php?" + unknown)[0] == 503, unknown
        try:
            with open(at, "wb") as f:
                f.write(b"<?php http_response_code(403);")
            time.sleep(3)  # PHP keeps the old one for two seconds
            self.php(look)
            assert self.option()["door"] == "", self.option()
            c = self.config(Browser(self.url).page("/"))
            assert c["api"].endswith("/?" + o["name"] + "="), c
            assert self.beacon("/", c)[0] in (200, 202, 204)
            self.work()
            assert self.views() == before + 1
        finally:
            with open(at, "wb") as f:
                f.write(ours)
            time.sleep(3)
        self.php("\\Tidesight\\WP\\Store::set(['refused' => true]); " + look)
        assert self.option()["door"] == "", "what a browser found was forgotten"
        self.php("\\Tidesight\\WP\\Store::set(['refused' => false]); " + look)
        assert self.option()["door"] == o["name"], self.option()

    def check_from_1_4_1(self) -> None:
        """Version 1.4.1 kept its folder in the uploads folder itself, a copy of its scripts next to it, and a file in the website's
        folder. The next page puts the first in its place, with everything in it, and deletes the others."""
        o = self.option()
        views = self.views()
        old, new, door, scripts = (os.path.join(d, n) for d, n in ((self.uploads, o["dir"]), (self.up, o["dir"]), (self.a.path, o["name"] + ".php"), (self.uploads, o["name"])))
        foreign = os.path.join(self.a.path, "site-data-00000000.php")
        for _ in range(20):  # Windows moves no folder while the web server's PHP has a file of it open
            try:
                os.rename(new, old)
                break
            except PermissionError:
                time.sleep(1)
        else:
            assert os.name == "nt", "the folder cannot be moved"
            print("      from 1 4 1: not tried, the web server's PHP keeps the statistics open: restart it, then --only from", flush=True)
            return
        try:
            for blog, path in ((1, door), (7, foreign)):
                with open(path, "w", encoding="utf-8", newline="\n") as fh:
                    fh.write("<?php\n// For site %d of this WordPress.\n// __DIR__ . '/wp-content/uploads/%s'\n" % (blog, o["dir"]))
            os.makedirs(os.path.join(scripts, "ts"))
            for f in ("main.js", "events.js", os.path.join("ts", "perf.js")):
                with open(os.path.join(scripts, f), "w", encoding="utf-8") as fh:
                    fh.write("//")
            self.php("\\Tidesight\\WP\\Store::set(['version' => '1.4.1', 'at' => '%s']); return 1;" % old.replace("\\", "/"))
            Browser(self.url).page("/")
            self.admin.page("/wp-admin/")
            now = self.option()
            assert [now[k] for k in ("dir", "name", "site")] == [o[k] for k in ("dir", "name", "site")] and now["at"].endswith("/uploads/tidesight/" + o["dir"]), now
            assert os.path.isfile(os.path.join(new, "events.db")) and not os.path.exists(old), "the statistics did not move"
            assert not os.path.exists(door) and not os.path.exists(scripts) and os.path.exists(foreign)
            c = self.config(Browser(self.url).page("/"))
            for api in (c["api"], "/%s.php?r=" % o["name"]):  # the second: a page that was open during the update
                assert self.beacon("/", dict(c, api=api))[0] in (200, 202, 204), api
            self.work()
            assert self.views() == views + 2
        finally:
            os.remove(foreign)

    def check_old_php(self) -> None:
        """This PHP, taken for one that is older than Tidesight asks for: everything goes on, and wp-admin says what to do. For
        one that cannot read the plugin's files: the website and wp-admin work, the reason is said there, nothing else runs."""
        at = os.path.join(self.a.path, "wp-content", "plugins", "tidesight", "collector", "requires.php")
        with open(at, encoding="utf-8") as fh:
            text = fh.read()
        old = re.sub(r"PHP_(MIN|RUNS) = '[^']+'", r"PHP_\1 = '98.0'", text)
        aged = re.sub(r"PHP_MIN = '[^']+'", "PHP_MIN = '98.0'", text)
        doors = [a % self.option()["name"] for a in ("/?%s=health", "/wp-content/plugins/tidesight/receive.php?%s=health")]
        answers = lambda: [Browser(self.url).ask(d)[0] for d in doors]  # noqa: E731
        assert old != text and answers() == [200, 200]
        why, advice = "Tidesight needs PHP 98.0 or later", "choose PHP 98.0 or later"  # and "Leave Tidesight activated until then"
        try:
            with open(at, "w", encoding="utf-8", newline="\n") as fh:
                fh.write(aged)
            time.sleep(3)
            admin = self.admin.ask("/wp-admin/")[2]
            assert advice in admin and why not in admin and "notice-warning" in admin and "Leave Tidesight activated until then" in admin
            assert "tidesight" in Browser(self.url).ask("/")[2].lower() and answers() == [200, 200]
            with open(at, "w", encoding="utf-8", newline="\n") as fh:
                fh.write(old)
            time.sleep(3)  # PHP looks at a file again after two seconds
            status, _, page = Browser(self.url).ask("/")
            assert status == 200 and "tidesight" not in page.lower(), (status, page[:300])
            assert why in self.admin.ask("/wp-admin/")[2]
            for d in doors:
                status, _, body = Browser(self.url).ask(d)
                assert status == 503 and body.startswith(why), (d, status, body[:300])
        finally:
            with open(at, "w", encoding="utf-8", newline="\n") as fh:
                fh.write(text)
            time.sleep(3)
        page = self.admin.ask("/wp-admin/")[2]
        assert why not in page and advice not in page and answers() == [200, 200]
        if os.path.exists(os.path.join(os.path.dirname(at), "..", "includes", "Updates.php")):  # a new version that needs a newer PHP waits
            got = self.php("""require_once ABSPATH . 'wp-admin/includes/file.php'; $d = get_temp_dir() . 'tidesight-new/'; wp_mkdir_p($d);
                file_put_contents($d . 'tidesight.php', str_replace('Requires PHP: ', 'Requires PHP: 9', file_get_contents(TIDESIGHT_FILE)));
                $r = \\Tidesight\\WP\\Updates::fits($d, '', null, ['plugin' => plugin_basename(TIDESIGHT_FILE)]); $o = \\Tidesight\\WP\\Updates::fits($d, '', null, ['plugin' => 'other/other.php']);
                unlink($d . 'tidesight.php'); rmdir($d); return [is_wp_error($r) ? $r->get_error_message() : $r, $o === $d];""")
            assert re.search(r"needs PHP 98\.\d+ or later", got[0]) and got[1] is True, got

    def check_an_update(self) -> None:
        """A new version of the files: the next page prepares the site again and keeps everything."""
        before = self.option()
        self.php("\\Tidesight\\WP\\Store::set(['version' => '0.0.1']); return 1;")
        views = self.views()
        Browser(self.url).page("/")
        after = self.option()
        assert after["version"] == before["version"] and after["site"] == before["site"] and views > 0

    def check_off_and_on(self) -> None:
        before = self.option()
        views = self.views()
        self.cli("plugin", "deactivate", "tidesight")
        assert "tidesightConfig" not in Browser(self.url).page("/")
        assert Browser(self.url).ask("/wp-content/plugins/tidesight/receive.php?%s=health" % before["door"])[0] == 503, "it still takes visits"
        self.cli("plugin", "activate", "tidesight")
        after = self.option()
        assert (after["site"], after["name"], after["dir"], after["door"]) == (before["site"], before["name"], before["dir"], before["door"]), after
        assert self.views() == views

    def check_whose_folder(self) -> None:
        """A website finds its statistics again when its database was restored, and a copy of a website keeps off the original's."""
        o = self.option()
        up = self.up
        prepare = "\\Tidesight\\WP\\Store::forget(); return \\Tidesight\\WP\\Setup::prepare(true);"
        assert self.php("delete_option('tidesight'); " + prepare) is True
        again = self.option()
        assert [again[k] for k in ("dir", "site", "name")] == [o[k] for k in ("dir", "site", "name")], again

        original = tempfile.mkdtemp(prefix="tidesight-original-")
        theirs = os.path.join(original, ".ht." + "0" * 32)
        os.makedirs(theirs)
        os.makedirs(os.path.join(original, "wp-includes"))
        for f in (os.path.join(theirs, "properties.json"), os.path.join(theirs, "events.db")):
            with open(f, "w", encoding="utf-8") as fh:
                fh.write("theirs")
        mark = ("file_put_contents('%s/website.json', json_encode(['website' => \\Tidesight\\WP\\Store::real('%s'), 'folder' => \\Tidesight\\WP\\Store::real('%s'), "
                "'blog' => 1, 'home' => '%s', 'databases' => [%s]])); ")
        same, other = "\\Tidesight\\WP\\Store::database()", "'another'"
        here = re.sub(r"^https?://(www\.)?", "", self.url.rstrip("/").lower())
        path = theirs.replace("\\", "/")
        mine = os.path.join(up, o["dir"]).replace("\\", "/")
        fresh = ".ht." + "f" * 32
        made = {fresh}
        try:
            # Its database came with it, so with the original's paths; its uploads did not.
            self.php(mark % (path, original.replace("\\", "/"), path, "theirs.example", other) + "\\Tidesight\\WP\\Store::set(['dir' => '%s', 'at' => '%s', 'version' => '']); return 1;" % (fresh, path))
            assert self.php(prepare) is True
            now = self.option()
            assert now["dir"] == fresh and now["at"].endswith(fresh) and now["site"], now
            assert sorted(os.listdir(theirs)) == ["events.db", "properties.json", "website.json"]
            again = ("\\Tidesight\\WP\\Store::set(['dir' => '%s', 'at' => '%s', 'site' => '%s', 'name' => '%s', 'version' => '']); return 1;"
                     % (o["dir"], mine, o["site"], o["name"]))
            # The host puts each version of the website in a new folder, keeps the last ones, and the uploads stay where they are:
            # with another address in the same go, or another database.
            for home, base in (("theirs.example", same), (here, other)):
                self.php(mark % (mine, original.replace("\\", "/"), mine, home, base) + again)
                assert self.php(prepare) is True
                now = self.option()
                assert now["dir"] == o["dir"] and now["site"] == o["site"], (home, base, now)
            # The tables were given another prefix one day, and the address changed on another.
            self.php(mark % (mine, "' . ABSPATH . '", mine, here, other) + again)
            self.php("\\Tidesight\\WP\\Store::set(['databases' => ['another'], 'version' => \\Tidesight\\WP\\Store::version()]); return 1;")
            assert self.php(prepare) is True
            moved = os.path.join(up, o["dir"], "website.json")
            with open(moved, encoding="utf-8") as fh:
                said = json.load(fh)
            assert len(said["databases"]) == 2 and said["databases"][0] == "another", said
            with open(moved, "w", encoding="utf-8") as fh:
                json.dump(dict(said, home="old.example"), fh)
            self.php("\\Tidesight\\WP\\Store::set(['version' => '']); return 1;")
            assert self.php(prepare) is True and self.option()["dir"] == o["dir"], self.option()
            # Its uploads folder is the original's; or both are in one folder, and wp-config.php tells them apart by their address.
            for website in (original.replace("\\", "/"), "' . ABSPATH . '"):
                self.php(mark % (mine, website, mine, "theirs.example", other) + again)
                before = {f: os.path.getmtime(os.path.join(up, o["dir"], f)) for f in ("properties.json", "tidesight.toml", "website.json")}
                assert self.php(prepare) is True
                now = self.option()
                made.add(now["dir"])
                assert now["dir"] not in (o["dir"], ""), (website, now)
                assert before == {f: os.path.getmtime(os.path.join(up, o["dir"], f)) for f in before}
        finally:
            self.php(mark % (mine, "' . ABSPATH . '", mine, here, same) + "\\Tidesight\\WP\\Store::set(%s); return \\Tidesight\\WP\\Setup::prepare(true);"
                     % ("['dir' => '%s', 'at' => '%s', 'site' => '%s', 'name' => '%s', 'version' => '']" % (o["dir"], mine, o["site"], o["name"])))
            for d in made - {o["dir"]}:
                shutil.rmtree(os.path.join(up, d), ignore_errors=True)
            shutil.rmtree(original, ignore_errors=True)
        back = self.option()
        assert [back[k] for k in ("dir", "site", "name", "door")] == [o[k] for k in ("dir", "site", "name", "door")], back
        assert self.views() > 0

    def check_deletion(self) -> None:
        o = self.option()
        self.cli("plugin", "deactivate", "tidesight")
        self.cli("plugin", "uninstall", "tidesight")
        assert os.path.isfile(os.path.join(self.up, o["dir"], "properties.json")), "the statistics are gone"
        assert not os.path.exists(self.folder)
        self.copy()
        self.cli("plugin", "activate", "tidesight")
        assert [self.option()[k] for k in ("site", "name")] == [o["site"], o["name"]], "the statistics were not found again"
        self.php("\\Tidesight\\WP\\Store::set(['erase' => true]); return 1;")
        self.cli("plugin", "deactivate", "tidesight")
        self.cli("plugin", "uninstall", "tidesight")
        assert self.gone(os.path.join(self.up, o["dir"])) and (not os.path.exists(self.up) or os.listdir(self.up) != ["index.php"])
        left = self.php("global $wpdb; return $wpdb->get_col(\"SELECT option_name FROM $wpdb->options WHERE option_name LIKE '%tidesight%'\");")
        assert left == [], left
        assert self.php("global $wpdb; return (int)$wpdb->get_var(\"SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key LIKE '%tidesight%'\");") == 0

    @staticmethod
    def gone(folder: str) -> bool:
        """Windows keeps a database that the web server's PHP still has open; elsewhere everything goes."""
        return not os.path.exists(folder) or os.name == "nt" and all(f.startswith("events.db") for f in os.listdir(folder))

    # -- the run -----------------------------------------------------------------------------------------------------

    def copy(self) -> None:
        if os.path.isdir(self.folder):
            shutil.rmtree(self.folder)
        shutil.copytree(self.a.plugin, self.folder)

    def run(self) -> int:
        names = [n for n in vars(Check) if n.startswith("check_")]
        if self.a.only:
            names = [n for n in names if any(n[6:].startswith(o) for o in self.a.only.split(","))]
        else:
            self.cli("plugin", "deactivate", "tidesight", ok=False)
            self.php("delete_option('tidesight'); return 1;")
            self.copy()
        if self.a.keep:
            names = [n for n in names if n != "check_deletion"]
        log = os.path.join(self.a.path, "wp-content", "debug.log")
        size = os.path.getsize(log) if os.path.exists(log) else 0
        failed = 0
        for n in names:
            t = time.time()
            try:
                getattr(self, n)()
                print("ok    %-20s %5.1f s" % (n[6:].replace("_", " "), time.time() - t), flush=True)
            except Exception as e:  # every check is told apart; the run goes on
                failed += 1
                where = traceback.extract_tb(e.__traceback__)
                line = [f for f in where if f.filename == __file__][-1]
                ours = [f for f in where if f.name.startswith("check_")]
                print("FAIL  %-20s line %s: %s\n      %s" % (n[6:].replace("_", " "), "/".join(str(f.lineno) for f in ours + [line]), ours[-1].line if ours else line.line, str(e)[:1500]), flush=True)
        if os.path.exists(log):
            with open(log, encoding="utf-8", errors="replace") as fh:
                fh.seek(size)
                ours = [x.rstrip() for x in fh if "idesight" in x]
            if ours:
                failed += 1
                print("FAIL  PHP's log:\n      " + "\n      ".join(ours[:20]))
        print("%d checks, %d failed" % (len(names), failed))
        return 1 if failed else 0


def options(about: str | None) -> argparse.ArgumentParser:
    ap = argparse.ArgumentParser(description=about, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--url", required=True)
    ap.add_argument("--path", required=True)
    ap.add_argument("--wp", default="wp")
    ap.add_argument("--plugin", default=os.path.join(os.path.dirname(os.path.dirname(HERE)), "_wordpress", "tidesight"))
    ap.add_argument("--user", default="admin")
    ap.add_argument("--password", default="admin-test")
    ap.add_argument("--apache", action="store_true")
    ap.add_argument("--only", help="only these checks (the start of their names, separated by commas), on the plugin as it is there")
    ap.add_argument("--keep", action="store_true", help="leave the plugin active at the end")
    return ap


def main() -> int:
    return Check(options(__doc__).parse_args()).run()


if __name__ == "__main__":
    sys.exit(main())
