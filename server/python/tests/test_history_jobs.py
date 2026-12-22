"""The life of a history import (history.py): deleted while it runs, cut short between any two writes, asked for twice,
its property added or removed meanwhile. What the reports show, and what is kept of its secrets, in every order."""

from __future__ import annotations

import json
import os
import sqlite3
import time
from urllib.parse import parse_qs

import pytest

from conftest import query_db
from test_history import plausible_zip
from tidesight import history, jobs, properties
from tidesight import searchengines as se
from tidesight.config import load
from tidesight.maintenance import purge_site

DAYS = ["2024-01-%02d" % i for i in range(1, 6)]
TOKEN = "T0KEN" * 5
STEPS = len(history.MATOMO_STEPS)


class Killed(BaseException):
    """The process dies here."""


class FakeMatomo:
    """`visits` a day everywhere; `on` maps a method to what happens when it is called; `fail` to its refusal."""

    def __init__(self, visits=10):
        self.visits, self.on, self.fail, self.calls = visits, {}, {}, []

    def __call__(self, method, url, data=None, headers=None, timeout=None):
        q = {k: v[0] for k, v in parse_qs(data.decode()).items()}
        m, (start, end) = q["method"], q["date"].split(",")
        self.calls.append(m)
        if m in self.on:
            self.on.pop(m)()
        if m in self.fail:
            return self.fail[m]
        days = [d for d in DAYS if start <= d <= end]
        n = self.visits
        if m == "VisitsSummary.get":
            doc = {d: {"nb_visits": n, "nb_uniq_visitors": n, "bounce_count": 1, "sum_visit_length": 100} for d in days}
        elif m == "Actions.get":
            doc = {d: {"nb_pageviews": 2 * n} for d in days}
        else:
            doc = {d: [{"label": "x", "code": "fr", "url": "https://shop.example/a", "nb_visits": n, "nb_hits": 2 * n,
                        "entry_nb_visits": n, "exit_nb_visits": n}] for d in days}
        return 200, json.dumps(doc).encode()


@pytest.fixture
def shop(tmp_path, monkeypatch):
    path = tmp_path / "tidesight.toml"
    path.write_text('[server]\ndata_dir = "%s"\n[sites.shop]\norigins = ["https://shop.example"]\n'
                    % str(tmp_path / "data").replace("\\", "/"), encoding="utf-8")
    cfg = load(str(path))
    os.makedirs(cfg.data_dir, exist_ok=True)
    matomo = FakeMatomo()
    monkeypatch.setattr(se, "http_request", matomo)
    return cfg, matomo


def ask(cfg, days=DAYS, site="shop"):
    return history.create_job(cfg, site, "matomo", {"url": "https://m.example/", "id_site": "1", "token": TOKEN,
                                                    "from": days[0], "to": days[-1]}, "admin")


def figures(cfg):
    """{dimension: visits a day} of what the reports read, and which import they come from."""
    rows = query_db(history.db_path(cfg.data_dir), "SELECT dim, job_id, SUM(visits) / COUNT(DISTINCT day) AS n FROM imported "
                    "WHERE dim NOT LIKE 'new%' GROUP BY dim, job_id")
    return {(r["dim"], r["job_id"]): r["n"] for r in rows}



def params(cfg):
    return json.dumps(query_db(history.db_path(cfg.data_dir), "SELECT params FROM history_jobs"))


def rows(cfg):
    return query_db(history.db_path(cfg.data_dir), "SELECT COUNT(*) AS n FROM imported")[0]["n"]


# ---- deleted while it is carried out -----------------------------------------------------------------------------

@pytest.mark.parametrize("when", ["VisitsSummary.get", "Actions.get", "Actions.getPageUrls", "UserCountry.getCountry",
                                  "DevicesDetection.getOsFamilies"])
def test_a_deleted_import_writes_nothing_more(shop, when):
    cfg, matomo = shop
    job = ask(cfg)
    matomo.on[when] = lambda: history.delete_job(cfg, "shop", job)
    assert history.run(cfg, max_seconds=60)[str(job)] == {"gone": True}
    assert rows(cfg) == 0 and history.jobs(cfg, "shop") == []
    assert matomo.calls[-1] in (when, "Actions.get")  # nothing more is asked of the tool either


def test_deleting_and_asking_again_does_not_mix_the_two(shop):
    """The next import may be given the deleted one's number."""
    cfg, matomo = shop
    job = ask(cfg)
    again = []

    def replace():
        history.delete_job(cfg, "shop", job)
        time.sleep(0.002)
        again.append(ask(cfg, DAYS[:2]))
    matomo.on["Referrers.getAll"] = replace
    assert history.run(cfg, max_seconds=60)[str(job)] == {"gone": True}
    assert again == [job] and rows(cfg) == 0
    assert history.jobs(cfg, "shop")[0]["status"] == "queued"
    history.run(cfg, max_seconds=60)
    done = history.jobs(cfg, "shop")[0]
    assert (done["status"], done["days_kept"], done["last_day"]) == ("done", 2, DAYS[1])


def test_deleted_just_before_it_ends(shop, monkeypatch):
    cfg, _ = shop
    job = ask(cfg)
    real = history._end

    def end(*args):
        history.delete_job(cfg, "shop", job)
        return real(*args)
    monkeypatch.setattr(history, "_end", end)
    assert history.run(cfg, max_seconds=60)[str(job)] == {"gone": True}
    assert rows(cfg) == 0 and history.jobs(cfg, "shop") == []


def test_a_property_deleted_with_its_data_during_an_import_keeps_none(shop):
    cfg, matomo = shop
    ask(cfg)
    matomo.on["UserCountry.getCity"] = lambda: purge_site(cfg, "shop", apply=True)
    history.run(cfg, max_seconds=60)
    assert rows(cfg) == 0 and params(cfg) == "[]"


# ---- cut short ------------------------------------------------------------------------------------------------------

@pytest.mark.parametrize("again", [False, True])
@pytest.mark.parametrize("after", [False, True])
@pytest.mark.parametrize("step", range(STEPS + 1))
def test_killed_around_any_write_it_ends_as_if_nothing_happened(shop, monkeypatch, step, after, again):
    cfg, matomo = shop
    if again:
        ask(cfg)
        history.run(cfg, max_seconds=60)
        matomo.visits = 20
    job = ask(cfg)
    real, n = history.Writer.write, [0]

    def write(self, *args):
        n[0] += 1
        if n[0] == step + 1 and not after:
            raise Killed()
        real(self, *args)
        if n[0] == step + 1:
            raise Killed()
    monkeypatch.setattr(history.Writer, "write", write)
    with pytest.raises(Killed):
        history.run(cfg, max_seconds=60)
    if again:  # until the new one is complete, the reports keep the earlier one, whole
        assert set(figures(cfg).values()) == {10} and {j for _, j in figures(cfg)} == {job - 1}
    assert history.run(cfg, max_seconds=60)[str(job)]["done"] is True
    got = figures(cfg)
    assert {j for _, j in got} == {job} and set(got.values()) == {20 if again else 10}
    assert {d for d, _ in got} == {"", "page", "entry", "exit", "source", "medium", "campaign", "channel", "country",
                                   "city", "region", "device", "browser", "os"}
    done = history.jobs(cfg, "shop")[0]
    assert done["rows"] == query_db(history.db_path(cfg.data_dir), "SELECT COUNT(*) AS n FROM imported WHERE job_id = %d" % job)[0]["n"]
    assert TOKEN not in params(cfg)


@pytest.mark.parametrize("outcome", ["done", "failed", "deleted"])
def test_killed_before_the_uploaded_file_goes(shop, monkeypatch, outcome):
    cfg, _ = shop
    folder = history.uploads_dir(cfg.data_dir)
    os.makedirs(folder)
    name = "ab" * 16 + ".zip"
    with open(os.path.join(folder, name), "wb") as fh:
        fh.write(plausible_zip() if outcome != "failed" else b"not a zip")
    job = history.create_job(cfg, "shop", "plausible", {"file": name}, "admin")
    with monkeypatch.context() as m:
        def die(*_):
            raise Killed()
        m.setattr(history, "_remove_upload", die)
        with pytest.raises(Killed):
            history.delete_job(cfg, "shop", job) if outcome == "deleted" else history.run(cfg)
    assert [j["status"] for j in history.jobs(cfg, "shop")] == ([] if outcome == "deleted" else [outcome])
    assert name not in params(cfg)
    history.run(cfg)
    assert os.listdir(folder) == [name]  # it may be one that was just sent
    os.utime(os.path.join(folder, name), (time.time() - 7200,) * 2)
    history.run(cfg)
    assert os.listdir(folder) == []


def test_an_upload_still_waiting_is_kept(shop):
    cfg, _ = shop
    folder = history.uploads_dir(cfg.data_dir)
    os.makedirs(folder)
    name = "cd" * 16 + ".zip"
    with open(os.path.join(folder, name), "wb") as fh:
        fh.write(plausible_zip())
    os.utime(os.path.join(folder, name), (time.time() - 7200,) * 2)
    job = history.create_job(cfg, "shop", "plausible", {"file": name}, "admin")
    assert history.run(cfg)[str(job)]["done"] is True


def test_secrets_an_earlier_version_left_are_forgotten(shop):
    cfg, _ = shop
    job = ask(cfg)
    conn = history.open_db(cfg)
    conn.execute("UPDATE history_jobs SET status = 'failed', error = 'the property no longer exists'")
    conn.close()
    assert TOKEN in params(cfg)
    history.run(cfg)
    assert TOKEN not in params(cfg) and history.jobs(cfg, "shop")[0]["id"] == job


# ---- the property ------------------------------------------------------------------------------------------------------

def test_a_property_added_after_the_job_started(shop):
    """cron read its configuration, then the dashboard added a property and asked for its import."""
    cfg, _ = shop
    properties.update(cfg.data_dir, lambda t: t.update({"new": {"origins": ["https://new.example"]}}))
    job = ask(cfg, site="new")
    assert cfg.site("new") is None
    assert history.run(cfg, max_seconds=60)[str(job)]["done"] is True


def test_a_property_that_is_gone_fails_its_import_and_forgets_the_token(shop):
    cfg, _ = shop
    ask(cfg, site="nowhere")
    history.run(cfg)
    j = history.jobs(cfg, "nowhere")[0]
    assert (j["status"], j["error"]) == ("failed", "the property no longer exists") and TOKEN not in params(cfg)


def test_an_unreadable_configuration_fails_nothing(shop):
    cfg, _ = shop
    properties.update(cfg.data_dir, lambda t: t.update({"new": {"origins": ["https://new.example"]}}))
    job = ask(cfg, site="new")
    path = os.path.join(cfg.data_dir, "properties.json")
    with open(path, encoding="utf-8") as fh:
        good = fh.read()
    with open(path, "w", encoding="utf-8") as fh:
        fh.write("{ half")
    history.run(cfg)
    assert history.jobs(cfg, "new")[0]["state"] == "retrying" and TOKEN in params(cfg)
    with open(path, "w", encoding="utf-8") as fh:
        fh.write(good)
    assert history.run(cfg, max_seconds=60, job_id=job)[str(job)]["done"] is True


# ---- one import after another ------------------------------------------------------------------------------------------

def test_an_import_that_fails_half_way_leaves_the_earlier_one(shop):
    cfg, matomo = shop
    first = ask(cfg)
    history.run(cfg, max_seconds=60)
    before = figures(cfg)
    matomo.visits = 20
    matomo.fail["UserCountry.getCountry"] = (200, b'{"result": "error", "message": "token revoked: no access"}')
    second = ask(cfg)
    history.run(cfg, max_seconds=60)
    assert figures(cfg) == before and {j for _, j in before} == {first}
    assert [(j["id"], j["status"], j["days_kept"]) for j in history.jobs(cfg, "shop")] == [(second, "failed", 0), (first, "done", 5)]
    assert rows(cfg) == sum(1 for _ in query_db(history.db_path(cfg.data_dir), "SELECT 1 FROM imported WHERE job_id = %d" % first))
    history.delete_job(cfg, "shop", second)
    assert figures(cfg) == before
    matomo.fail.clear()
    third = ask(cfg)
    history.run(cfg, max_seconds=60)
    assert {j for _, j in figures(cfg)} == {third} and set(figures(cfg).values()) == {20}


def test_a_first_import_shows_as_it_comes_in(shop):
    cfg, matomo = shop
    matomo.fail["UserCountry.getCountry"] = (503, b"")
    ask(cfg)
    history.run(cfg, max_seconds=60)
    assert {d for d, _ in figures(cfg)} >= {"", "page", "source"} and history.jobs(cfg, "shop")[0]["days_kept"] == 5


def test_only_the_days_of_the_new_import_are_replaced(shop):
    cfg, matomo = shop
    first = ask(cfg)
    history.run(cfg, max_seconds=60)
    matomo.visits = 20
    second = ask(cfg, DAYS[3:])
    history.run(cfg, max_seconds=60)
    assert {j["id"]: j["days_kept"] for j in history.jobs(cfg, "shop")} == {first: 3, second: 2}


@pytest.mark.parametrize("stop", ["VisitsSummary.get", "UserCountry.getCountry"])
def test_an_import_that_waited_does_not_undo_a_later_one(shop, stop):
    cfg, matomo = shop
    matomo.fail[stop] = (503, b"")
    first = ask(cfg)
    assert list(jobs._cron_history(cfg, 60)[str(first)]) == ["retrying"]  # it waits: the schedule did not fail
    j = history.jobs(cfg, "shop")[0]
    assert (j["status"], j["state"]) == ("running", "retrying") and j["retry_at"] > time.time() * 1000 and "503" in j["error"]
    matomo.fail.clear()
    matomo.visits = 20
    second = ask(cfg, DAYS[1:])
    assert list(history.run(cfg, max_seconds=60)) == [str(second)]  # the first waits for its time
    matomo.visits = 10
    history.run(cfg, max_seconds=60, job_id=first)
    j = history.jobs(cfg, "shop")
    assert [(x["id"], x["state"], x["error"], x["days_kept"]) for x in j] == [(second, "done", None, 4), (first, "done", None, 1)]
    per_day = query_db(history.db_path(cfg.data_dir), "SELECT day, dim, SUM(visits) AS n FROM imported WHERE dim IN ('', 'page', 'os') "
                       "GROUP BY day, dim")
    assert {(r["day"] == DAYS[0], r["n"]) for r in per_day} == {(True, 10), (False, 20)}


def test_a_locked_database_is_tried_again_at_the_next_run(shop, monkeypatch):
    cfg, _ = shop
    job = ask(cfg)
    with monkeypatch.context() as m:
        def locked(*_):
            raise sqlite3.OperationalError("database is locked")
        m.setattr(history.Writer, "write", locked)
        with pytest.raises(sqlite3.OperationalError):
            history.run(cfg, max_seconds=60)
    assert history.jobs(cfg, "shop")[0]["status"] == "running"
    assert history.run(cfg, max_seconds=60)[str(job)]["done"] is True
