#!/usr/bin/env python3
"""The plugin on a network of websites (multisite): each has its own statistics, address and people.

    python wordpress/tests/network.py --url http://localhost:8080 --path /srv/network --wp "wp"

A WordPress network made for tests, in folders, with a second website at /second/. Same options as check.py.
"""
from __future__ import annotations

import glob
import os
import shutil
import sys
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
    for old in glob.glob(os.path.join(glob.escape(up), ".ht.*")) + glob.glob(os.path.join(glob.escape(up), "sites", "*", ".ht.*")):
        shutil.rmtree(old, ignore_errors=True)  # of a run that stopped: a new installation would find its statistics again
    print("activating on the whole network", flush=True)
    one.cli("plugin", "activate", "tidesight", "--network")
    two.php("return 1;")  # any request that is not a visitor's prepares the site
    first, second = one.option(), two.option()
    assert first["site"] and second["site"] and first["name"] != second["name"] and first["dir"] != second["dir"], (first, second)
    print("ok    each website has its own statistics")
    assert os.path.isfile(os.path.join(up, first["dir"], "properties.json"))
    assert os.path.isfile(os.path.join(up, "sites", "2", second["dir"], "properties.json"))
    page1, page2 = Browser(a.url).page("/"), Browser(a2.url).page("/")
    c1, c2 = one.config(page1), two.config(page2)
    assert first["name"] in c1["api"] and second["name"] in c2["api"], (c1, c2)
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
    print("ok    visits are counted apart: %s" % totals)
    assert Browser(a2.url).ask("/%s/health" % second["name"])[0] == 200
    s = two.api("overview", {"site": second["site"]})
    assert s[0] == 200 and s[1]["totals"]["pageviews"] == 2, s
    print("ok    the second website's dashboard")
    # Someone who runs one site of the network fills in the form, or makes one up: file names are not for them to say.
    form = "\\Tidesight\\WP\\Page::settings(); foreach ([[], ['form' => 1]] as $f) { update_option('tidesight', $f + ['name' => 'index', 'dir' => '../../..', 'at' => '%s', 'cookies' => 'consent', 'door' => 'x']); } return 1;"
    two.php(form % os.path.join(up, first["dir"]).replace("\\", "/"))
    now = two.option()
    assert [now[k] for k in ("name", "dir", "at", "door")] == [second[k] for k in ("name", "dir", "at", "door")] and now["cookies"] == "consent", now
    if "keeper" not in one.cli("user", "list", "--network", "--field=user_login"):
        two.cli("user", "create", "keeper", "keeper@example.com", "--role=administrator", "--user_pass=keeper-test")
    keeper = Browser(a2.url).sign_in("keeper", "keeper-test")
    for url in ("http://127.0.0.1/", "192.168.1.1", "http://localhost:3399/"):
        got = two.api("history", {}, "POST", {"site": second["site"], "source": "matomo", "url": url, "id_site": "1", "token": "0" * 32}, keeper)
        assert got[0] == 400 and "network" in got[1]["error"], got
    print("ok    the people of one website reach nothing of another's")
    for c in (one, two):
        c.php("\\Tidesight\\WP\\Store::set(['erase' => true]); return 1;")
    one.cli("plugin", "deactivate", "tidesight", "--network")
    one.cli("plugin", "uninstall", "tidesight")
    assert one.gone(os.path.join(up, first["dir"])) and one.gone(os.path.join(up, "sites", "2", second["dir"]))
    left = [n for n in (first["name"], second["name"]) if os.path.exists(os.path.join(a.path, n + ".php"))]
    assert not left, left
    print("ok    deleted everywhere")
    return 0


if __name__ == "__main__":
    sys.exit(main())
