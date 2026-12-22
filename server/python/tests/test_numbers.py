"""Raw visits keep their numbers: SQLite gives the number of a deleted last row again, and enrichment and the archives go by them."""

from __future__ import annotations

import os
import sqlite3
import time

import pytest

from conftest import query_db
from test_enrich import Traffic, T0, make_config, pv
from tidesight.api import Api
from tidesight.enrich import pipeline
from tidesight.enrich.db import derived_path
from tidesight.maintenance import archive, privacy_clean, purge_site

DAY = 86400000
TWO = '\n[sites.shop]\norigins = ["https://shop.example"]\ntimezone = "UTC"\n'


@pytest.fixture
def traffic(tmp_path, monkeypatch):
    cfg = make_config(tmp_path, TWO)
    cfg.enrich["geo_dir"] = ""
    tr = Traffic(cfg, monkeypatch)
    tr.cfg = cfg
    tr.n = 0
    return tr


def visits(tr, site, count, at=T0):
    origin = "https://example.com" if site == "example" else "https://shop.example"
    for _ in range(count):
        tr.n += 1
        tr.batch(at + tr.n * 1000, "visitor%06d" % tr.n, "sess%06d" % tr.n, [pv("e%d" % tr.n, "p%d" % tr.n, origin + "/", at + tr.n * 1000)], site=site, origin=origin)


def counted(cfg, site="example"):
    return query_db(derived_path(cfg.data_dir), "SELECT COUNT(*) AS n FROM pageviews WHERE site_id = ?", (site,))[0]["n"]


def raw(cfg, sql):
    return query_db(os.path.join(cfg.data_dir, "events.db"), sql)


def test_visits_after_a_property_was_deleted(traffic):
    cfg = traffic.cfg
    visits(traffic, "example", 3)
    visits(traffic, "shop", 20)
    pipeline.run(cfg)
    purge_site(cfg, "shop", apply=True)
    visits(traffic, "example", 8)
    done = pipeline.run(cfg)
    assert done["hits"] == 8 and "rebuilt" not in done and counted(cfg) == 11
    assert pipeline.run(cfg, rebuild=True)["hits"] == 11 and counted(cfg) == 11
    # One empty row holds the place, however many deletions there were.
    visits(traffic, "shop", 2)
    purge_site(cfg, "shop", apply=True)
    assert raw(cfg, "SELECT COUNT(*) AS n FROM raw_hits WHERE request_id = 0")[0]["n"] == 1
    assert raw(cfg, "SELECT COUNT(*) AS n FROM raw_hits WHERE site_id = 'shop'")[0]["n"] == 0


def test_visits_after_every_raw_visit_expired(traffic):
    cfg = traffic.cfg
    visits(traffic, "example", 5)
    pipeline.run(cfg)
    cfg.retention["raw_days"] = 30
    done = privacy_clean(cfg, apply_retention=True, apply=True, backup_first=False, now_ms=T0 + 60 * DAY)
    assert done["steps"]["retention"]["raw_requests"] == 5
    assert privacy_clean(cfg, apply_retention=True, apply=False, now_ms=T0 + 60 * DAY)["steps"]["retention"]["raw_requests"] == 0
    pipeline.run(cfg)
    visits(traffic, "example", 2, T0 + 60 * DAY)
    assert min(r["id"] for r in raw(cfg, "SELECT id FROM raw_hits WHERE request_id > 0")) > 5
    assert pipeline.run(cfg)["hits"] == 2


def test_visits_after_the_fingerprints_were_deleted(traffic):
    cfg = traffic.cfg
    visits(traffic, "example", 2)
    traffic.batch(T0 + 9000, "visitor000001", "sess000001", [dict(pv("f1", "p1", "https://example.com/", T0 + 9000), t="fp")])
    last = raw(cfg, "SELECT MAX(id) AS n FROM raw_hits")[0]["n"]
    assert privacy_clean(cfg, drop_fingerprint=True, apply=True, backup_first=False)["steps"]["fingerprint"]["fp_hits"] == 1
    visits(traffic, "example", 1)
    assert raw(cfg, "SELECT MAX(id) AS n FROM raw_hits")[0]["n"] > last + 1


def test_the_last_hit_is_a_visitor_s(traffic):
    cfg = traffic.cfg
    told = lambda: [f(*a)["last_hit"] for f, a in ((Api(cfg)._freshness, ()), (Api(cfg).ep_status, ({}, False)))]  # noqa: E731
    visits(traffic, "example", 3)
    before = told()
    visits(traffic, "shop", 3, T0 - DAY)
    purge_site(cfg, "shop", apply=True)
    assert told() == before and before[0] == before[1] < time.time() * 1000 - DAY
    purge_site(cfg, "example", apply=True)
    assert told() == [None, None]


def test_numbers_that_an_earlier_version_gave_twice(traffic):
    cfg = traffic.cfg
    visits(traffic, "example", 3)
    visits(traffic, "shop", 9)
    pipeline.run(cfg)
    conn = sqlite3.connect(os.path.join(cfg.data_dir, "events.db"))
    conn.execute("DELETE FROM raw_hits WHERE site_id = 'shop'")
    conn.execute("DELETE FROM raw_requests WHERE site_id = 'shop'")
    conn.commit()
    conn.close()
    visits(traffic, "example", 4)
    done = pipeline.run(cfg)
    assert done["rebuilt"] and counted(cfg) == 7
    assert "rebuilt" not in pipeline.run(cfg)


def test_a_backup_put_back_is_read_again_in_slices(traffic, monkeypatch):
    cfg = traffic.cfg
    cfg.enrich["batch_size"] = 3
    monkeypatch.setattr(pipeline, "REBUILDS_IN_SLICES", True)
    visits(traffic, "example", 12)
    path = os.path.join(cfg.data_dir, "events.db")
    kept = sqlite3.connect(":memory:")
    with sqlite3.connect(path) as conn:
        conn.backup(kept)
    conn.close()
    visits(traffic, "example", 8)
    while pipeline.run(cfg, max_seconds=0)["hits"]:
        pass
    assert counted(cfg) == 20
    monkeypatch.setattr(pipeline, "PIPELINE_VERSION", 998)  # and a rebuild had gone further than the backup does
    for _ in range(5):
        pipeline.run(cfg, max_seconds=0)
    with sqlite3.connect(path) as conn:
        kept.backup(conn)
    conn.close()
    visits(traffic, "example", 2)
    for _ in range(8):
        pipeline.run(cfg, max_seconds=0)
    assert counted(cfg) == 14 and "rebuilt" not in pipeline.run(cfg, max_seconds=0)


def test_visits_that_arrive_while_a_backup_put_back_is_read_again(traffic, monkeypatch):
    cfg = traffic.cfg
    cfg.enrich["batch_size"] = 3
    monkeypatch.setattr(pipeline, "REBUILDS_IN_SLICES", True)
    visits(traffic, "example", 12)
    path = os.path.join(cfg.data_dir, "events.db")
    kept = sqlite3.connect(":memory:")
    with sqlite3.connect(path) as conn:
        conn.backup(kept)
    conn.close()
    visits(traffic, "example", 4)
    while pipeline.run(cfg, max_seconds=0)["hits"]:
        pass
    with sqlite3.connect(path) as conn:
        kept.backup(conn)
    conn.close()
    pipeline.run(cfg, max_seconds=0)
    visits(traffic, "example", 6)  # they take the four numbers that were given before, and go beyond
    for _ in range(12):
        pipeline.run(cfg, max_seconds=0)
    seen = {r["session_key"].split("/")[1] for r in query_db(derived_path(cfg.data_dir), "SELECT session_key FROM sessions")}
    assert seen == {r["session_id"] for r in raw(cfg, "SELECT DISTINCT session_id FROM raw_hits")} and counted(cfg) == 18


def test_the_archive_never_writes_over_what_it_holds(traffic):
    cfg = traffic.cfg
    total = 0
    for i in range(3):
        visits(traffic, "example", 4, T0 + i * DAY)
        total += 4
        pipeline.run(cfg)
        assert counted(cfg) == total
        archive(cfg, before="2026-12-01", apply=True)  # everything there is, each time
    held = query_db(os.path.join(cfg.data_dir, "archive", "events-2026.db"), "SELECT id FROM raw_hits")
    here = raw(cfg, "SELECT id FROM raw_hits")
    ids = [r["id"] for r in held + here]
    assert len(ids) == len(set(ids)) == total and len(here) == 1
    assert pipeline.run(cfg, rebuild=True)["hits"] == total and counted(cfg) == total
