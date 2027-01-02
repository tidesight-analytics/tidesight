"""The scheduled run (`jobs.py cron`): one job's failure never stops the others, and what happened can be read in one
place (cron.json, the `state` of `jobs.py status` and of the API's `status`)."""

from __future__ import annotations

import argparse
import base64
import json
import os
import sqlite3
import time

import pytest

from tidesight import history, jobs, maintenance, searchengines, states, updates, webcheck
from tidesight.auth import hash_password
from tidesight.config import load
from tidesight.enrich import geo_update, pipeline
from tidesight.enrich.db import REBUILD_FILE, JobLock
from tidesight.webdb import WebDB
from tidesight.wsgi import create_app

from conftest import call

ARGS = argparse.Namespace(max_seconds=5.0)


def test_a_property_is_added_once(tmp_path):
    path = tmp_path / "tidesight.toml"
    path.write_text('[server]\ndata_dir = "%s"\n' % str(tmp_path).replace("\\", "/"), encoding="utf-8")

    def add(*addresses, id=None):
        return jobs.cmd_property(load(str(path)), argparse.Namespace(action="add", addresses=list(addresses), name=None, timezone=None, id=id, preset=None))

    first = add("example.com", "www.example.com")
    again = add("https://EXAMPLE.com/shop")
    assert first["id"] == again["id"] == "example-com" and "note" in again and "note" not in first
    with pytest.raises(SystemExit) as said:
        add("example.com", "new.example")
    assert "example-com" in str(said.value)
    assert add("example.com", id="second")["id"] == "second" and add("localhost:3000")["id"] != add("localhost:4000")["id"]
    assert len(jobs.cmd_property(load(str(path)), argparse.Namespace(action="list"))["properties"]) == 4


@pytest.fixture
def made(tmp_path, monkeypatch):
    """A configuration, with every job of the run that would use the network or take time replaced by a note."""
    ran = []
    monkeypatch.setattr(webcheck, "check", lambda cfg: ran.append("web_check") or {})
    monkeypatch.setattr(searchengines, "run", lambda cfg, **kw: ran.append("search_engines") or {})
    monkeypatch.setattr(history, "run", lambda cfg, **kw: ran.append("history") or {})
    monkeypatch.setattr(updates, "due", lambda cfg: False)
    monkeypatch.setattr(updates, "run_requested", lambda cfg, **kw: ran.append("update"))

    def make(extra=""):
        path = tmp_path / "tidesight.toml"
        path.write_text('[server]\ndata_dir = "%s"\n[sites.shop]\norigins = ["https://shop.example.com"]\n%s'
                        % ((tmp_path / "data").as_posix(), extra), encoding="utf-8")
        cfg = load(str(path))
        os.makedirs(cfg.data_dir, exist_ok=True)
        cfg.ran = ran
        return cfg
    return make


def basic(user, password):
    return {"Authorization": "Basic " + base64.b64encode(("%s:%s" % (user, password)).encode()).decode()}


def fail(exc):
    def raising(*args, **kw):
        raise exc
    return raising


def step(cfg, name):
    return states.cron(cfg)["steps"][name]


def test_a_run_that_goes_well(made):
    cfg = made()
    assert states.cron(cfg) == {"state": "never", "started_by": "schedule", "started_at": None, "finished_at": None, "steps": {}}
    out = jobs.cmd_cron(cfg, ARGS)
    assert "failed" not in out and "enrich" in out
    now = states.cron(cfg)
    assert now["state"] == "ok" and now["started_at"] <= now["finished_at"]
    assert set(now["steps"]) == {"enrich", "purged", "pruned", "web_check", "search_engines", "history", "update_settled", "update"}
    assert step(cfg, "enrich")["state"] == "ok" and step(cfg, "enrich")["error"] is None


def test_reports_open_before_the_first_visit(made):
    cfg = made()
    app = create_app(cfg.path, auth=False)
    ask = lambda: call(app, path="/dashboard/api/overview", query="site=shop&period=today")  # noqa: E731
    r = ask()
    assert r.code == 503 and b"has not run" in r.body
    assert jobs.cmd_cron(cfg, ARGS)["enrich"]["note"] == "no visit yet"
    r = ask()
    assert r.code == 200 and json.loads(r.body)["totals"]["visitors"] == 0


def test_a_job_that_fails_does_not_stop_the_next_ones(made, monkeypatch):
    cfg = made()
    with monkeypatch.context() as m:
        m.setattr(pipeline, "run", fail(sqlite3.DatabaseError("database disk image is malformed")))
        m.setattr(webcheck, "check", fail(OSError("no route")))
        out = jobs.cmd_cron(cfg, ARGS)
    assert out["enrich"] == {"error": "database disk image is malformed"} and out["web_check"] == {"error": "no route"}
    assert out["failed"] == ["enrich", "web_check"] and cfg.ran == ["search_engines", "history", "update"]
    assert states.cron(cfg)["state"] == "failed"
    first = step(cfg, "enrich")
    assert (first["state"], first["error"]) == ("failed", "database disk image is malformed")
    with monkeypatch.context() as m:
        m.setattr(pipeline, "run", fail(RuntimeError("something else")))  # not "another run holds the lock"
        assert jobs.cmd_cron(cfg, ARGS)["enrich"] == {"error": "something else"}
    again = step(cfg, "enrich")
    assert again["since"] == first["since"] and again["at"] >= first["at"]  # failing since the first time
    assert "failed" not in jobs.cmd_cron(cfg, ARGS)
    assert states.cron(cfg)["state"] == "ok" and "since" not in step(cfg, "enrich")


def test_a_message_for_the_command_line_does_not_end_the_run(made, monkeypatch):
    cfg = made()
    monkeypatch.setattr(searchengines, "run", fail(SystemExit("name the engine")))
    assert jobs.cmd_cron(cfg, ARGS)["search_engines"] == {"error": "name the engine"} and "update" in cfg.ran


def test_offline_leaves_out_what_asks_other_servers(made, monkeypatch):
    cfg = made('[enrich]\ngeo_refresh_days = 14\n')
    ran = cfg.ran
    monkeypatch.setattr(jobs, "geo_refresh", lambda cfg, **kw: ran.append("geo_update") or {})
    out = jobs.cmd_cron(cfg, argparse.Namespace(max_seconds=5.0, offline=True))
    assert "enrich" in out and ran == []
    jobs.cmd_cron(cfg, ARGS)
    assert sorted(ran) == ["geo_update", "history", "search_engines", "update", "web_check"]


def test_maxmind_without_its_account_leaves_the_other_databases(made, monkeypatch):
    cfg = made('[enrich]\ngeo_refresh_days = 14\nmaxmind_license_key = "k"\ngeo_mirror = false\n')
    monkeypatch.setattr(geo_update, "download_dbip", lambda dest, kinds, until=None: cfg.ran.append("dbip") or [])
    out = jobs.cmd_cron(cfg, ARGS)
    assert out["failed"] == ["geo_update"] and "dbip" in cfg.ran and "update" in cfg.ran
    assert "maxmind_account_id" in step(cfg, "geo_update")["error"]
    with open(os.path.join(cfg.data_dir, "geo-update.json"), encoding="utf-8") as fh:
        assert "maxmind_account_id" in json.load(fh)["error"]
    before = step(cfg, "geo_update")
    assert "failed" not in jobs.cmd_cron(cfg, ARGS)  # tried again in 6 hours: until then, it still failed
    assert step(cfg, "geo_update") == before and states.cron(cfg)["state"] == "failed"
    with pytest.raises(SystemExit, match="maxmind_account_id"):
        jobs.cmd_geo_update(cfg, argparse.Namespace(source="maxmind"))


def test_an_enrichment_under_way_elsewhere_is_no_failure(made):
    cfg = made()
    with JobLock(cfg.data_dir):
        out = jobs.cmd_cron(cfg, ARGS)
    assert list(out["enrich"]) == ["skipped"] and "failed" not in out
    assert step(cfg, "enrich")["state"] == "skipped" and states.cron(cfg)["state"] == "ok"


def test_a_run_that_is_stopped(made, monkeypatch):
    cfg = made()
    jobs.cmd_cron(cfg, ARGS)
    finished = states.cron(cfg)["finished_at"]
    for _ in range(2):  # the host stops every run during the same job
        with monkeypatch.context() as m, pytest.raises(KeyboardInterrupt):
            m.setattr(history, "run", fail(KeyboardInterrupt()))
            jobs.cmd_cron(cfg, ARGS)
        time.sleep(0.01)
    now = states.cron(cfg)
    assert now["state"] == "running" and now["finished_at"] == finished
    later = int(time.time() * 1000) + states.CRON_QUIET_MS + 1000
    assert states.cron(cfg, now_ms=later)["state"] == "interrupted"
    jobs.cmd_cron(cfg, ARGS)
    assert states.cron(cfg, now_ms=later)["state"] == "ok"


def test_a_run_that_takes_hours_to_rebuild(made):
    cfg = made()
    jobs.cmd_cron(cfg, ARGS)
    states.cron_started(cfg)
    now = int(time.time() * 1000)
    later = now + states.CRON_STOPPED_MS + 1000
    alive = {"done": 1, "total": 9, "started_at": now, "updated_at": later - 5000}
    with open(os.path.join(cfg.data_dir, REBUILD_FILE), "w", encoding="utf-8") as fh:
        json.dump(alive, fh)
    assert states.cron(cfg, now_ms=later)["state"] == "running"
    assert states.cron(cfg, now_ms=later + states.CRON_QUIET_MS)["state"] == "stopped"


def test_runs_that_nothing_starts_any_more(made, monkeypatch):
    cfg = made()
    jobs.cmd_cron(cfg, ARGS)
    later = int(time.time() * 1000) + states.CRON_STOPPED_MS + 1000
    assert states.cron(cfg)["state"] == "ok" and states.cron(cfg, now_ms=later)["state"] == "stopped"
    states.cron_started(cfg)  # the last one was cut short
    assert states.cron(cfg, now_ms=later + 1000)["state"] == "stopped"
    monkeypatch.setattr(states, "STARTED_BY", "visits")  # nobody came
    assert states.cron(cfg, now_ms=later + 1000)["state"] == "interrupted"
    states.cron_finished(cfg)
    assert states.cron(cfg, now_ms=later + 1000)["state"] == "ok"


def test_a_failure_stays_until_the_job_has_run(made, monkeypatch):
    cfg = made()
    with monkeypatch.context() as m:
        m.setattr(pipeline, "run", fail(ValueError("odd")))
        jobs.cmd_cron(cfg, ARGS)
    failed = step(cfg, "enrich")
    with JobLock(cfg.data_dir):
        out = jobs.cmd_cron(cfg, ARGS)
    assert list(out["enrich"]) == ["skipped"] and step(cfg, "enrich") == failed and states.cron(cfg)["state"] == "failed"
    jobs.cmd_cron(cfg, ARGS)
    assert states.cron(cfg)["state"] == "ok"


def test_what_a_job_could_not_do_is_a_failure(made, monkeypatch):
    cfg = made()
    monkeypatch.setattr(history, "run", lambda *a, **k: {"3": {"rows": 1, "done": True}, "4": {"error": "Matomo refused: no token"}})
    monkeypatch.setattr(maintenance, "purge_queued", lambda cfg: {"a": "skipped: the site is configured", "b": "postponed: disk I/O error", "c": "waiting: enrichment is running"})
    out = jobs.cmd_cron(cfg, ARGS)
    assert out["failed"] == ["purged", "history"] and out["history"]["3"]["done"]
    assert step(cfg, "history")["error"] == "Matomo refused: no token" and step(cfg, "purged")["error"] == "b: postponed: disk I/O error"


def test_the_record_never_stops_the_jobs(made, monkeypatch):
    cfg = made()
    path = os.path.join(cfg.data_dir, states.CRON_FILE)
    for text in ("", "[]", '{"steps": [1]}', '{"steps": {"enrich": 3}, "started_at": 1}'):  # cut short, or another shape
        with open(path, "w", encoding="utf-8") as fh:
            fh.write(text)
        assert states.cron(cfg)["steps"] == {}
        jobs.cmd_cron(cfg, ARGS)
        assert states.cron(cfg)["state"] == "ok"
    monkeypatch.setattr(states, "write_json", fail(OSError("No space left on device")))
    assert "failed" not in jobs.cmd_cron(cfg, ARGS)


def test_the_exit_code_says_that_a_job_failed(made, monkeypatch, capsys):
    cfg = made()
    argv = ["-q", "--config", cfg.path, "cron"]
    assert jobs.main(argv) == 0
    monkeypatch.setattr(history, "run", fail(ValueError("odd")))
    assert jobs.main(argv) == 1 and capsys.readouterr().out == ""


def test_status_says_what_is_going_on(made, monkeypatch, capsys):
    cfg = made('[dashboard]\nusers = { owner = "%s", guest = "%s" }\nadmins = ["owner"]\n'
               % (hash_password("owner-pass", iterations=1000), hash_password("guest-pass", iterations=1000)))
    assert jobs.main(["--config", cfg.path, "status"]) == 0
    told = json.loads(capsys.readouterr().out)["state"]
    assert told.pop("runtime")["name"] in ("Python", "PHP")
    assert told == {
        "access": "ready", "cron": {"state": "never", "started_by": "schedule", "started_at": None, "finished_at": None, "steps": {}},
        "derived": {"state": "empty"}, "deletions": [], "prunes": [], "update": "idle"}
    assert not os.path.exists(os.path.join(cfg.data_dir, "web.db"))  # asking creates nothing
    WebDB(cfg.data_dir).add_purge("old", "owner")
    monkeypatch.setattr(history, "run", fail(OSError("cannot open /home/someone/data/history.db")))
    monkeypatch.setattr(jobs, "_cron_purge", lambda cfg: {"old": "postponed: enrichment is running"})
    jobs.cmd_cron(cfg, ARGS)
    app = create_app(cfg.path)
    seen = {}
    for user in ("owner", "guest"):
        seen[user] = call(app, "GET", "/dashboard/api/status", headers=basic(user, user + "-pass")).json()["state"]
        assert [d["site_id"] for d in seen[user]["deletions"]] == ["old"]
        assert seen[user]["cron"]["state"] == "failed" and seen[user]["cron"]["steps"]["history"]["state"] == "failed"
    assert "/home/someone" in seen["owner"]["cron"]["steps"]["history"]["error"]
    assert "error" not in seen["guest"]["cron"]["steps"]["history"]  # it may hold paths of the server
