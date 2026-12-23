#!/usr/bin/env python3
"""Tries the PHP edition as people use it: unpack the zip, open it, make an account, add a website, get a visit, update.

    python tools/build_php.py
    python server/php-app/tests/check.py --php php [--zip _php/tidesight-php.zip] [--only update]

It starts its own web server (php -S) in a temporary folder, and a stand-in for GitHub that publishes version 99.0.0.
"""
from __future__ import annotations

import argparse
import base64
import http.cookiejar
import http.server
import io
import json
import os
import re
import shutil
import socket
import subprocess
import sys
import tempfile
import threading
import time
import traceback
import urllib.error
import urllib.request
import zipfile
from concurrent.futures import ThreadPoolExecutor

REPO = os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))
CHROME = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36"
# What .htaccess does on a host: every request to index.php.
ROUTER = """<?php
if (strpos($_SERVER['REQUEST_URI'], '/jobs') !== false && !is_file(__DIR__ . '/jobs-may-run')) { // before the test's settings are in
    http_response_code(204);
    return;
}
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/site/index.php';
require __DIR__ . '/site/index.php';
"""


def free_port() -> int:
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


class Check:
    def __init__(self, a: argparse.Namespace) -> None:
        self.a = a
        self.top = tempfile.mkdtemp(prefix="tidesight-php-")
        self.site = os.path.join(self.top, "site")
        self.url = "http://127.0.0.1:%d" % free_port()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), Stay())

    # -- tools ---------------------------------------------------------------------------------------------------
    def ask(self, path: str, data: object = None, method: str | None = None, headers: dict | None = None) -> tuple:
        body = data if data is None or isinstance(data, bytes) else json.dumps(data).encode()
        h = {"User-Agent": CHROME, "Accept-Language": "en", **({"Content-Type": "application/json", "X-Tidesight": "1", "Origin": self.url} if data is not None else {}), **(headers or {})}
        req = urllib.request.Request(self.url + path, data=body, method=method, headers=h)
        try:
            with self.opener.open(req, timeout=90) as r:
                return r.status, r.headers, r.read()
        except urllib.error.HTTPError as e:
            return e.code, e.headers, e.read()

    def api(self, path: str, data: object = None, method: str | None = None) -> dict:
        status, _, body = self.ask("/dashboard/api/" + path, data, method)
        assert status in (200, 201), (path, status, body[:400])
        return json.loads(body)

    def jobs(self, until, seconds: float = 60) -> None:
        end = time.time() + seconds
        while time.time() < end:
            last = os.path.join(self.data, ".jobs-last")  # as if the minute had passed
            if os.path.exists(last):
                os.utime(last, (1, 1))
            self.ask("/jobs")
            if until():
                return
            time.sleep(0.5)
        raise AssertionError("still not so after %d seconds" % seconds)

    def start(self) -> None:
        with open(os.path.join(self.top, "router.php"), "w", encoding="utf-8") as fh:
            fh.write(ROUTER)
        self.log = open(os.path.join(self.top, "server.log"), "ab")
        self.server = subprocess.Popen([*self.a.php.split(), "-S", self.url[7:], "-t", self.site, os.path.join(self.top, "router.php")],
                                       stdout=self.log, stderr=self.log)
        for _ in range(100):
            try:
                socket.create_connection(("127.0.0.1", int(self.url.rsplit(":", 1)[1])), 1).close()
                return
            except OSError:
                time.sleep(0.1)
        raise SystemExit("php -S does not start: see " + self.log.name)

    def stop(self) -> None:
        self.server.terminate()
        self.server.wait(20)
        self.log.close()

    # -- checks ---------------------------------------------------------------------------------------------------
    def check_install(self) -> None:
        with zipfile.ZipFile(self.a.zip) as z:  # in the website's folder, as the instructions say
            z.extractall(self.site)
        self.github = GitHub(self.a.zip)
        at = os.path.join(self.site, "tidesight", "engine", "core", "init.php")
        with open(at, encoding="utf-8") as fh:
            text = fh.read()
        assert text.count("https://github.com/tidesight-analytics/tidesight") == 1
        with open(at, "w", encoding="utf-8", newline="\n") as fh:
            fh.write(text.replace("https://github.com/tidesight-analytics/tidesight", self.github.url))
        self.start()
        status, headers, _ = self.ask("/")
        assert status == 302 and headers["Location"].endswith("dashboard/"), (status, dict(headers))
        with ThreadPoolExecutor(4) as pool:  # as a browser and a bot do
            for status, _, body in pool.map(self.ask, ["/dashboard/", "/dashboard/js/main.js", "/dashboard/api/me", "/dashboard/"]):
                assert status == 200 and body, (status, body[:200])
        me = self.api("me")
        assert me["setup"] and not me["user"], me
        folders = [n for n in os.listdir(self.site) if n.startswith("data")]  # one, though several requests came at once
        assert len(folders) == 1 and re.fullmatch(r"data-[0-9a-f]{16}", folders[0]), folders
        self.data = os.path.join(self.site, folders[0])
        assert folders[0] not in json.dumps(me) and not os.path.exists(os.path.join(self.site, "tidesight.toml")), me
        with open(os.path.join(self.data, "setup-code.txt"), encoding="utf-8") as fh:
            code = re.search(r"\b\w{4}-\w{4}-\w{4}-\w{4}\b", fh.read()).group(0)
        assert self.ask("/dashboard/api/setup", {"code": "wrong", "user": "ann", "password": "a-long-password-1"})[0] == 401
        self.api("setup", {"code": code, "user": "ann", "password": "a-long-password-1"})
        assert self.api("me")["user"] == "ann"

        at = os.path.join(self.data, "tidesight.toml")  # no 100 MB of location databases for a test
        with open(at, encoding="utf-8") as fh:
            text = fh.read()
        assert "public_url = \"%s/\"" % self.url in text, text
        with open(at, "a", encoding="utf-8", newline="\n") as fh:
            fh.write("\n[enrich]\ngeo_refresh_days = 0\n")
        open(os.path.join(self.top, "jobs-may-run"), "w").close()

    def check_private(self) -> None:
        data = "/" + os.path.basename(self.data)
        for path in (data + "/tidesight.toml", data + "/events.db", data + "/setup-code.txt", data + "/", "/tidesight/Engine.php", "/.htaccess", "/tidesight/engine/core/api.php"):
            status, _, body = self.ask(path)
            assert status in (403, 404), (path, status, body[:100])

    def check_visit(self) -> None:
        p = self.api("properties", {"domains": ["shop.example.com"], "timezone": "UTC"})
        self.id = p["id"]
        status, headers, body = self.ask("/ts.js")
        assert status == 200 and "javascript" in headers["Content-Type"] and len(body) > 9000
        assert self.ask("/config.js?site=" + self.id)[0] == 200
        now, page = int(time.time() * 1000), "https://shop.example.com/"
        beacon = {"v": 1, "site": self.id, "sent": now, "lib": "ts.js/check", "vid": "v1", "sid": "s1",
                  "events": [{"t": "pageview", "id": "e1", "pid": "p1", "ts": now, "url": page, "title": "Home"}]}
        body = b"b=" + base64.b64encode(json.dumps(beacon).encode()).rstrip(b"=").replace(b"+", b"_").replace(b"/", b".")
        status, _, text = self.ask("/collect?site=" + self.id, body, headers={"Content-Type": "application/x-www-form-urlencoded", "Origin": "https://shop.example.com"})
        assert status in (200, 204), (status, text[:300])
        self.jobs(lambda: self.api("overview?site=%s&period=today" % self.id)["totals"]["visitors"] == 1)

    def said(self) -> dict:
        with open(os.path.join(self.data, "update.json"), encoding="utf-8") as fh:
            return json.load(fh)

    def due(self) -> None:
        """As if the release had been there for two days."""
        doc = dict(self.said(), found_at=1)
        with open(os.path.join(self.data, "update.json"), "w", encoding="utf-8") as fh:
            json.dump(doc, fh)

    def check_back(self) -> None:
        """A version that installs itself and whose pages fail: the one before comes back. The website is a second server,
        because php -S answers one request at a time, and the jobs run in the first."""
        port = free_port()
        website = subprocess.Popen([*self.a.php.split(), "-S", "127.0.0.1:%d" % port, "-t", self.site, os.path.join(self.top, "router.php")],
                                   stdout=self.log, stderr=self.log)
        toml = os.path.join(self.data, "tidesight.toml")
        with open(toml, encoding="utf-8") as fh:
            text = fh.read()
        old = self.api("update")["current"]
        self.github.version = old.split(".")[0] + ".99.0"  # the same first number
        self.github.archive = self.github.made(broken=True)
        try:
            with open(toml, "w", encoding="utf-8", newline="\n") as fh:
                fh.write(re.sub(r"(?m)^public_url.*\n", "", text).replace("[server]\n", "[server]\npublic_url = \"http://127.0.0.1:%d/\"\n" % port, 1))
            self.api("update_check", {})
            plan = self.api("update")["automatic"]
            assert plan["on"] and plan["at"] > time.time() * 1000 + 47 * 3600 * 1000, plan
            self.ask("/jobs")
            assert "last_update" not in self.said()  # not yet
            self.api("update", {"automatic": False}, "PUT")
            self.due()
            assert self.api("update")["automatic"]["why"] == "off"
            self.api("update", {"automatic": True}, "PUT")
            self.jobs(lambda: "last_update" in self.said(), 120)
            st = self.api("update")
            assert "did not answer" in st["last_update"]["error"] and st["last_update"]["automatic"] and st["state"] == "failed", st
            assert st["current"] == old and st["automatic"]["why"] == "failed" and self.github.asked == 1, st
            for n in range(20):  # PHP looks every two seconds whether the code that it keeps has changed
                try:
                    assert urllib.request.urlopen("http://127.0.0.1:%d/health" % port, timeout=60).status == 200
                    break
                except urllib.error.HTTPError:
                    assert n < 19
                    time.sleep(0.5)
            self.github.version = old.split(".")[0] + ".99.1"
            self.github.archive = self.github.made()  # mended, under a later number
            os.remove(os.path.join(self.data, "update.json"))
            self.api("update_check", {})
            self.due()
            self.jobs(lambda: "last_update" in self.said(), 120)
            st = self.api("update")
            assert st["current"] == self.github.version and st["state"] == "installed" and st["last_update"]["automatic"], st
        finally:
            website.terminate()
            website.wait(20)
            with open(toml, "w", encoding="utf-8", newline="\n") as fh:
                fh.write(text)
        self.github.version, self.github.asked = "99.0.0", 0
        self.github.archive = self.github.made()
        os.remove(os.path.join(self.data, "update.json"))  # else GitHub is not asked twice in 30 seconds
        assert self.api("update_check", {})["automatic"]["why"] == "major"

    def check_stopped(self) -> None:
        """The host stopped the job that installs before it knew whether the website answers, and the new version can run no job:
        the one before comes back at the second request, and the Status page says so."""
        app, old, gone = (os.path.join(self.site, n) for n in ("tidesight", "tidesight.previous", "gone"))
        current = self.api("update")["current"]

        def stopped() -> None:
            shutil.rmtree(old, ignore_errors=True)
            shutil.copytree(app, old)
            open(os.path.join(old, "on-trial"), "w").close()
            with open(os.path.join(self.data, "update-request.json"), "w", encoding="utf-8") as fh:
                json.dump({"version": "0.98.0", "requested_at": 1, "started_at": 1, "answered": True, "automatic": True}, fh)

        stopped()
        with open(os.path.join(app, "front.php"), "w", encoding="utf-8") as fh:
            fh.write("<?php\nthis is not PHP\n")
        self.ask("/dashboard/")
        assert os.path.isdir(old)  # the job may still be asking
        os.utime(os.path.join(old, "on-trial"), (1, 1))
        for _ in range(20):  # PHP looks every two seconds whether the code that it keeps has changed: until then nothing is broken
            self.ask("/dashboard/")
            if not os.path.exists(old):
                break
            time.sleep(0.5)
        assert self.ask("/dashboard/")[0] == 200 and not os.path.exists(old)
        self.jobs(lambda: self.said().get("last_update", {}).get("to") == "0.98.0")
        st = self.api("update")
        assert "%s was put back" % current in st["last_update"]["error"] and st["current"] == current and st["request"] is None, st
        stopped()
        os.rename(app, gone)  # stopped between the two steps of the swap
        assert self.ask("/dashboard/")[0] == 200 and not os.path.exists(old)
        shutil.rmtree(gone)
        os.remove(os.path.join(self.data, "update-request.json"))
        os.remove(os.path.join(self.data, "update.json"))
        assert self.api("update_check", {})["latest"] == "99.0.0"
        self.together()

    def together(self) -> None:
        """Many requests end in an error at the same moment. They take turns: one puts the previous version back, and it stays."""
        php, home = [*self.a.php.split(), "-d", "display_errors=0", "-r"], os.path.join(self.top, "together")
        for name, mark in (("tidesight", "new"), ("tidesight.previous", "old"), ("tidesight.previous", "on-trial")):
            os.makedirs(os.path.join(home, name), exist_ok=True)
            open(os.path.join(home, name, mark), "w").close()
        shutil.copy(os.path.join(REPO, "server", "php-app", "trial.php"), os.path.join(home, "tidesight.previous"))
        os.utime(os.path.join(home, "tidesight.previous", "on-trial"), (1, 1))
        first = subprocess.Popen([*php, "$l = fopen($argv[1] . '/.tidesight.lock', 'c'); flock($l, LOCK_EX); touch($argv[1] . '/held'); sleep(2);"
                                  "echo is_dir($argv[1] . '/tidesight.previous') ? 'they wait' : 'they do not';", home], stdout=subprocess.PIPE)
        while not os.path.exists(os.path.join(home, "held")):
            time.sleep(0.05)
        others = [subprocess.Popen([*php, "http_response_code(503); require $argv[1];", os.path.join(home, "tidesight.previous", "trial.php")],
                                   stderr=subprocess.DEVNULL) for _ in range(8)]
        said = first.communicate(timeout=60)[0]
        for p in others:
            p.wait(60)
        assert said == b"they wait", said
        assert sorted(os.listdir(os.path.join(home, "tidesight"))) == ["old", "put-back", "trial.php"] and not os.path.exists(os.path.join(home, "tidesight.previous"))

    def check_update(self) -> None:
        before = self.api("update")
        assert before["available"] and before["latest"] == "99.0.0" and not before["managed_by"], before
        with open(os.path.join(self.site, "index.php"), "a", encoding="utf-8") as fh:
            fh.write("// edited by hand\n")
        self.github.archive = self.github.made(entry=b"// new\n")
        self.api("update", {"version": "99.0.0"})
        self.jobs(lambda: self.api("update")["current"] == "99.0.0", 120)
        st = self.api("update")
        assert st["state"] == "installed" and not st["last_update"].get("error") and self.github.asked == 1, st
        assert len(st["last_update"]["to_do"]) == 1 and "index.php" in st["last_update"]["to_do"][0], st
        assert os.path.isdir(os.path.join(self.site, "tidesight.previous", "engine"))
        left = [n for n in os.listdir(self.site) if "update-" in n]
        assert not left, left
        assert self.ask("/dashboard/")[0] == 200 and self.ask("/ts.js")[0] == 200
        assert self.api("overview?site=%s&period=today" % self.id)["totals"]["visitors"] == 1

    def check_old_php(self) -> None:
        """This PHP, taken for one that is too old. For a new installation: nothing runs, and the reason is said. For the one
        that is there: everything goes on, and the dashboard says what to do; unless PHP cannot even read the files."""
        at = os.path.join(self.site, "tidesight", "collector", "requires.php")
        with open(at, encoding="utf-8") as fh:
            text = fh.read()

        def older(*names: str) -> None:
            new = text
            for name in names:
                new, n = re.subn("%s = '[^']+'" % name, "%s = '98.0'" % name, new)
                assert n == 1, name
            with open(at, "w", encoding="utf-8", newline="\n") as fh:
                fh.write(new)
            time.sleep(3)  # PHP may look at a file again only after two seconds

        paths = ("/", "/dashboard/", "/dashboard/api/me", "/config.js?site=" + self.id, "/collect?site=" + self.id, "/jobs")
        try:
            older("PHP_MIN")
            assert "choose PHP 98.0 or later" in self.api("sites")["warning"] and self.api("status")["state"]["runtime"]["state"] == "old"
            assert self.api("overview?site=%s&period=today" % self.id)["totals"]["visitors"] == 1 and self.ask("/config.js?site=" + self.id)[0] == 200
            away = os.path.join(self.top, "away")
            self.stop()  # Windows moves no folder with an open database in it
            os.rename(self.data, away)
            self.start()
            for path in paths:
                status, _, body = self.ask(path)
                assert status == 503 and b"needs PHP 98.0 or later" in body, (path, status, body[:900])
            assert not [n for n in os.listdir(self.site) if n.startswith("data")]
            own = os.path.join(self.site, "tidesight.toml")  # written by hand for a new installation: still a new one
            with open(own, "w", encoding="utf-8") as fh:
                fh.write("[server]\n")
            status, _, body = self.ask("/dashboard/")
            assert status == 503 and b"needs PHP 98.0 or later" in body, (status, body[:900])
            os.remove(own)
            self.stop()
            os.rename(away, self.data)
            self.start()
            older("PHP_MIN", "PHP_RUNS")
            for path in paths:
                status, _, body = self.ask(path)
                assert status == 503 and body.startswith(b"Tidesight needs PHP 98.0 or later") and b"What was recorded stays" in body, (path, status, body[:300])
        finally:
            older()
        assert self.api("overview?site=%s&period=today" % self.id)["totals"]["visitors"] == 1 and self.api("sites")["warning"] is None

        self.github.archive = self.github.made("98.0")
        self.api("update_check", {})
        self.api("update", {"version": "99.0.0"})
        self.jobs(lambda: self.api("update")["state"] not in ("requested", "installing"), 120)
        st = self.api("update")
        assert st["current"] != "99.0.0" and "needs PHP 98.0 or later" in json.dumps(st), st
        os.remove(os.path.join(self.data, "update.json"))
        self.github.archive, self.github.asked = self.github.made(), 0

    def check_two(self) -> None:
        """Another data folder beside the one in use: a backup, or one begun by mistake."""
        other = os.path.join(self.site, "data-" + "0" * 16)
        os.mkdir(other)
        shutil.copy2(os.path.join(self.data, "tidesight.toml"), other)
        assert self.api("overview?site=%s&period=today" % self.id)["totals"]["visitors"] == 1
        shutil.copy2(os.path.join(self.data, "users.json"), other)  # whole, but nothing arrives there any more
        os.utime(os.path.join(other, "tidesight.toml"), (1e9, 1e9))
        assert self.api("overview?site=%s&period=today" % self.id)["totals"]["visitors"] == 1
        shutil.rmtree(other)

    def check_moved(self) -> None:
        """The data out of the website's folder, as docs/install-php.md says."""
        away = os.path.join(self.top, "tidesight-data")
        with open(os.path.join(self.data, "tidesight.toml"), encoding="utf-8") as fh:
            text = fh.read()
        with open(os.path.join(self.site, "tidesight.toml"), "w", encoding="utf-8", newline="\n") as fh:
            fh.write(text.replace('data_dir = "."', 'data_dir = "mydata"'))
        assert self.ask("/dashboard/")[0] == 503 and not os.path.exists(os.path.join(self.site, "mydata"))  # beside index.php: the same
        with open(os.path.join(self.site, "tidesight.toml"), "w", encoding="utf-8", newline="\n") as fh:
            fh.write(text.replace('data_dir = "."', "data_dir = '%s'" % away.replace("\\", "/")).replace('"tidesight.log"', '"%s/tidesight.log"' % away.replace("\\", "/")))
        for path in ("/config.js?site=" + self.id, "/dashboard/", "/collect?site=" + self.id):  # not there yet: nothing begins anew
            status, _, body = self.ask(path)
            assert status == 503 and b"data_dir" in body and self.top.encode() not in body, (path, status, body)
        assert not os.path.exists(away)
        self.stop()  # Windows moves no folder with an open database in it
        os.rename(self.data, away)
        self.start()
        assert self.api("overview?site=%s&period=today" % self.id)["totals"]["visitors"] == 1
        assert self.ask("/config.js?site=" + self.id)[0] == 200 and self.ask("/ts.js")[0] == 200
        assert not [n for n in os.listdir(self.site) if n.startswith("data")]

    def run(self) -> int:
        failed = 0
        try:
            for name in ("install", "private", "visit", "old_php", "back", "stopped", "update", "two", "moved"):
                t = time.time()
                try:
                    getattr(self, "check_" + name)()
                    print("ok    %-10s %.1f s" % (name, time.time() - t), flush=True)
                except Exception:
                    failed += 1
                    print("FAIL  %s\n%s" % (name, traceback.format_exc()), flush=True)
                    break
        finally:
            if hasattr(self, "github"):
                self.github.close()
            if hasattr(self, "server"):
                self.stop()
            if failed:
                print("left as it is: " + self.top)
            else:
                shutil.rmtree(self.top, ignore_errors=True)
        return 1 if failed else 0


class Stay(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a: object) -> None:
        return None


class GitHub:
    """github.com/<repository>, with one release: the same code, announcing version 99.0.0 (or self.version)."""

    version = "99.0.0"

    def __init__(self, path: str) -> None:
        def made(php: str = "", broken: bool = False, entry: bytes = b"") -> bytes:
            buf = io.BytesIO()
            with zipfile.ZipFile(path) as old, zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as new:
                for info in old.infolist():
                    data = old.read(info)
                    if php and info.filename.endswith("collector/requires.php"):
                        data = re.sub(rb"PHP_MIN = '[^']+'", b"PHP_MIN = '%s'" % php.encode(), data)
                    if info.filename.endswith("engine/core/init.php"):
                        data, n = re.subn(rb"(__version__\s*=\s*)'[^']+'", rb"\1'%s'" % self.version.encode(), data)
                        assert n == 1, "where is __version__ in init.php?"
                        data = data.replace(b"https://github.com/tidesight-analytics/tidesight", self.url.encode())  # it goes on asking here
                    if info.filename in ("index.php", "tidesight/site/index.php"):
                        data += entry
                    if broken and info.filename.endswith("engine/core/wsgi.php"):  # it can be read, and does not run
                        data = data.replace(b"\nuse ", b"\nno_such_function();\nuse ", 1)
                    new.writestr(info.filename, data)
            return buf.getvalue()

        me = self
        class Handler(http.server.BaseHTTPRequestHandler):
            def do_HEAD(self) -> None:
                self.do_GET()

            def do_GET(self) -> None:
                if self.path == "/releases/latest":
                    self.send_response(302)
                    self.send_header("Location", me.url + "/releases/tag/v" + me.version)
                    self.send_header("Content-Length", "0")
                    self.end_headers()
                elif self.path == "/releases/download/v%s/tidesight-php.zip" % me.version:
                    me.asked += 1
                    self.send_response(200)
                    self.send_header("Content-Length", str(len(me.archive)))
                    self.end_headers()
                    self.wfile.write(me.archive)
                else:
                    self.send_error(404)

            def log_message(self, *a: object) -> None:
                pass

        self.server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.url = "http://127.0.0.1:%d" % self.server.server_port
        self.made, self.archive, self.asked = made, made(), 0
        threading.Thread(target=self.server.serve_forever, daemon=True).start()

    def close(self) -> None:
        self.server.shutdown()
        self.server.server_close()


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--php", default="php")
    ap.add_argument("--zip", default=os.path.join(REPO, "_php", "tidesight-php.zip"))
    return Check(ap.parse_args()).run()


if __name__ == "__main__":
    sys.exit(main())
