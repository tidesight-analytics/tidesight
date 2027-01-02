"""How much disk each property takes, and deleting old history to get some back (standard library only).

Measuring reads every raw row once, so it happens when an admin asks, never by itself: in slices of some seconds, each
going on where the last one stopped (space.json in the data directory keeps the place and the result). Databases cannot
say what one property takes in them: its rows are weighed, and the size of the file is shared out by weight.

Pruning is asked for in the dashboard (web.db, `prunes`) and carried out by `jobs.py cron`, in slices too. It takes
what was received before a day: session replays, every recording, or everything. Reports are kept in the first two
cases; in the third, derived.db is rebuilt from what remains. See "Disk space" in docs/privacy.md.
"""

from __future__ import annotations

import json
import os
import shutil
import sqlite3
import time
from typing import Any, Dict, List, Optional, Tuple

from .config import Config
from .enrich.raw import raw_paths
from .maintenance import _db, _delete_in_batches, _hold_numbers, _mark_derived_stale, _raw_db, _utc_day_start
from .properties import write_json
from .storage import connect

SPACE_FILE = "space.json"
KINDS: Dict[str, Tuple[str, ...]] = {"replays": ("replay",), "recordings": ("replay", "mouse", "snapshot"),
                                     "all": ("replay", "mouse", "snapshot")}
ROWS = 4000        # rows weighed per query
ROW_BYTES = 120    # what a row costs besides its long texts: ids, times, index entries
CHUNK_BATCH = 200  # recordings deleted per write transaction (some are large): the collector waits that long at most
REQUEST_BATCH = 500


def _now_ms() -> int:
    return int(time.time() * 1000)


def _size(path: str) -> int:
    try:
        return os.path.getsize(path)
    except OSError:
        return 0


def _folder_size(path: str) -> int:
    total = 0
    for root, _dirs, names in os.walk(path):
        for name in names:
            total += _size(os.path.join(root, name))
    return total


# ---------------------------------------------------------------------------
# Measuring
# ---------------------------------------------------------------------------

def _read_doc(cfg: Config) -> Optional[Dict[str, Any]]:
    try:
        with open(os.path.join(cfg.data_dir, SPACE_FILE), "r", encoding="utf-8") as fh:
            doc = json.load(fh)
    except (OSError, ValueError):
        return None
    return doc if isinstance(doc, dict) and isinstance(doc.get("weights"), dict) else None


def _steps(cfg: Config) -> List[Dict[str, Any]]:
    """What there is to read: a table of a file, up to the last row it has now."""
    steps: List[Dict[str, Any]] = []
    files = [(os.path.relpath(p, cfg.data_dir).replace("\\", "/"), ("raw_requests", "raw_hits")) for p in raw_paths(cfg.data_dir)]
    if os.path.exists(os.path.join(cfg.data_dir, "replay.db")):
        files.append(("replay.db", ("chunks",)))
    for name, tables in files:
        conn = connect(os.path.join(cfg.data_dir, name), readonly=True)
        try:
            for table in tables:
                last = conn.execute("SELECT MAX(id) FROM %s" % table).fetchone()[0]
                steps.append({"file": name, "table": table, "last": int(last or 0)})
        finally:
            conn.close()
    return steps


_WEIGH = {
    "raw_requests": "SELECT COALESCE(site_id, '') AS site, 'visits' AS part, strftime('%%Y-%%m', received_at / 1000, 'unixepoch') AS month, "
                    "COUNT(*) AS n, SUM(%d + COALESCE(LENGTH(headers), 0) + COALESCE(LENGTH(cookies), 0) + COALESCE(LENGTH(body), 0) "
                    "+ COALESCE(LENGTH(envelope), 0)) AS bytes FROM raw_requests WHERE id > ? AND id <= ? GROUP BY 1, 2, 3",
    "raw_hits": "SELECT COALESCE(site_id, '') AS site, 'hits' AS part, strftime('%%Y-%%m', received_at / 1000, 'unixepoch') AS month, "
                "COUNT(*) AS n, SUM(%d + COALESCE(LENGTH(data), 0) + COALESCE(LENGTH(url), 0)) AS bytes "
                "FROM raw_hits WHERE id > ? AND id <= ? GROUP BY 1, 2, 3",
    "chunks": "SELECT COALESCE(site_id, '') AS site, CASE kind WHEN 'replay' THEN 'replays' ELSE 'trails' END AS part, "
              "strftime('%%Y-%%m', received_at / 1000, 'unixepoch') AS month, COUNT(*) AS n, "
              "SUM(%d + COALESCE(LENGTH(payload), 0) + COALESCE(LENGTH(meta), 0)) AS bytes "
              "FROM chunks WHERE id > ? AND id <= ? GROUP BY 1, 2, 3",
}


def measure(cfg: Config, max_seconds: float = 3.0, restart: bool = False) -> Dict[str, Any]:
    """Weigh rows for `max_seconds`, from where the last call stopped (or from the beginning). What :func:`report` says."""
    from .enrich.db import JobLock
    lock = JobLock(cfg.data_dir, "space")
    if not lock.acquire():  # someone else is measuring: what they have so far
        return report(cfg)
    deadline = time.monotonic() + max_seconds
    try:
        doc = _read_doc(cfg)
        if doc is None or doc.get("done") or restart:
            doc = {"started_at": _now_ms(), "done": False, "steps": _steps(cfg), "step": 0, "after": 0, "weights": {}}
        steps: List[Dict[str, Any]] = doc["steps"]
        while doc["step"] < len(steps) and not _late(deadline):
            step = steps[doc["step"]]
            path = os.path.join(cfg.data_dir, step["file"])
            if not os.path.exists(path):
                doc["step"] += 1
                doc["after"] = 0
                continue
            conn = connect(path, readonly=True)
            conn.row_factory = sqlite3.Row
            try:
                sql = _WEIGH[step["table"]] % ROW_BYTES
                while doc["after"] < step["last"] and not _late(deadline):
                    upto = min(step["last"], doc["after"] + ROWS)
                    for r in conn.execute(sql, (doc["after"], upto)).fetchall():
                        _weigh(doc["weights"], step["file"], r["site"], r["part"], r["month"] or "", r["n"], r["bytes"] or 0)
                    doc["after"] = upto
            finally:
                conn.close()
            if doc["after"] >= step["last"]:
                doc["step"] += 1
                doc["after"] = 0
        if doc["step"] >= len(steps):
            doc["done"] = True
            doc["measured_at"] = _now_ms()
            doc["sizes"] = _file_sizes(cfg, steps)
            doc["shared"] = _shared(cfg)
        write_json(os.path.join(cfg.data_dir, SPACE_FILE), doc)
    finally:
        lock.release()
    return report(cfg)


def _weigh(weights: Dict[str, Any], name: str, site: str, part: str, month: str, n: int, size: int) -> None:
    months = weights.setdefault(name, {}).setdefault(site, {}).setdefault(part, {})
    was = months.get(month) or [0, 0]
    months[month] = [was[0] + n, was[1] + size]


def _file_sizes(cfg: Config, steps: List[Dict[str, Any]]) -> Dict[str, int]:
    """Bytes in use in each database (its file without the pages that deleted rows left empty)."""
    out: Dict[str, int] = {}
    for name in sorted(set([s["file"] for s in steps]) | {"derived.db"}):
        path = os.path.join(cfg.data_dir, name)
        if os.path.exists(path):
            out[name] = max(0, _size(path) - _unused(path))
    return out


def _unused(path: str) -> int:
    conn = connect(path, readonly=True)
    try:
        return int(conn.execute("PRAGMA freelist_count").fetchone()[0]) * int(conn.execute("PRAGMA page_size").fetchone()[0])
    except sqlite3.Error:
        return 0
    finally:
        conn.close()


def _shared(cfg: Config) -> Dict[str, int]:
    """What belongs to no property in particular."""
    data = cfg.data_dir
    unused = 0
    for path in raw_paths(data) + [os.path.join(data, "replay.db"), os.path.join(data, "derived.db")]:
        if os.path.exists(path):
            unused += _unused(path)
    return {"backups": _folder_size(os.path.join(data, "backups")), "locations": _folder_size(os.path.join(data, "geo")),
            "imports": _size(os.path.join(data, "search.db")) + _size(os.path.join(data, "history.db")), "unused": unused}


def report(cfg: Config) -> Dict[str, Any]:
    """The last measure: {state: none | measuring | done, progress, measured_at, properties, shared}. Per property: bytes of
    `visits` (the raw data), `reports` (its share of derived.db), `replays`, `trails` (mouse trails and page snapshots)
    and `total`, and `months`, the same bytes by the month they were received in."""
    doc = _read_doc(cfg)
    if doc is None:
        return {"state": "none"}
    if not doc.get("done"):
        return {"state": "measuring", "progress": _progress(doc), "started_at": doc.get("started_at")}
    sizes: Dict[str, int] = doc.get("sizes") or {}
    rows: Dict[str, Dict[str, Any]] = {}
    hits: Dict[str, Dict[str, int]] = {}
    for name, sites in doc["weights"].items():
        weight = 0
        for parts in sites.values():
            for months in parts.values():
                weight += sum([m[1] for m in months.values()])
        scale = float(sizes.get(name, 0)) / weight if weight else 0.0
        for site, parts in sites.items():
            row = rows.setdefault(site, {"id": site, "visits": 0, "reports": 0, "replays": 0, "trails": 0, "months": {}})
            for part, months in parts.items():
                key = "visits" if part == "hits" else part
                for month, pair in months.items():
                    size = int(pair[1] * scale)
                    row[key] += size
                    at = row["months"].setdefault(month, {"visits": 0, "reports": 0, "replays": 0, "trails": 0})
                    at[key] += size
                    if part == "hits":
                        per = hits.setdefault(site, {})
                        per[month] = per.get(month, 0) + pair[0]
    total = 0
    for per in hits.values():
        total += sum(per.values())
    for site, per in hits.items():  # derived.db has rows for each hit: it is shared out by their number
        for month, n in per.items():
            size = int(float(sizes.get("derived.db", 0)) * n / total) if total else 0
            rows[site]["reports"] += size
            rows[site]["months"][month]["reports"] += size
    out = []
    for site, row in rows.items():
        known = cfg.site(site) if site else None
        row["label"] = known.display_name if known is not None else site
        row["configured"] = known is not None
        row["total"] = row["visits"] + row["reports"] + row["replays"] + row["trails"]
        out.append(row)
    out.sort(key=lambda r: (-r["total"], r["id"]))
    return {"state": "done", "measured_at": doc.get("measured_at"), "properties": out, "shared": doc.get("shared") or {}}


def _progress(doc: Dict[str, Any]) -> float:
    total, done = 0, 0
    for i, step in enumerate(doc["steps"]):
        total += step["last"]
        if i < doc["step"]:
            done += step["last"]
        elif i == doc["step"]:
            done += doc["after"]
    return round(float(done) / total, 3) if total else 1.0


# ---------------------------------------------------------------------------
# Pruning
# ---------------------------------------------------------------------------

def prune(cfg: Config, site_id: str, what: str, before: int, apply: bool = False, deadline: Optional[float] = None) -> Dict[str, Any]:
    """Delete what a property received before `before` (UTC milliseconds): `what` is one of KINDS. Stops at `deadline`
    (time.monotonic()) with `done` false: called again, it goes on. Without `apply`, only counts.
    The caller holds the jobs lock, and no rebuild of derived.db is under way."""
    if not site_id or what not in KINDS:
        raise ValueError("prune needs a site id, and one of %s" % ", ".join(sorted(KINDS)))
    out: Dict[str, Any] = {"site": site_id, "what": what, "applied": apply, "done": True, "rows": 0, "bytes": 0}
    _prune_chunks(cfg, site_id, KINDS[what], before, apply, deadline, out)
    if what == "all" and out["done"]:
        for path in raw_paths(cfg.data_dir):
            _prune_raw(cfg, path, site_id, before, apply, deadline, out)
            if not out["done"]:
                break
    if apply and out["done"]:
        if what == "all":
            _mark_derived_stale(cfg, _now_ms())
        else:
            _forget_replays(cfg, site_id, before)
    return out


def _late(deadline: Optional[float]) -> bool:
    return deadline is not None and time.monotonic() >= deadline


def _prune_chunks(cfg: Config, site_id: str, kinds: Tuple[str, ...], before: int, apply: bool, deadline: Optional[float],
                  out: Dict[str, Any]) -> None:
    conn = _db(cfg, "replay.db", readonly=not apply)
    if conn is None:
        return
    try:
        marks = ",".join("?" * len(kinds))
        found = conn.execute("SELECT id, COALESCE(LENGTH(payload), 0) + %d AS bytes FROM chunks WHERE site_id = ? AND received_at < ? "
                             "AND kind IN (%s) ORDER BY id" % (ROW_BYTES, marks), (site_id, before) + tuple(kinds)).fetchall()
        for start in range(0, len(found), CHUNK_BATCH):
            if apply and _late(deadline):
                out["done"] = False
                return
            some = found[start:start + CHUNK_BATCH]
            if apply:
                _delete_ids(conn, [("chunks", "id")], [r["id"] for r in some])
            out["rows"] += len(some)
            out["bytes"] += sum([r["bytes"] for r in some])
    finally:
        conn.close()


def _delete_ids(conn: sqlite3.Connection, tables: List[Tuple[str, str]], ids: List[int]) -> None:
    marks = ",".join("?" * len(ids))
    conn.execute("BEGIN IMMEDIATE")
    try:
        for table, column in tables:
            conn.execute("DELETE FROM %s WHERE %s IN (%s)" % (table, column, marks), ids)
        conn.execute("COMMIT")
    except BaseException:
        if conn.in_transaction:
            conn.execute("ROLLBACK")
        raise


def _prune_raw(cfg: Config, path: str, site_id: str, before: int, apply: bool, deadline: Optional[float], out: Dict[str, Any]) -> None:
    conn = _raw_db(cfg, path)
    try:
        ids = [r[0] for r in conn.execute("SELECT id FROM raw_requests WHERE received_at < ? AND site_id = ? ORDER BY id", (before, site_id))]
        if apply and ids:
            _hold_numbers(conn)
        for start in range(0, len(ids), REQUEST_BATCH):
            if apply and _late(deadline):
                out["done"] = False
                return
            some = ids[start:start + REQUEST_BATCH]
            marks = ",".join("?" * len(some))
            hits = conn.execute("SELECT COUNT(*), COALESCE(SUM(%d + COALESCE(LENGTH(data), 0) + COALESCE(LENGTH(url), 0)), 0) FROM raw_hits "
                                "WHERE request_id IN (%s)" % (ROW_BYTES, marks), some).fetchone()
            requests = conn.execute("SELECT COALESCE(SUM(%d + COALESCE(LENGTH(headers), 0) + COALESCE(LENGTH(cookies), 0) "
                                    "+ COALESCE(LENGTH(body), 0) + COALESCE(LENGTH(envelope), 0)), 0) FROM raw_requests "
                                    "WHERE id IN (%s)" % (ROW_BYTES, marks), some).fetchone()
            if apply:
                _delete_ids(conn, [("raw_hits", "request_id"), ("raw_requests", "id")], some)
            out["rows"] += len(some) + hits[0]
            out["bytes"] += hits[1] + requests[0]
        if apply:
            _delete_in_batches(conn, "counters", "site_id = ? AND day < ?", (site_id, time.strftime("%Y-%m-%d", time.gmtime(before / 1000))))
    finally:
        conn.close()


def _forget_replays(cfg: Config, site_id: str, before: int) -> None:
    """Visits whose replay is gone no longer offer one."""
    dconn, rconn = _db(cfg, "derived.db"), _db(cfg, "replay.db", readonly=True)
    try:
        if dconn is None or rconn is None:
            return
        try:
            keys = [r[0] for r in dconn.execute("SELECT session_key FROM sessions WHERE site_id = ? AND started_at < ? AND has_replay = 1",
                                                (site_id, before))]
        except sqlite3.Error:  # no enrichment yet
            return
        gone = []
        for key in keys:
            if rconn.execute("SELECT 1 FROM chunks WHERE site_id = ? AND session_id = ? AND kind = 'replay' LIMIT 1",
                             (site_id, key.split("/", 1)[-1])).fetchone() is None:
                gone.append(key)
        for start in range(0, len(gone), REQUEST_BATCH):
            some = gone[start:start + REQUEST_BATCH]
            dconn.execute("UPDATE sessions SET has_replay = 0 WHERE session_key IN (%s)" % ",".join("?" * len(some)), some)
    finally:
        if dconn is not None:
            dconn.close()
        if rconn is not None:
            rconn.close()


def prune_queued(cfg: Config, max_seconds: float = 20.0) -> Dict[str, Any]:
    """Carry out what the dashboard asked for, oldest first, for `max_seconds`. Databases are made smaller once the
    queue is empty."""
    from . import states
    from .enrich.db import JobLock, JobRunning
    from .webdb import WebDB
    if not os.path.exists(os.path.join(cfg.data_dir, "web.db")):
        return {}
    web = WebDB(cfg.data_dir)
    queue = web.prunes(waiting=True)
    if not queue:
        return {}
    if states.derived(cfg)["state"] == "rebuilding":  # it would bring back what is deleted meanwhile
        raise JobRunning("the reports are being recomputed")
    deadline = time.monotonic() + max_seconds
    lock = JobLock(cfg.data_dir)
    if not lock.acquire():
        raise JobRunning("enrichment is running")
    done: Dict[str, Any] = {}
    try:
        for item in queue:
            if _late(deadline):
                break
            result = prune(cfg, item["site_id"], item["what"], item["before"], apply=True, deadline=deadline)
            web.prune_progress(item["id"], result["rows"], result["bytes"], bool(result["done"]))
            done[str(item["id"])] = {"site": item["site_id"], "what": item["what"], "rows": result["rows"], "done": result["done"]}
        if not web.prunes(waiting=True):
            shrunk = shrink(cfg)
            if shrunk:
                done["shrunk"] = shrunk
    finally:
        lock.release()
    return done


def shrink(cfg: Config) -> Dict[str, Any]:
    """VACUUM the databases of which a twentieth or more is empty, where the disk has room for the copy it makes."""
    out: Dict[str, Any] = {}
    for path in raw_paths(cfg.data_dir) + [os.path.join(cfg.data_dir, "replay.db")]:
        if not os.path.exists(path):
            continue
        before = _size(path)
        if _unused(path) * 20 < before or shutil.disk_usage(cfg.data_dir).free < 2 * before:
            continue
        conn = connect(path, cfg.server["journal_mode"], cfg.server["synchronous"], max(30000, cfg.server["busy_timeout_ms"]))
        try:
            conn.execute("VACUUM")
            if cfg.server["journal_mode"] == "wal":
                conn.execute("PRAGMA wal_checkpoint(TRUNCATE)")
        finally:
            conn.close()
        name = os.path.relpath(path, cfg.data_dir).replace("\\", "/")
        out[name] = {"mb_before": round(before / 1e6, 2), "mb_after": round(_size(path) / 1e6, 2)}
    return out


def day_start(day: str) -> int:
    return _utc_day_start(day)
