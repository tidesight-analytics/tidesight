"""What Tidesight is doing now, in one place: the `state` that `jobs.py status` and the API's `status` add to their
answers, for a person, a script or an agent to read. The table "Lifecycles" of docs/architecture.md says, for each
name used here, where it is kept and what changes it."""

from __future__ import annotations

import json
import logging
import os
import sqlite3
import time
from typing import Any, Callable, Dict, List, Optional

from .config import Config
from .properties import write_json

log = logging.getLogger("tidesight.states")

CRON_FILE = "cron.json"
CRON_QUIET_MS = 15 * 60 * 1000  # runs that started, none that finished for this long: they are being stopped
CRON_STOPPED_MS = 2 * 3600 * 1000  # no run started for this long: nothing starts them any more
STARTED_BY = "schedule"  # or "visits": the PHP edition and WordPress run the jobs after a visit, and while people read the reports


def _now_ms() -> int:
    return int(time.time() * 1000)


# ---------------------------------------------------------------------------
# The scheduled run (jobs.py cron): data_dir/cron.json
# ---------------------------------------------------------------------------
# started_at, finished_at: the last run that started, the last that finished. unfinished_since: the start of the first
# run since then that has not finished. steps: how each job of the run went last, {state, at, seconds, error, since}.
# Runs may overlap: each writes what it knows over the file as it is.

def _cron_doc(cfg: Config) -> Dict[str, Any]:
    try:
        with open(os.path.join(cfg.data_dir, CRON_FILE), "r", encoding="utf-8") as fh:
            doc = json.load(fh)
    except (OSError, ValueError):
        return {"steps": {}}
    if not isinstance(doc, dict):
        return {"steps": {}}
    steps = doc.get("steps")
    doc["steps"] = {k: v for k, v in steps.items() if isinstance(v, dict)} if isinstance(steps, dict) else {}
    return doc


def _save_cron(cfg: Config, doc: Dict[str, Any]) -> None:
    try:
        write_json(os.path.join(cfg.data_dir, CRON_FILE), doc)
    except OSError as exc:  # a full disk: the jobs matter more than their record
        log.warning("%s could not be written: %s", CRON_FILE, exc)


def cron_started(cfg: Config) -> None:
    doc = _cron_doc(cfg)
    doc["started_at"] = _now_ms()
    if not doc.get("unfinished_since"):
        doc["unfinished_since"] = doc["started_at"]
    _save_cron(cfg, doc)


def cron_finished(cfg: Config) -> None:
    doc = _cron_doc(cfg)
    doc["finished_at"] = _now_ms()
    doc["unfinished_since"] = None
    _save_cron(cfg, doc)


def cron_step(cfg: Config, name: str, state: str, started: float, error: Optional[str] = None) -> None:
    """How a job of the run went: `state` is ok, failed or skipped (another run was doing it)."""
    doc = _cron_doc(cfg)
    before = doc["steps"].get(name) or {}
    if state == "skipped" and before.get("state") == "failed":  # it has not been put right: the other run will say
        return
    now = _now_ms()
    step: Dict[str, Any] = {"state": state, "at": now, "seconds": round(time.time() - started, 2), "error": error}
    if state == "failed":  # since when, over the runs that failed one after the other
        step["since"] = before.get("since") or now
    doc["steps"][name] = step
    _save_cron(cfg, doc)


def cron(cfg: Config, errors: bool = True, now_ms: Optional[int] = None) -> Dict[str, Any]:
    """never | running | ok | failed (a job failed the last time it ran) | interrupted (runs start and none finishes) |
    stopped (none has started for two hours, while a schedule should start them every few minutes).
    `started_by`: schedule, or visits where nobody has to set up a scheduled task."""
    doc = _cron_doc(cfg)
    now = _now_ms() if now_ms is None else now_ms
    steps = {}
    for name in sorted(doc["steps"]):
        steps[name] = dict(doc["steps"][name])
        if not errors:
            steps[name].pop("error", None)
    since, started = doc.get("unfinished_since"), doc.get("started_at")
    if not started:
        name = "never"
    elif isinstance(since, int) and since == started and now - since > CRON_QUIET_MS and _rebuilding_now(cfg, now):
        name = "running"
    elif STARTED_BY == "schedule" and isinstance(started, int) and now - started > CRON_STOPPED_MS:
        name = "stopped"
    elif isinstance(since, int):
        name = "interrupted" if now - since > CRON_QUIET_MS else "running"
    else:
        name = "failed" if any(s.get("state") == "failed" for s in steps.values()) else "ok"
    return {"state": name, "started_by": STARTED_BY, "started_at": started, "finished_at": doc.get("finished_at"),
            "steps": steps}


def _rebuilding_now(cfg: Config, now: int) -> bool:
    """Whether a rebuild is going on, which may take hours: where one program starts the runs one after the other (serve.py),
    none begins in the meantime."""
    alive = derived(cfg).get("updated_at")
    return isinstance(alive, int) and now - alive < CRON_QUIET_MS


# ---------------------------------------------------------------------------
# The derived data (derived.db): written by enrichment, rebuilt when what it depends on changes
# ---------------------------------------------------------------------------

def derived(cfg: Config) -> Dict[str, Any]:
    """empty (no enrichment yet) | current | rebuilding (the reports show the previous one until it is done). When
    rebuilding: `done` of `total` hits, `started_at` (this run of it) and `updated_at`, its last sign of life."""
    from .enrich.db import REBUILD_FILE, derived_path
    try:
        with open(os.path.join(cfg.data_dir, REBUILD_FILE), "r", encoding="utf-8") as fh:
            doc = json.load(fh)
        return {"state": "rebuilding", "done": int(doc["done"]), "total": int(doc["total"]),
                "started_at": doc.get("started_at"), "updated_at": doc.get("updated_at")}
    except (OSError, ValueError, KeyError, TypeError):
        pass
    return {"state": "current" if os.path.exists(derived_path(cfg.data_dir)) else "empty"}


# ---------------------------------------------------------------------------
# Deletions the dashboard asked for (web.db), carried out by the next run
# ---------------------------------------------------------------------------

def deletions(cfg: Config) -> List[Dict[str, Any]]:
    from .webdb import WebDB
    if not os.path.exists(os.path.join(cfg.data_dir, "web.db")):  # nobody has used the dashboard yet
        return []
    return [{"site_id": p["site_id"], "requested_at": p["requested_at"]} for p in WebDB(cfg.data_dir).purges()]


def prunes(cfg: Config) -> List[Dict[str, Any]]:
    """Old history waiting to be deleted (space.py); `started_at` once some of it is."""
    from .webdb import WebDB
    if not os.path.exists(os.path.join(cfg.data_dir, "web.db")):
        return []
    return [{k: p[k] for k in ("site_id", "what", "before", "requested_at", "started_at")} for p in WebDB(cfg.data_dir).prunes(waiting=True)]


# ---------------------------------------------------------------------------

def _part(name: str, reader: Callable[..., Any], *args: Any) -> Any:
    """One part of the state; null when it cannot be read: the others still say what they know."""
    try:
        return reader(*args)
    except (OSError, ValueError, sqlite3.Error) as exc:
        log.warning("the state of %s cannot be read: %s", name, exc)
        return None


def read(cfg: Config, errors: bool = True) -> Dict[str, Any]:
    """Every state. `errors`: with the texts of errors, which may hold paths of the server (admins only)."""
    from . import runtime, updates
    return {"runtime": runtime.state(), "access": cfg.access, "cron": _part("cron", cron, cfg, errors),
            "derived": _part("derived", derived, cfg), "deletions": _part("deletions", deletions, cfg),
            "prunes": _part("prunes", prunes, cfg),
            "update": _part("update", updates.phase, cfg)}
