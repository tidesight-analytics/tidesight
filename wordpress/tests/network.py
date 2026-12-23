#!/usr/bin/env python3
"""The plugin on a network of websites (multisite): each has its own statistics, address and people.

    python wordpress/tests/network.py --url http://localhost:8080 --path /srv/network --wp "wp"

A WordPress network made for tests, in folders, with a second website at /second/. Same options as check.py.
"""
from __future__ import annotations

import glob
import html
import http.server
import os
import re
import shutil
import sys
import threading
import time

from check import Browser, Check, options


def main() -> int:
    a = options(__doc__).parse_args()
    one = Check(a)
    one.cli("plugin", "deactivate", "tidesight", "--network", ok=False)
    one.copy()
    a2 = options(__doc__).parse_args()
    a2.url = a.url.rstrip("/") + "/second"
    two = Check(a2)
    for c in (one, two):
        c.php("delete_option('tidesight'); return 1;")
    up = os.path.join(a.path, "wp-content", "uploads")
    for old in glob.glob(os.path.join(glob.escape(a.path), "site-data-*.php")):
        os.remove(old)
    for old in glob.glob(os.path.join(glob.escape(up), ".ht.*")) + glob.glob(os.path.join(glob.escape(up), "sites", "*", ".ht.*")):
        shutil.rmtree(old, ignore_errors=True)  # of a run that stopped: a new installation would find its statistics again
    print("activating on the whole network", flush=True)
    one.cli("plugin", "activate", "tidesight", "--network")
    two.php("return 1;")  # any request that is not a visitor's prepares the site
    first, second = one.option(), two.option()
    assert first["site"] and second["site"] and first["name"] != second["name"] and first["dir"] != second["dir"], (first, second)
    print("ok    each website has its own statistics", flush=True)
    assert os.path.isfile(os.path.join(up, first["dir"], "properties.json"))
    assert os.path.isfile(os.path.join(up, "sites", "2", second["dir"], "properties.json"))
    page1, page2 = Browser(a.url).page("/"), Browser(a2.url).page("/")
    c1, c2 = one.config(page1), two.config(page2)
    assert first["name"] in c1["api"] and second["name"] in c2["api"], (c1, c2)
    for base, page in ((a.url, page1), (a2.url, page2)):  # the second one is in a folder
        src = re.search(r"""<script[^>]+src=["']([^"']+main\.js[^"']*)["']""", page)
        assert src and "://" not in src.group(1), src
        got = Browser(a.url).ask(html.unescape(src.group(1)))
        assert got[0] == 200 and "javascript" in got[1]["Content-Type"], (base, src.group(1), got[0])
    for c, conf, path in ((one, c1, "/"), (two, c2, "/")):
        assert c.beacon(path, conf)[0] in (200, 204)
    assert two.beacon("/hello-world/", c2)[0] in (200, 204)
    time.sleep(1)
    one.work()
    two.work()
    one.a.url = a.url
    totals = []
    for c in (one, two):
        got = c.php("$o = \\Tidesight\\WP\\Stats::about('overview', 1); return $o['totals']['pageviews'];")
        totals.append(got)
    assert totals == [1, 2], totals
    print("ok    visits are counted apart: %s" % totals, flush=True)
    assert Browser(a2.url).ask("/%s/health" % second["name"])[0] == 200
    s = two.api("overview", {"site": second["site"]})
    assert s[0] == 200 and s[1]["totals"]["pageviews"] == 2, s
    print("ok    the second website's dashboard", flush=True)
    # Someone who runs one site of the network fills in the form, or makes one up: file names are not for them to say.
    form = "\\Tidesight\\WP\\Page::settings(); foreach ([[], ['form' => 1]] as $f) { update_option('tidesight', $f + ['name' => 'index', 'dir' => '../../..', 'at' => '%s', 'cookies' => 'consent', 'door' => 'x']); } return 1;"
    two.php(form % os.path.join(up, first["dir"]).replace("\\", "/"))
    now = two.option()
    assert [now[k] for k in ("name", "dir", "at", "door")] == [second[k] for k in ("name", "dir", "at", "door")] and now["cookies"] == "consent", now
    if "keeper" not in one.cli("user", "list", "--network", "--field=user_login"):
        two.cli("user", "create", "keeper", "keeper@example.com", "--role=administrator", "--user_pass=keeper-test")
    keeper = Browser(a2.url).sign_in("keeper", "keeper-test")
    ask = lambda url, **more: {"source": "matomo", "url": url, "id_site": "1", "token": "0" * 32, **more}  # noqa: E731
    for body in (ask("http://127.0.0.1/"), ask("192.168.1.1"), ask("http://localhost:3399/"), ask("http://127.0.0.1/", odd=float("nan"))):
        got = two.api("history", {"site": second["site"]}, "POST", body, keeper)
        assert got[0] in (400, 502) and ("the server's own network" in got[1]["error"] or "odd" in body and "cannot be used here" in got[1]["error"]), got
    called = "return \\Tidesight\\WP\\Stats::run(function () { try { return \\TsPy\\urllib\\request\\urlopen('%s', null, 5)->getcode(); } catch (\\Throwable $e) { return $e->getMessage() . $e->_str(); } });"
    assert "cannot be used" in str(two.php(called % "http://127.0.0.1:3399/")), two.php(called % "http://127.0.0.1:3399/")  # as after a redirection
    assert two.php(called % (a2.url + "/")) == 200  # its own address, whatever it is
    got = two.api("history", {"site": second["site"]}, "POST", ask("http://127.0.0.1:9/"))  # an administrator of the network
    assert "cannot be used" not in str(got[1]) and two.option()["trusted"] == ["http://127.0.0.1:9"], (got, two.option())
    assert "cannot be used" in str(two.php(called % "http://127.0.0.1:3399/"))  # not the other ports of that address
    # The jobs that run without WordPress leave such an import to it, which looks at each address, redirected ones too.
    heard = []

    class Matomo(http.server.BaseHTTPRequestHandler):
        def do_POST(self) -> None:
            heard.append(self.rfile.read(int(self.headers.get("Content-Length") or 0)).decode())
            body = b'{"name": "site", "ts_created": "2020-01-01"}'
            self.send_response(200)
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)

        def log_message(self, *args: object) -> None:
            pass

    matomo = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Matomo)
    threading.Thread(target=matomo.serve_forever, daemon=True).start()
    try:
        got = two.api("history", {"site": second["site"]}, "POST", ask("http://127.0.0.1:%d/" % matomo.server_port))
        assert got[0] < 300 and heard, got
        time.sleep(3)  # what the request started by itself
        before = len(heard)
        two.php("$d = \\Tidesight\\WP\\Store::data(); @unlink($d . '/.jobs-last'); \\Tidesight\\WP\\Stats::engine(); require_once dirname(TIDESIGHT_FILE) . '/hit.php'; "
                "\\Tidesight\\WP\\hit($d, 'jobs', '', ''); return 1;")
        state = two.api("history", {"site": second["site"]})[1]["jobs"][0]
        assert before == len(heard) == 1 and state["state"] == "queued", (heard, state)
        two.work()
        assert len(heard) > 1, two.api("history", {"site": second["site"]})[1]["jobs"]
        for job in two.api("history", {"site": second["site"]})[1]["jobs"]:
            two.api("history", {"site": second["site"], "id": job["id"]}, "DELETE")
    finally:
        matomo.shutdown()
    print("ok    the people of one website reach nothing of another's", flush=True)
    # The second website becomes a copy of the first, as cloning plugins make them: its options, then its files too.
    door = os.path.join(a.path, first["name"] + ".php")
    with open(door, encoding="utf-8") as fh:
        text = fh.read()
    copied = []
    for files in (False, True):
        if files:
            to = os.path.join(up, "sites", "2", first["dir"])
            if os.name != "nt":  # there the web server's PHP keeps the database open: the files are replaced
                shutil.rmtree(to)
            shutil.copytree(os.path.join(up, first["dir"]), to, ignore=shutil.ignore_patterns("*-shm"), dirs_exist_ok=True)
        two.php("$o = get_blog_option(1, 'tidesight'); \\Tidesight\\WP\\Store::$saving = true; update_option('tidesight', $o); return 1;")
        two.php("return 1;")
        now = two.option()
        copied.append(now["dir"])
        assert now["name"] != first["name"] and "sites/2" in now["at"] and one.option() == first, (now, first)
        assert Browser(a2.url).ask("/%s/health" % now["name"])[0] == 200
        with open(door, encoding="utf-8") as fh:
            assert fh.read() == text
    assert two.beacon("/", two.config(Browser(a2.url).page("/")))[0] in (200, 204)
    one.work()
    assert one.php("$o = \\Tidesight\\WP\\Stats::about('overview', 1); return $o['totals']['pageviews'];") == 1
    two.php("\\Tidesight\\WP\\Store::set(['erase' => true]); \\Tidesight\\WP\\Setup::deactivate(); return 1;")
    assert os.path.isfile(door)
    two.php("return 1;")
    print("ok    a copy of a website inside the network keeps off the original", flush=True)
    for c in (one, two):
        c.php("\\Tidesight\\WP\\Store::set(['erase' => true]); return 1;")
    doors = [os.path.join(a.path, c.option()["name"] + ".php") for c in (one, two)]
    assert all(os.path.isfile(d) for d in doors), doors
    one.cli("plugin", "deactivate", "tidesight", "--network")
    assert not any(os.path.exists(d) for d in doors), doors
    print("ok    deactivated everywhere", flush=True)
    one.cli("plugin", "uninstall", "tidesight")
    # What the second website had before it became a copy is its own too.
    assert one.gone(os.path.join(up, first["dir"])) and all(one.gone(os.path.join(up, "sites", "2", d)) for d in (second["dir"], copied[1])), (first, second, copied)
    names = (first["name"], second["name"], now["name"])
    left = [n for n in names if os.path.exists(os.path.join(a.path, n + ".php")) or os.path.exists(os.path.join(up, "sites", "2", n))]
    assert not left, left
    print("ok    deleted everywhere", flush=True)
    return 0


if __name__ == "__main__":
    sys.exit(main())
