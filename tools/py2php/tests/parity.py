#!/usr/bin/env python3
"""Builds derived.db from the same raw data with Python and with the translated PHP, and asks both the same questions:
every row and every API answer must be the same.

    python tools/py2php/tests/parity.py --php PATH --data DEMO_FOLDER [--build build/php-core]
"""
from __future__ import annotations

import argparse
import concurrent.futures
import json
import os
import re
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import time
from typing import Any, Dict, List

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.dirname(os.path.dirname(os.path.dirname(HERE)))
CODE = os.path.join(REPO, "server", "python")

PYTHON_SIDE = r"""
import base64, io, json, sys, time, traceback
now = float(sys.argv[3]); time.time = lambda: now
gmtime = time.gmtime; time.gmtime = lambda s=None: gmtime(now if s is None else s)
sys.path.insert(0, sys.argv[1])
from tidesight import jobs, wsgi
t = time.perf_counter()
jobs.main(["--config", sys.argv[2], "--quiet", "enrich"])
out = [["enrich", 0, "", time.perf_counter() - t]]
app = wsgi.create_app(sys.argv[2], auth=False)
for path, query in json.load(sys.stdin):
    t = time.perf_counter()
    got = {}
    env = {"REQUEST_METHOD": "GET", "PATH_INFO": path, "QUERY_STRING": query, "SERVER_NAME": "stats.example.com", "SERVER_PORT": "443",
           "REMOTE_ADDR": "203.0.113.9", "wsgi.url_scheme": "https", "wsgi.input": io.BytesIO(), "wsgi.errors": sys.stderr, "HTTP_HOST": "localhost"}
    body = b"".join(app(env, lambda s, h, e=None: got.update(s=s)))
    out.append([path + "?" + query, got["s"], base64.b64encode(body).decode(), time.perf_counter() - t])
json.dump(out, open(sys.argv[4], "w"))
"""

PHP_SIDE = r"""<?php
error_reporting(E_ALL);
ini_set('memory_limit', '256M');
list(, $core, $config, $now, $result) = $argv;
$began = microtime(true);
require $core . '/runtime/core.php';
TsPy\enter();
TsPy\Loader::$core = $core . '/core';
TsPy\std('time');
TsPy\time\_G::$now = function () use ($now) { return (float)$now; };
foreach (['jobs', 'wsgi'] as $m) TsPy\need('tidesight.' . $m);
$hidden = [];
TsPy\Exc::$watch = function ($e) use (&$hidden) {
    if ($e instanceof Error || basename($e->getFile()) === 'core.php') $hidden[get_class($e) . ' ' . $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine() . ' < ' . basename($e->getTrace()[0]['file'] ?? '') . ':' . ($e->getTrace()[0]['line'] ?? '')] = true;
};
$t = microtime(true);
Tidesight\jobs\main(new TsPy\PyList(['--config', $config, '--quiet', 'enrich']));
$out = [['enrich', memory_get_peak_usage(), '', microtime(true) - $t]];
$app = Tidesight\wsgi\create_app($config, null, false);
TsPy\std('io');
foreach (json_decode(stream_get_contents(STDIN)) as $q) {
    $t = microtime(true);
    $got = null;
    $env = TsPy\d(['REQUEST_METHOD' => 'GET', 'PATH_INFO' => $q[0], 'QUERY_STRING' => $q[1], 'SERVER_NAME' => 'stats.example.com', 'SERVER_PORT' => '443',
        'REMOTE_ADDR' => '203.0.113.9', 'wsgi.url_scheme' => 'https', 'wsgi.input' => new TsPy\io\BytesIO(), 'wsgi.errors' => TsPy\sys\_G::$stderr, 'HTTP_HOST' => 'localhost']);
    $body = '';
    try {
        foreach (TsPy\iter($app($env, function ($s, $h, $e = null) use (&$got) { $got = $s; })) as $b) $body .= $b->b;
    } catch (Throwable $e) {
        $got = 'EXCEPTION ' . get_class($e) . ' ' . $e->getMessage() . ' ' . $e->getFile() . ':' . $e->getLine();
    }
    $out[] = [$q[0] . '?' . $q[1], $got, base64_encode($body), microtime(true) - $t];
}
file_put_contents($result, json_encode($out));
foreach ($hidden as $h => $_) echo 'hidden: ', $h, "\n";
echo 'peak memory ', round(memory_get_peak_usage() / 1048576), " MB\n";
"""


def questions(site: str, first: str, last: str, sessions: List[str], visitors: List[str], replays: List[str]) -> List[List[str]]:
    rng = "site=%s&from=%s&to=%s" % (site, first, last)
    dims = ("source medium campaign term content channel referrer referrer_url country region city device browser os screen language timezone entry exit asn "
            "brand model browser_version os_version hour weekday new page title page_referrer event").split()
    q = [("overview", rng), ("overview", rng + "&compare=previous"), ("overview", rng + "&interval=week"), ("overview", rng + "&interval=month"),
         ("overview", rng + "&interval=hour"), ("sites", ""), ("status", ""), ("goals", rng), ("annotations", rng), ("segments", rng), ("export_catalog", rng), ("pages", rng),
         ("not_found", rng), ("events", rng), ("live", rng), ("realtime", rng), ("retention", rng), ("geo", rng), ("performance", rng), ("errors", rng), ("replays", rng),
         ("sessions", rng), ("forms", rng), ("search", rng), ("seo", rng), ("paths", rng), ("heatmap", rng + "&page=/"),
         ("funnel", rng + "&steps=" + '[{"type":"page","value":"/"},{"type":"page","value":"/pricing"}]'),
         ("overview", rng + "&filters=" + '[{"dim":"device","op":"is","values":["mobile"]}]'),
         ("breakdown", rng + "&dim=page&filters=" + '[{"dim":"country","op":"is_not","values":["FR"]},{"dim":"source","op":"contains","values":["o"]}]'),
         ("breakdown", rng + "&dim=country&filters=" + '[{"dim":"page","op":"starts_with","values":["/"]},{"dim":"browser","op":"is","values":["Chrome","Safari"]}]'),
         ("breakdown", rng + "&dim=source&dim2=device"), ("breakdown_series", rng + "&dim=source&interval=day&metric=sessions&values=" + '["google","(direct)"]'),
         ("breakdown", rng + "&dim=nope"), ("breakdown_series", rng + "&dim=source"), ("overview", "site=%s&from=2020-01-01&to=2020-01-02" % site)]
    for d in dims:
        q.append(("breakdown", "%s&dim=%s" % (rng, d)))
    q += [("breakdown", rng + "&dim=source&compare=previous&limit=5&search=o"), ("breakdown", rng + "&dim=page&format=csv"), ("breakdown", rng + "&dim=page&format=json")]
    q += [("session", "site=%s&key=%s" % (site, s)) for s in sessions] + [("session", "site=%s&session=%s" % (site, s)) for s in sessions]
    q += [("visitor", "site=%s&key=%s" % (site, v)) for v in visitors] + [("visitor", "site=%s&visitor=%s" % (site, v)) for v in visitors]
    q += [("replay", "site=%s&id=%s" % (site, r)) for r in replays] + [("replay", "site=%s&page=%s" % (site, r)) for r in replays]
    from urllib.parse import quote
    return [["/dashboard/api/" + a, quote(b, safe="=&/")] for a, b in q]


def rows(path: str, table: str) -> List[Any]:
    conn = sqlite3.connect(path)
    try:
        cols = [r[1] for r in conn.execute("PRAGMA table_info(%s)" % table)]
        return [cols] + sorted(conn.execute("SELECT * FROM %s" % table).fetchall(), key=repr)
    finally:
        conn.close()


def compare_db(a: str, b: str) -> int:
    conn = sqlite3.connect(a)
    tables = [r[0] for r in conn.execute("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")]
    conn.close()
    wrong = total = 0
    for t in tables:
        x, y = rows(a, t), rows(b, t)
        total += len(x) - 1
        if x == y:
            continue
        wrong += 1
        sx, sy = set(map(repr, x)), set(map(repr, y))
        only_x, only_y = [r for r in x if repr(r) not in sy], [r for r in y if repr(r) not in sx]
        print("table %s differs: %d rows in Python, %d in PHP, %d and %d not in the other" % (t, len(x) - 1, len(y) - 1, len(only_x), len(only_y)))
        for r, s in list(zip(only_x, only_y))[:3]:
            print("   ", {c: (v, w) for c, v, w in zip(x[0], r, s) if repr(v) != repr(w)})
    print("derived.db: %d tables, %d rows, %d tables differ" % (len(tables), total, wrong))
    return wrong


def first_difference(a: Any, b: Any, path: str = "") -> str:
    if type(a) is not type(b):
        return "%s: %r / %r" % (path, a, b)
    if isinstance(a, dict):
        if list(a) != list(b):
            return "%s: keys %s / %s" % (path, list(a)[:12], list(b)[:12])
        return next((d for k in a for d in [first_difference(a[k], b[k], path + "." + k)] if d), "")
    if isinstance(a, list):
        if len(a) != len(b):
            return "%s: %d / %d items" % (path, len(a), len(b))
        return next((d for i, (x, y) in enumerate(zip(a, b)) for d in [first_difference(x, y, "%s[%d]" % (path, i))] if d), "")
    return "" if a == b else "%s: %r / %r" % (path, a, b)


def main() -> int:
    import base64
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--php", required=True)
    ap.add_argument("--data", required=True, help="a folder with tidesight.toml and data/")
    ap.add_argument("--build", default=os.path.join(REPO, "build", "php-core"))
    ap.add_argument("--show", type=int, default=12)
    args = ap.parse_args()
    tmp = tempfile.mkdtemp(prefix="ts-parity-")
    try:
        for side in ("py", "php"):
            shutil.copytree(args.data, os.path.join(tmp, side), ignore=shutil.ignore_patterns("derived.db*"))
        raw = sqlite3.connect(os.path.join(args.data, "data", "events.db"))
        lo, hi = raw.execute("SELECT MIN(received_at), MAX(received_at) FROM raw_requests").fetchone()
        site = raw.execute("SELECT site_id FROM raw_requests GROUP BY site_id ORDER BY COUNT(*) DESC LIMIT 1").fetchone()[0]
        raw.close()
        now = hi / 1000 + 60
        day = lambda ms: time.strftime("%Y-%m-%d", time.gmtime(ms / 1000))  # noqa: E731
        ids: Dict[str, List[str]] = {"s": [], "v": [], "r": []}
        old = os.path.join(args.data, "data", "derived.db")
        if os.path.exists(old):
            d = sqlite3.connect(old)
            ids["s"] = [r[0] for r in d.execute("SELECT session_key FROM sessions WHERE site_id = ? ORDER BY pageviews DESC, session_key LIMIT 4", (site,))]
            ids["v"] = [r[0] for r in d.execute("SELECT visitor_key FROM sessions WHERE site_id = ? GROUP BY 1 ORDER BY COUNT(*) DESC, 1 LIMIT 3", (site,))]
            d.close()
        asked = json.dumps(questions(site, day(lo), day(hi), ids["s"], ids["v"], ids["r"]))
        with open(os.path.join(tmp, "side.php"), "w", encoding="utf-8") as fh:
            fh.write(PHP_SIDE)

        def python() -> Any:
            return subprocess.run([sys.executable, "-c", PYTHON_SIDE, CODE, os.path.join(tmp, "py", "tidesight.toml"), str(now), os.path.join(tmp, "py.json")],
                                  input=asked.encode(), stdout=subprocess.PIPE, stderr=subprocess.STDOUT, cwd=os.path.join(tmp, "py"))

        def php() -> Any:
            return subprocess.run([args.php, os.path.join(tmp, "side.php"), args.build.replace("\\", "/"), os.path.join(tmp, "php", "tidesight.toml"), str(now),
                                   os.path.join(tmp, "php.json")], input=asked.encode(), stdout=subprocess.PIPE, stderr=subprocess.STDOUT, cwd=os.path.join(tmp, "php"))

        with concurrent.futures.ThreadPoolExecutor(2) as pool:
            for name, p in zip(("python", "php"), [f.result() for f in [pool.submit(python), pool.submit(php)]]):
                text = p.stdout.decode("utf-8", "replace").strip()
                if text or p.returncode:
                    print("%s (exit %d): %s" % (name, p.returncode, text[-3000:]))
                if p.returncode:
                    return 1
        wrong = compare_db(os.path.join(tmp, "py", "data", "derived.db"), os.path.join(tmp, "php", "data", "derived.db"))
        a, b = json.load(open(os.path.join(tmp, "py.json"))), json.load(open(os.path.join(tmp, "php.json")))
        print("enrich: Python %.1f s, PHP %.1f s, PHP memory %d MB" % (a[0][3], b[0][3], b[0][1] // 1048576))
        bad = 0
        for x, y in zip(a[1:], b[1:]):
            if x[:3] == y[:3]:
                continue
            p, q = (re.sub(rb'"(derived\.db|disk_free_mb|runtime)": ?([\d.]+|\{[^}]*\})', rb'"\1":0', base64.b64decode(r[2])) for r in (x, y))  # these change
            if x[1] == y[1] and p == q:
                continue
            bad += 1
            if bad <= args.show:
                try:
                    why = first_difference(json.loads(p), json.loads(q)) or "same values, other bytes: %r / %r" % next(
                        ((p[max(0, i - 40):i + 20], q[max(0, i - 40):i + 20]) for i in range(min(len(p), len(q))) if p[i] != q[i]), (p[-40:], q[-40:]))
                except ValueError:
                    why = "%r / %r" % (p[:200], q[:200])
                print("answer differs: %s\n    %s / %s  %s" % (x[0][:200], x[1], y[1], why[:500]))
        for x in a[1:]:
            if not x[1].startswith("200"):
                print("  %s: %s %s" % (x[1], x[0].split("/")[-1][:80], base64.b64decode(x[2])[:120].decode()))
        ok = sum(1 for x in a[1:] if x[1].startswith("200"))
        print("API: %d answers (%d of status 200), %d differ; Python %.1f s, PHP %.1f s, slowest in PHP: %s" % (
            len(a) - 1, ok, bad, sum(x[3] for x in a[1:]), sum(x[3] for x in b[1:]),
            ", ".join("%s %.2f s" % (x[0].split("/")[-1][:60], x[3]) for x in sorted(b[1:], key=lambda r: -r[3])[:3])))
        return 1 if wrong or bad else 0
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


if __name__ == "__main__":
    sys.exit(main())
