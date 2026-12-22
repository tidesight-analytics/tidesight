"""Rebuilding derived.db: a rebuild that is stopped (a host that limits how long a program runs) goes on where it was,
gives what an uninterrupted one gives, and never brings back what was deleted or cleaned meanwhile."""

from __future__ import annotations

import copy
import json
import os
import shutil
import sqlite3
import subprocess
import sys

import pytest

from conftest import query_db
from test_enrich import _dump, world  # noqa: F401  (fixture)
from tidesight import states
from tidesight.config import Config
from tidesight.enrich import identity, pipeline
from tidesight.enrich.db import derived_path
from tidesight.maintenance import privacy_clean, purge_site

HERE = os.path.dirname(os.path.abspath(__file__))
# A run of its own that ends at a given place as a killed program does: nothing after it runs, not even a rollback.
KILLED = r"""
import json, os, sys
raw, path, place, count = json.load(open(sys.argv[1], encoding="utf-8")), sys.argv[2], sys.argv[3], int(sys.argv[4])
from tidesight.config import Config
from tidesight.enrich import identity, pipeline, rollup
pipeline.PIPELINE_VERSION = 999
owner, name = {"batch": (pipeline.Enricher, "_batch"), "identity": (identity, "run"), "rollup": (rollup, "rollup_day"),
               "carried": (pipeline.Enricher, "_carry_rollups"), "swap": (pipeline.Enricher, "_swap"),
               "swapped": (pipeline.Enricher, "_swap")}[place]
real, calls = getattr(owner, name), []
def stopped(*args, **kw):
    calls.append(1)
    if len(calls) == count and place not in ("carried", "swapped"):
        os._exit(9)
    out = real(*args, **kw)
    if len(calls) == count:
        os._exit(9)
    return out
setattr(owner, name, stopped)
pipeline.run(Config(raw, path))
"""


NOW = pipeline.PIPELINE_VERSION


@pytest.fixture
def old(world, monkeypatch):  # noqa: F811
    """Derived data made by an earlier version, in batches of three hits; what a rebuild must give is in `expected`."""
    raw = copy.deepcopy(world.raw)
    raw["enrich"]["batch_size"] = 3
    cfg = Config(raw, world.path)
    pipeline.run(cfg)
    monkeypatch.setattr(pipeline, "PIPELINE_VERSION", 999)
    other = copy.deepcopy(raw)
    other["server"]["data_dir"] = cfg.data_dir + "-other"
    shutil.copytree(cfg.data_dir, other["server"]["data_dir"])
    whole = Config(other, world.path)
    assert pipeline.run(whole)["hits"] == 30
    cfg.expected = tables(whole)
    return cfg


def tables(cfg):
    """Everything derived (not the statistics SQLite keeps for its query planner)."""
    return {name: rows for name, rows in _dump(derived_path(cfg.data_dir)).items() if not name.startswith("sqlite_")}


def kill(cfg, tmp_path, place, count=1):
    raw = tmp_path / "raw.json"
    raw.write_text(json.dumps(cfg.raw), encoding="utf-8")
    env = dict(os.environ, PYTHONPATH=os.path.dirname(HERE))
    done = subprocess.run([sys.executable, "-c", KILLED, str(raw), str(cfg.path), place, str(count)], env=env)
    assert done.returncode == 9


def leftovers(cfg):
    return [n for n in os.listdir(cfg.data_dir) if ".next" in n or n == "rebuild.json"]


@pytest.mark.parametrize("place,count,left", [
    ("batch", 1, 30),     # nothing was committed: from the first hit
    ("batch", 5, 18),     # four batches of three were
    ("identity", 1, 0),
    ("rollup", 3, 0),
    ("carried", 1, 0),
    ("swap", 1, 0),
    ("swapped", 1, None),  # in place already
])
def test_a_rebuild_goes_on_where_it_was_stopped(old, tmp_path, place, count, left):
    kill(old, tmp_path, place, count)
    now = states.derived(old)
    assert now["state"] == "rebuilding" and now["total"] == 30
    if left is None:
        done = pipeline.run(old)
        assert "rebuilt" not in done and done["hits"] == 0
    else:
        assert query_db(derived_path(old.data_dir), "SELECT COUNT(*) AS n FROM sessions")[0]["n"] > 0  # still the old one
        done = pipeline.run(old)
        assert done["rebuilt"] and done["hits"] == left
    assert tables(old) == old.expected
    assert states.derived(old) == {"state": "current"} and leftovers(old) == []
    assert pipeline.run(old)["hits"] == 0


def test_a_rebuild_in_slices(old, monkeypatch):
    """What PHP does: one slice of time after another, and the end in a slice of its own."""
    monkeypatch.setattr(pipeline, "REBUILDS_IN_SLICES", True)
    for n in range(10):
        done = pipeline.run(old, max_seconds=-1)
        assert done["goes_on"] and done["hits"] == 3 and "identity" not in done
        now = states.derived(old)
        assert (now["state"], now["total"]) == ("rebuilding", 30)
        assert query_db(derived_path(old.data_dir), "SELECT COUNT(*) AS n FROM sessions")[0]["n"] > 0  # still the old one
    done = pipeline.run(old, max_seconds=-1)
    assert done["rebuilt"] and done["hits"] == 0 and "goes_on" not in done
    assert tables(old) == old.expected
    assert states.derived(old) == {"state": "current"} and leftovers(old) == []


def test_a_rebuild_stopped_again_and_again_ends(old, tmp_path):
    for _ in range(4):  # two batches a run: 24 of the 30 hits
        kill(old, tmp_path, "batch", 3)
    assert states.derived(old)["done"] >= 18  # where the last run started, or further (said once a second)
    assert pipeline.run(old)["hits"] == 6
    assert tables(old) == old.expected


@pytest.mark.parametrize("why", ["another version", "asked for by hand", "damaged", "not a database"])
def test_when_a_rebuild_starts_from_the_first_hit(old, tmp_path, monkeypatch, why):
    kill(old, tmp_path, "batch", 5)
    path = derived_path(old.data_dir) + ".next"
    if why == "another version":
        monkeypatch.setattr(pipeline, "PIPELINE_VERSION", 1000)
    if why == "damaged":
        conn = sqlite3.connect(path)
        conn.execute("PRAGMA wal_checkpoint(TRUNCATE)")
        conn.execute("DROP TABLE job_state")
        conn.close()
    if why == "not a database":
        for name in os.listdir(old.data_dir):
            if name in ("derived.db.next-wal", "derived.db.next-shm"):
                os.remove(os.path.join(old.data_dir, name))
        with open(path, "wb") as fh:
            fh.write(b"half a file" * 1000)
    done = pipeline.run(old, rebuild=why == "asked for by hand")
    assert done["rebuilt"] and done["hits"] == 30
    assert tables(old) == old.expected and leftovers(old) == []


def test_damage_found_on_the_way_is_not_gone_on_with(old, tmp_path, monkeypatch):
    kill(old, tmp_path, "batch", 5)
    with monkeypatch.context() as m:
        m.setattr(identity, "run", lambda *a: (_ for _ in ()).throw(sqlite3.DatabaseError("database disk image is malformed")))
        with pytest.raises(sqlite3.DatabaseError):
            pipeline.run(old)
    assert leftovers(old) == []
    assert pipeline.run(old)["hits"] == 30
    assert tables(old) == old.expected


def test_a_rebuild_no_longer_needed_is_forgotten(old, tmp_path, monkeypatch):
    kill(old, tmp_path, "batch", 5)
    monkeypatch.setattr(pipeline, "PIPELINE_VERSION", NOW)  # the setting that asked for it was put back
    assert "rebuilt" not in pipeline.run(old) and leftovers(old) == []


def test_a_site_deleted_between_two_runs_stays_deleted(old, tmp_path):
    kill(old, tmp_path, "identity")
    purge_site(old, "example", apply=True)
    assert leftovers(old) == []
    done = pipeline.run(old)
    assert done["rebuilt"] and done["hits"] == 1  # the hit of the unknown site
    conn = sqlite3.connect(derived_path(old.data_dir))
    for (table,) in conn.execute("SELECT name FROM sqlite_master WHERE type = 'table'").fetchall():
        if "site_id" in [r[1] for r in conn.execute("PRAGMA table_info(%s)" % table)]:
            assert conn.execute("SELECT COUNT(*) FROM %s WHERE site_id = 'example'" % table).fetchone()[0] == 0, table
    conn.close()


def raw_addresses(cfg):
    return [r["client_ip"] for r in query_db(derived_path(cfg.data_dir), "SELECT client_ip FROM requests")
            if r["client_ip"] and not r["client_ip"].startswith("h:")]


def test_data_cleaned_between_two_runs_stays_clean(old, tmp_path):
    kill(old, tmp_path, "batch", 5)
    privacy_clean(old, hash_ip=True, apply=True, backup_first=False)
    assert pipeline.run(old)["hits"] == 30  # not from where it was: that part was read before the cleaning
    assert raw_addresses(old) == []


def test_data_cleaned_during_a_rebuild_is_read_again(old, monkeypatch):
    real = identity.run

    def meanwhile(conn, cfg):
        privacy_clean(old, hash_ip=True, apply=True, backup_first=False)  # from another terminal
        return real(conn, cfg)

    with monkeypatch.context() as m:
        m.setattr(identity, "run", meanwhile)
        assert pipeline.run(old)["rebuilt"]
    assert raw_addresses(old)  # read before the cleaning…
    assert pipeline.run(old)["rebuilt"] and raw_addresses(old) == []  # …and derived again
    assert "rebuilt" not in pipeline.run(old)
