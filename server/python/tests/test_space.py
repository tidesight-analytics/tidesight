"""Disk space per property, and deleting old history (space.py)."""

from __future__ import annotations

import argparse
import json
import os
import time

import pytest

from conftest import call, query_db
from test_numbers import DAY, T0, counted, raw, traffic, visits  # noqa: F401  (traffic: a fixture)
from tidesight import jobs, maintenance, space, states
from tidesight.enrich import pipeline
from tidesight.enrich.db import JobLock, JobRunning, derived_path
from tidesight.webdb import WebDB
from tidesight.wsgi import create_app

OLD, NEW = T0 - 40 * DAY, T0


def day(ms):
    return time.strftime("%Y-%m-%d", time.gmtime(ms / 1000))


CUT = space.day_start(day(T0 - 10 * DAY))


def record(cfg, site, session, at, kind="replay", size=5000):
    open(os.path.join(cfg.data_dir, "replay.db"), "ab").close()
    conn = maintenance._db(cfg, "replay.db")
    try:
        conn.execute("INSERT INTO chunks(received_at, site_id, site_ok, kind, visitor_id, session_id, page_id, seq, client_ts, meta, encoding, payload) "
                     "VALUES (?, ?, 1, ?, 'v', ?, 'p', 0, ?, '{}', 'gzip', ?)", (at, site, kind, session, at, os.urandom(size)))
    finally:
        conn.close()


def chunks(cfg, where="1"):
    return query_db(os.path.join(cfg.data_dir, "replay.db"), "SELECT COUNT(*) AS n FROM chunks WHERE " + where)[0]["n"]


def replays(cfg):
    return [r["session_key"] for r in query_db(derived_path(cfg.data_dir), "SELECT session_key FROM sessions WHERE has_replay = 1 ORDER BY 1")]


@pytest.fixture
def filled(traffic):  # noqa: F811
    """example: an old and a new visit with a replay each; shop: an old one. Visits: 3 old and 2 new, 4 old."""
    cfg = traffic.cfg
    visits(traffic, "example", 3, at=OLD)   # sess000001 to 3
    visits(traffic, "shop", 4, at=OLD)      # sess000004 to 7
    visits(traffic, "example", 2, at=NEW)   # sess000008 and 9
    record(cfg, "example", "sess000001", OLD)
    record(cfg, "example", "sess000001", OLD, kind="mouse", size=300)
    record(cfg, "example", "sess000008", NEW)
    record(cfg, "shop", "sess000004", OLD, size=40000)
    pipeline.run(cfg)
    assert replays(cfg) == ["example/sess000001", "example/sess000008", "shop/sess000004"]
    return cfg


def test_each_property_has_its_share(filled):
    cfg = filled
    assert space.report(cfg) == {"state": "none"}
    doc = space.measure(cfg)
    assert doc["state"] == "done" and [p["id"] for p in doc["properties"]] == ["shop", "example"]
    shop, example = doc["properties"]
    assert shop["label"] and shop["configured"] and shop["replays"] > example["replays"] > example["trails"] > 0
    assert example["visits"] > shop["visits"] > 0 and example["reports"] > shop["reports"] > 0
    for p in doc["properties"]:
        assert p["total"] == p["visits"] + p["reports"] + p["replays"] + p["trails"]
        for part in ("visits", "reports", "replays", "trails"):
            assert sum(m[part] for m in p["months"].values()) == p[part]
    assert len(example["months"]) == 2 and len(shop["months"]) == 1
    # Together, what the databases take
    used = sum(os.path.getsize(os.path.join(cfg.data_dir, n)) for n in ("events.db", "replay.db", "derived.db"))
    assert abs(sum(p["total"] for p in doc["properties"]) - used) < 0.02 * used
    assert set(doc["shared"]) == {"backups", "locations", "imports", "unused"}


def test_measuring_goes_on_where_it_stopped(filled, monkeypatch):
    cfg = filled
    whole = space.measure(cfg)["properties"]
    monkeypatch.setattr(space, "ROWS", 2)
    doc = space.measure(cfg, max_seconds=0, restart=True)
    assert doc["state"] == "measuring" and doc["progress"] == 0
    looks = {"n": 0}

    def late(deadline):  # the time is up at every third look at the clock: a few rows a call
        looks["n"] += 1
        return looks["n"] % 3 == 0
    monkeypatch.setattr(space, "_late", late)
    seen = []
    while doc["state"] == "measuring":
        seen.append(doc["progress"])
        doc = space.measure(cfg, max_seconds=4)
    assert len(seen) > 2 and seen == sorted(seen) and doc["properties"] == whole


def test_replays_only(filled):
    cfg = filled
    before = counted(cfg)
    dry = space.prune(cfg, "example", "replays", CUT)
    assert dry["rows"] == 1 and dry["bytes"] > 5000 and chunks(cfg) == 4
    done = space.prune(cfg, "example", "replays", CUT, apply=True)
    assert (done["rows"], done["bytes"], done["done"]) == (dry["rows"], dry["bytes"], True)
    assert chunks(cfg, "site_id = 'example' AND kind = 'replay'") == 1 and chunks(cfg, "kind = 'mouse'") == 1
    assert chunks(cfg, "site_id = 'shop'") == 1
    assert replays(cfg) == ["example/sess000008", "shop/sess000004"] and counted(cfg) == before  # the visits stay
    assert space.prune(cfg, "example", "recordings", CUT, apply=True)["rows"] == 1 and chunks(cfg, "kind = 'mouse'") == 0


def test_everything_before_a_day(filled):
    cfg = filled
    dry = space.prune(cfg, "example", "all", CUT)
    done = space.prune(cfg, "example", "all", CUT, apply=True)
    assert dry["rows"] == done["rows"] and dry["bytes"] == done["bytes"]
    assert counted(cfg) == 5  # the reports show what they had until they are computed again
    assert "rebuilt" in pipeline.run(cfg)
    assert counted(cfg) == 2 and counted(cfg, "shop") == 4
    assert replays(cfg) == ["example/sess000008", "shop/sess000004"]
    assert raw(cfg, "SELECT COUNT(*) AS n FROM raw_hits WHERE request_id != 0")[0]["n"] == 6


def test_archives_are_pruned_too(filled):
    cfg = filled
    maintenance.archive(cfg, day(T0 - 20 * DAY), apply=True)
    assert raw(cfg, "SELECT COUNT(*) AS n FROM raw_requests WHERE received_at < %d AND site_id = 'example'" % CUT)[0]["n"] == 0
    space.prune(cfg, "example", "all", CUT, apply=True)
    pipeline.run(cfg)
    assert counted(cfg) == 2 and counted(cfg, "shop") == 4


def test_visits_after_a_prune_are_counted(filled, traffic):  # noqa: F811
    cfg = filled
    space.prune(cfg, "example", "all", T0 + DAY, apply=True)
    pipeline.run(cfg)
    visits(traffic, "example", 6, at=T0 + DAY)
    pipeline.run(cfg)
    assert counted(cfg) == 6


def admin(app, method, endpoint, body=None, query=""):
    return call(app, method=method, path="/dashboard/api/" + endpoint, query=query, body=json.dumps(body).encode() if body is not None else b"",
                headers={"Content-Type": "application/json", "X-Tidesight": "1"})


def test_asked_for_in_the_dashboard(filled, monkeypatch):
    cfg = filled
    app = create_app(config=cfg, auth=False)
    assert admin(app, "GET", "space").json() == {"state": "none", "prunes": []}
    assert admin(app, "POST", "space", {}).json()["state"] == "done"
    ask = {"sites": ["example", "shop"], "what": "replays", "before": day(CUT)}
    for wrong in ({"sites": []}, {"sites": "example"}, {"what": "visits"}, {"before": "soon"}, {"before": "2026-13-45"},
                  {"before": "2999-01-01"}):
        assert admin(app, "POST", "prunes", dict(ask, **wrong)).code == 400
    assert admin(app, "POST", "prunes", dict(ask, sites=["nobody"])).code == 404
    assert len(admin(app, "POST", "prunes", ask).json()["prunes"]) == 2
    assert len(admin(app, "POST", "prunes", ask).json()["prunes"]) == 2  # asked twice, done once
    assert [p["site_id"] for p in states.read(cfg)["prunes"]] == ["example", "shop"] and chunks(cfg) == 4
    shop = [p["id"] for p in WebDB(cfg.data_dir).prunes() if p["site_id"] == "shop"][0]
    assert [p["site_id"] for p in admin(app, "DELETE", "prune", query="id=%d" % shop).json()["prunes"]] == ["example"]
    assert admin(app, "DELETE", "prune", query="id=%d" % shop).code == 404

    lock = JobLock(cfg.data_dir)
    assert lock.acquire()
    with pytest.raises(JobRunning):
        space.prune_queued(cfg)
    lock.release()
    with monkeypatch.context() as m:
        m.setattr(states, "derived", lambda cfg: {"state": "rebuilding"})
        with pytest.raises(JobRunning):
            space.prune_queued(cfg)
    assert chunks(cfg) == 4
    space.prune_queued(cfg)
    assert chunks(cfg) == 3 and states.read(cfg)["prunes"] == [] and space.prune_queued(cfg) == {}
    last = admin(app, "GET", "space").json()["prunes"][0]
    assert last["rows"] == 1 and last["bytes"] > 5000 and last["finished_at"] >= last["started_at"]


def test_a_long_prune_goes_on_at_the_next_run(filled, monkeypatch):
    cfg = filled
    for i in range(6):
        record(cfg, "shop", "sess000005", OLD + i)
    WebDB(cfg.data_dir).add_prunes(["shop"], "replays", CUT, "me")
    monkeypatch.setattr(space, "CHUNK_BATCH", 2)
    answers = iter([False, False, False, True])  # the queue, two batches, then the time is up
    with monkeypatch.context() as m:
        m.setattr(space, "_late", lambda deadline: next(answers))
        space.prune_queued(cfg)
    waiting = WebDB(cfg.data_dir).prunes(waiting=True)
    assert len(waiting) == 1 and waiting[0]["rows"] == 4 and waiting[0]["started_at"] and chunks(cfg, "site_id = 'shop'") == 3
    space.prune_queued(cfg)
    done = WebDB(cfg.data_dir).prunes()[0]
    assert done["rows"] == 7 and done["finished_at"] and chunks(cfg, "site_id = 'shop'") == 0


def test_the_file_gets_smaller(filled):
    cfg = filled
    for i in range(40):
        record(cfg, "shop", "sess000005", OLD + i, size=20000)
    path = os.path.join(cfg.data_dir, "replay.db")
    size = os.path.getsize(path)
    WebDB(cfg.data_dir).add_prunes(["shop"], "replays", CUT, None)
    assert "replay.db" in space.prune_queued(cfg)["shrunk"] and os.path.getsize(path) < size / 4


def test_the_commands(filled):
    cfg = filled
    assert [r["id"] for r in jobs.cmd_space(cfg, argparse.Namespace())["mb"]] == ["shop", "example"]
    args = dict(site=None, all=True, what="replays", before=day(CUT), apply=False)
    assert sum(p["rows"] for p in jobs.cmd_prune(cfg, argparse.Namespace(**args))["pruned"]) == 2 and chunks(cfg) == 4
    jobs.cmd_prune(cfg, argparse.Namespace(**dict(args, apply=True)))
    assert chunks(cfg) == 2
    for wrong in (dict(args, all=False), dict(args, site=["shop"]), dict(args, before="soon")):
        with pytest.raises(SystemExit):
            jobs.cmd_prune(cfg, argparse.Namespace(**wrong))
