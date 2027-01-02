"""Tidesight command-line jobs, meant to run from cron.

    python -m tidesight.jobs --config ~/stats.example.com/tidesight.toml cron    # the usual every-few-minutes run
    python -m tidesight.jobs --config … enrich [--rebuild] [--max-seconds 50]
    python -m tidesight.jobs --config … rollup [--all]
    python -m tidesight.jobs --config … load-spool
    python -m tidesight.jobs --config … backup [--dest DIR] [--keep 7] [--with-replay]
    python -m tidesight.jobs --config … geo-update [--source dbip|maxmind|ip-location-db]
    python -m tidesight.jobs --config … privacy-clean [--hash-ip|--truncate-ip] [--drop-fingerprint] ... [--apply]
    python -m tidesight.jobs --config … archive --before 2025-01-01 [--apply]
    python -m tidesight.jobs --config … export --site ID --what sessions --from … --to … [--format csv]
    python -m tidesight.jobs --config … purge-site ID [--apply]
    python -m tidesight.jobs --config … space
    python -m tidesight.jobs --config … prune (--site ID | --all) --before DAY [--what replays|recordings|all] [--apply]
    python -m tidesight.jobs --config … vacuum
    python -m tidesight.jobs --config … status
    python -m tidesight.jobs --config … user set NAME [--role viewer] | user link NAME | user remove NAME | user list
    python -m tidesight.jobs --config … property add ADDRESS… [--name NAME] [--timezone ZONE] | property list
    python -m tidesight.jobs --config … setup-link        # the dashboard's first-account form, code filled in
    python -m tidesight.jobs --config … update [--check | --install [VERSION] | --requested | --rollback | --automatic on|off]
    python -m tidesight.jobs --config … search [status | import | connect google FILE | connect bing KEY | sites ENGINE |
                                               disconnect ENGINE]
    python -m tidesight.jobs --config … history [list | plausible FILE.zip | ga4 PROPERTY_ID | matomo URL SITE_ID TOKEN |
                                                run | delete JOB_ID] --site ID [--from DAY] [--to DAY]
    python -m tidesight.jobs hash-password

Run with server/python on PYTHONPATH (or from that directory).
"""

from __future__ import annotations

import argparse
import getpass
import json
import logging
import os
import shutil
import sqlite3
import sys
import time
from typing import Any, Callable, Dict, List, Optional, Tuple

from . import __version__, states
from . import users as users_mod
from . import webcheck
from .auth import hash_password
from .config import Config, load
from .storage import load_spool

log = logging.getLogger("tidesight.jobs")


def _print(obj: Any) -> None:
    print(json.dumps(obj, indent=2, default=str))


# ---------------------------------------------------------------------------
# Commands
# ---------------------------------------------------------------------------

def cmd_enrich(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    from .enrich import pipeline
    return pipeline.run(cfg, rebuild=args.rebuild, max_seconds=args.max_seconds)


def cmd_rollup(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    from .enrich import rollup
    from .enrich.db import JobLock, derived_path, open_derived
    with JobLock(cfg.data_dir):
        conn = open_derived(derived_path(cfg.data_dir))
        try:
            if args.all:
                conn.execute("INSERT OR IGNORE INTO dirty_days(site_id, day) SELECT DISTINCT site_id, day FROM sessions")
            return rollup.run(conn, cfg)
        finally:
            conn.close()


def cmd_load_spool(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    s = cfg.server
    return load_spool(cfg.data_dir, s["journal_mode"], s["synchronous"], s["busy_timeout_ms"])


def _current(cfg: Config) -> Config:
    """The configuration as its files hold it now: a step of cron may have taken minutes, and a property may have been
    added or deleted since. The one read before while they cannot be read."""
    try:
        fresh = cfg.reread()
    except (OSError, ValueError) as exc:
        log.warning("the configuration cannot be read again: %s", exc)
        return cfg
    return cfg if fresh.properties_error or fresh.users_error else fresh


NOT_DUE = {"not_due": True}  # what a job of the cron run answers when there is nothing for it to do yet


def _step(cfg: Config, out: Dict[str, Any], name: str, fn: Callable[..., Any], *args: Any) -> None:
    """One job of the cron run: what it did, if anything, goes into `out` under its name, how it went into cron.json
    (states.py; a job that is not due keeps its last outcome). One that fails never keeps the next from running."""
    from .enrich.db import JobRunning
    started = time.time()
    try:
        result = fn(*args)
    except JobRunning as exc:
        out[name] = {"skipped": str(exc)}
        states.cron_step(cfg, name, "skipped", started, str(exc))
        return
    except (Exception, SystemExit) as exc:  # SystemExit: a message meant for the command line
        log.error("cron: %s failed: %s", name, exc, exc_info=not isinstance(exc, SystemExit))
        error = str(exc) or type(exc).__name__
        out[name] = {"error": error}
        out.setdefault("failed", []).append(name)
        states.cron_step(cfg, name, "failed", started, error)
        return
    if result == NOT_DUE:
        return
    if result:
        out[name] = result
    errors = result.get("errors") if isinstance(result, dict) else None  # it did what it could
    if errors:
        out.setdefault("failed", []).append(name)
    states.cron_step(cfg, name, "failed" if errors else "ok", started, "; ".join(errors) if errors else None)


def cmd_cron(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    """The usual every-few-minutes run: one :func:`_step` after the other, each within a time budget. Safe to run
    every minute. The output has a key per job that did something, and `failed`, the names of those that failed.
    --offline leaves out the jobs that ask other servers, for whoever runs those apart (the WordPress plugin does)."""
    out: Dict[str, Any] = {}
    online = not getattr(args, "offline", False)
    began = time.time()
    states.cron_started(cfg)
    _step(cfg, out, "load_spool", _cron_spool, cfg)
    _step(cfg, out, "enrich", _cron_enrich, cfg, args.max_seconds)
    _step(cfg, out, "purged", _cron_purge, cfg)
    _step(cfg, out, "pruned", _cron_prune, cfg, min(20.0, max(5.0, args.max_seconds * 0.4)))
    cfg = _current(cfg)  # nothing below brings back rows of a property deleted since cron started
    _step(cfg, out, "resolved_config", _cron_resolved_config, cfg)
    if cfg.dashboard["users"]:  # a setup code made by a process that had not seen the first user yet
        users_mod.remove_setup_code(cfg.data_dir)
    if online:
        _step(cfg, out, "web_check", _cron_web_check, cfg)
        _step(cfg, out, "search_engines", _cron_search_engines, cfg, min(30.0, max(5.0, args.max_seconds * 0.6)))
        _step(cfg, out, "history", _cron_history, cfg, min(25.0, max(5.0, args.max_seconds * 0.5)))
        _step(cfg, out, "geo_update", _cron_geo_update, cfg, max(5.0, args.max_seconds - (time.time() - began)))
    _step(cfg, out, "update_settled", _cron_update_settled, cfg)
    if online:
        _step(cfg, out, "update_available", _cron_update_available, cfg)
        _step(cfg, out, "update", _cron_update, cfg)  # last, when nothing else runs here
    states.cron_finished(cfg)
    return out


def _cron_spool(cfg: Config) -> Any:
    if not os.path.isdir(os.path.join(cfg.data_dir, "spool")):
        return NOT_DUE
    return cmd_load_spool(cfg, argparse.Namespace())


def _cron_enrich(cfg: Config, max_seconds: float) -> Any:
    from .enrich import pipeline
    return pipeline.run(cfg, max_seconds=max_seconds)


def _cron_purge(cfg: Config) -> Any:
    """The data of the properties deleted in the dashboard."""
    from .maintenance import purge_queued
    done = purge_queued(cfg)
    errors = ["%s: %s" % (sid, r) for sid, r in done.items() if isinstance(r, str) and r.startswith("postponed")]
    return dict(done, errors=errors) if errors else done


def _cron_prune(cfg: Config, max_seconds: float) -> Any:
    """Old history the dashboard asked to delete."""
    from .space import prune_queued
    return prune_queued(cfg, max_seconds)


def _cron_resolved_config(cfg: Config) -> Any:
    path = cfg.server["resolved_config_file"]
    return write_resolved(cfg, path, only_if_changed=True) if path else NOT_DUE


def _cron_web_check(cfg: Config) -> Any:
    """Files inside the website's folder: can the web download them? Every 10 minutes, every run while it could."""
    last = webcheck.state(cfg)
    if last and not last.get("exposed") and time.time() * 1000 - (last.get("checked_at") or 0) <= 600000:
        return NOT_DUE
    result = webcheck.check(cfg)
    return result if result.get("exposed") or result.get("unverified") or result.get("warnings") else None


def _cron_search_engines(cfg: Config, max_seconds: float) -> Any:
    """Google's and Bing's figures, for the properties linked to them: what is due."""
    from . import searchengines
    return searchengines.run(cfg, max_seconds=max_seconds)


def _cron_history(cfg: Config, max_seconds: float) -> Any:
    """History imported from another tool: what the dashboard asked for."""
    from . import history
    done = history.run(cfg, max_seconds=max_seconds)
    errors = [r["error"] for r in done.values() if isinstance(r, dict) and r.get("error")]
    return dict(done, errors=errors) if errors else done


def _cron_geo_update(cfg: Config, max_seconds: float) -> Any:
    """The geo databases, every geo_refresh_days (the next enrichment recomputes locations with them)."""
    return geo_refresh(cfg, max_seconds=max_seconds) if geo_refresh_due(cfg) else NOT_DUE


def _cron_update_settled(cfg: Config) -> Any:
    """The code an update installed: as private as the code it replaced."""
    from . import updates
    return updates.settle(cfg)


def _cron_update_available(cfg: Config) -> Any:
    """New releases, looked for once a day."""
    from . import updates
    if not updates.due(cfg):
        return NOT_DUE
    found = updates.check(cfg)
    return found["latest"] if found.get("available") else None


def _cron_update(cfg: Config) -> Any:
    """The release an admin asked for."""
    from . import updates
    return updates.run_requested(cfg, web_dirs=webcheck.web_folders(cfg))


def cmd_backup(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    from .maintenance import backup
    return backup(cfg, dest=args.dest, keep=args.keep, with_replay=args.with_replay, with_derived=args.with_derived)


GEO_STATE_FILE = "geo-update.json"
GEO_RETRY_MS = 6 * 3600 * 1000  # after a failed refresh
GEO_STOPPED_MS = 5 * 60 * 1000  # after one whose process was stopped (hosts do that to long scripts)
GEO_ROUND_MS = 24 * 3600 * 1000  # a round not over after this long begins again
GEO_STOPS = 10  # a database whose download was stopped this many times is given up for the round
GEO_AGAIN_MS = 24 * 3600 * 1000  # copies of GeoLite2 that are old although just downloaded: nothing newer is published
MAXMIND_NEEDS = "maxmind needs [enrich] maxmind_account_id and maxmind_license_key"


def _geo_dir(cfg: Config) -> str:
    return cfg.enrich["geo_dir"] or os.path.join(cfg.data_dir, "geo")


def geo_sources(cfg: Config) -> List[str]:
    """What geo-update downloads by default: MaxMind with a licence key, ip-location-db unless switched off, DB-IP."""
    e = cfg.enrich
    return ((["maxmind"] if e["maxmind_license_key"] else []) + (["ip-location-db"] if e["geo_mirror"] else [])
            + (["dbip"] if e["geo_dbip"] else []))


def geo_refresh_due(cfg: Config, now_ms: Optional[int] = None) -> bool:
    """True when the last successful refresh is older than geo_refresh_days, a database is missing, or a copy of
    GeoLite2 is about to be too old to use; never sooner than 6 hours after a failed attempt. A round that ran out
    of time goes on at once, one that was stopped after 5 minutes."""
    from .enrich import geo
    days = cfg.enrich["geo_refresh_days"]
    if not days or days <= 0:
        return False
    now_ms = int(time.time() * 1000) if now_ms is None else now_ms
    doc = _read_json(os.path.join(cfg.data_dir, GEO_STATE_FILE))
    attempted, refreshed = doc.get("attempted_at"), doc.get("refreshed_at")
    if isinstance(doc.get("round"), dict):
        return bool(doc["round"].get("paused")) or not isinstance(attempted, int) or now_ms - attempted > GEO_STOPPED_MS
    if isinstance(attempted, int) and now_ms - attempted < GEO_RETRY_MS and attempted != refreshed:
        return False
    if not isinstance(refreshed, int) or now_ms - refreshed > days * 86400000:
        return True
    dest = _geo_dir(cfg)
    try:
        names = [n for n in os.listdir(dest) if n.lower().endswith(".mmdb")]
    except OSError:
        return True
    if not names:
        return True
    if isinstance(attempted, int) and now_ms - attempted < GEO_AGAIN_MS and attempted == refreshed:
        return False
    from .enrich import mmdb
    limit = (geo.MIRROR_MAX_AGE_DAYS - 7) * 86400  # a week ahead, for retries
    for name in names:
        if geo.is_mirror_file(name):
            try:
                if now_ms / 1000 - mmdb.read_metadata(os.path.join(dest, name)).build_epoch > limit:
                    return True
            except (OSError, mmdb.InvalidDatabaseError):
                return True
    return False


def geo_refresh(cfg: Config, sources: Optional[List[str]] = None, max_seconds: Optional[float] = None) -> Dict[str, Any]:
    """Download the geo databases of *sources* (default :func:`geo_sources`), then delete copies of GeoLite2 that
    are too old to use. Out of *max_seconds*, it stops, and the next call goes on where it was: data_dir/geo-update.json
    remembers what the round has done. The new files take their places together at the end of the round, because every
    change of databases makes all locations be computed again."""
    from .enrich.db import JobLock, JobRunning
    lock = JobLock(cfg.data_dir, "geo")
    if not lock.acquire():
        raise JobRunning("the location databases are being downloaded")
    try:
        return _geo_round(cfg, list(sources or geo_sources(cfg)), max_seconds)
    finally:
        lock.release()


def _geo_round(cfg: Config, sources: List[str], max_seconds: Optional[float]) -> Dict[str, Any]:
    from .enrich import geo, geo_update, mmdb
    dest = _geo_dir(cfg)
    stage = os.path.join(dest, ".next")
    os.makedirs(stage, exist_ok=True)
    state_path = os.path.join(cfg.data_dir, GEO_STATE_FILE)
    doc = _read_json(state_path)
    now = int(time.time() * 1000)
    turn = doc.get("round")
    if not isinstance(turn, dict) or turn.get("sources") != sources or now - int(turn.get("started_at") or 0) > GEO_ROUND_MS:
        turn = {"started_at": now, "sources": sources, "done": [], "errors": []}
    elif turn.get("paused") is False:
        turn["stops"] = int(turn.get("stops") or 0) + 1
    turn["paused"] = False  # still so when it is over without a word: it was stopped
    doc.update({"attempted_at": now, "round": turn})
    _write_json(state_path, doc)
    geo_update.clean(dest)
    geo_update.clean(stage)
    until = None if max_seconds is None else time.monotonic() + max_seconds
    files = _geo_files(cfg, sources)
    for source, name in files:
        if name in turn["done"]:
            continue
        try:
            if until is not None and time.monotonic() > until:
                raise geo_update.Paused(name)
            if int(turn.get("stops") or 0) >= GEO_STOPS:
                raise geo_update.GeoUpdateError("%s: this server stopped the download %d times" % (name, GEO_STOPS))
            _geo_download(cfg, stage, source, name, until)
        except geo_update.Paused:
            turn["paused"] = True
            _write_json(state_path, doc)
            return {"dir": dest, "goes_on": "%d of %d databases so far" % (len(turn["done"]), len(files))}
        except Exception as exc:  # the others are tried
            log.info("geo databases: %s: %s", source, exc)
            text = "%s: %s" % (source, exc)
            turn["errors"] += [] if text in turn["errors"] else [text]
        turn["done"].append(name)
        turn["stops"] = 0
        _write_json(state_path, doc)
    updated: List[str] = []
    for name in sorted(os.listdir(stage)):
        if name.endswith(".mmdb"):
            os.replace(os.path.join(stage, name), os.path.join(dest, name))
            updated.append(os.path.join(dest, name))
    shutil.rmtree(stage, ignore_errors=True)
    removed: List[str] = []
    oldest = time.time() - geo.MIRROR_MAX_AGE_DAYS * 86400
    for name in sorted(os.listdir(dest)):
        path = os.path.join(dest, name)
        if not geo.is_mirror_file(name):
            continue
        try:
            stale = mmdb.read_metadata(path).build_epoch < oldest
        except (OSError, mmdb.InvalidDatabaseError):
            stale = False
        if stale:  # MaxMind's licence: old GeoLite data is deleted within 30 days of a newer release
            os.remove(path)
            removed.append(path)
    errors = turn["errors"]
    if not errors:
        doc["refreshed_at"] = doc["attempted_at"]
    doc["error"] = "; ".join(errors) or None
    del doc["round"]
    _write_json(state_path, doc)
    out: Dict[str, Any] = {"updated": updated, "dir": dest}
    if removed:
        out["removed"] = removed
    if errors:
        out["errors"] = errors
    return out


def _geo_files(cfg: Config, sources: List[str]) -> List[Tuple[str, str]]:
    """(source, database) for each file to download: one at a time, so that a round can stop between two."""
    from .enrich import geo_update
    out: List[Tuple[str, str]] = []
    for source in sources:
        if source == "maxmind":
            out += [(source, name) for name in ("GeoLite2-City", "GeoLite2-ASN")]
        elif source == "ip-location-db":
            # MaxMind's own GeoLite2 City wins over the copy: then only the country check is downloaded.
            out += [(source, name) for name in geo_update.MIRROR_FILES
                    if not (name.startswith("geolite2-city") and cfg.enrich["maxmind_license_key"])]
        else:
            out += [(source, "dbip-" + kind) for kind in cfg.enrich["geo_dbip"] or ["city", "asn"]]
    return out


def _geo_download(cfg: Config, dest: str, source: str, name: str, until: Optional[float]) -> List[str]:
    from .enrich import geo_update
    if source == "maxmind":
        if not cfg.enrich["maxmind_license_key"] or not cfg.enrich["maxmind_account_id"]:
            raise geo_update.GeoUpdateError(MAXMIND_NEEDS)
        return geo_update.download_maxmind(dest, cfg.enrich["maxmind_account_id"], cfg.enrich["maxmind_license_key"],
                                           [name], until=until)
    if source == "ip-location-db":
        return geo_update.download_mirror(dest, [name], until=until)
    return geo_update.download_dbip(dest, [name[len("dbip-"):]], until=until)


def _read_json(path: str) -> Dict[str, Any]:
    try:
        with open(path, "r", encoding="utf-8") as fh:
            doc = json.load(fh)
        return doc if isinstance(doc, dict) else {}
    except (OSError, ValueError):
        return {}


def _write_json(path: str, doc: Dict[str, Any]) -> None:
    from .properties import write_json
    write_json(path, doc)


def cmd_geo_update(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    from .enrich.db import JobRunning
    if args.source == "maxmind" and not (cfg.enrich["maxmind_license_key"] and cfg.enrich["maxmind_account_id"]):
        raise SystemExit(MAXMIND_NEEDS)
    try:
        return geo_refresh(cfg, [args.source] if args.source else None)
    except JobRunning as exc:
        raise SystemExit(str(exc))


def cmd_privacy_clean(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    from .maintenance import privacy_clean
    return privacy_clean(cfg, hash_ip=args.hash_ip, truncate_ip=args.truncate_ip,
                         drop_fingerprint=args.drop_fingerprint, drop_replay=args.drop_replay,
                         drop_mouse=args.drop_mouse, apply_retention=args.retention, apply=args.apply,
                         backup_first=not args.no_backup)


def cmd_archive(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    from .maintenance import archive
    return archive(cfg, before=args.before, apply=args.apply)


def cmd_export(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    from .maintenance import export
    return export(cfg, site=args.site, what=args.what, start=args.start, end=args.end, fmt=args.format,
                  out=args.out)


def cmd_vacuum(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    from .maintenance import vacuum
    return vacuum(cfg)


def cmd_status(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    out: Dict[str, Any] = {"version": __version__, "data_dir": cfg.data_dir, "storage_mode": cfg.server["storage_mode"],
                           "sites": sorted(cfg.sites), "dashboard_users": len(cfg.dashboard["users"]),
                           "warnings": cfg.warnings, "files": {}}
    if cfg.access == "unreadable":
        out["next_step"] = ("nobody can sign in to the dashboard: %s. Repair the file or restore it from a backup "
                            "(jobs.py backup keeps copies)" % cfg.users_error)
    elif cfg.access == "none":
        out["next_step"] = ("no dashboard user yet: open the dashboard and enter the setup code of %s (or run "
                            "jobs.py setup-link, or jobs.py user set NAME)" % users_mod.setup_path(cfg.data_dir))
    check = webcheck.state(cfg)
    if check:
        out["web_check"] = check  # files inside the website's folder: could the web download them?
    for name in ("events.db", "replay.db", "derived.db"):
        path = os.path.join(cfg.data_dir, name)
        if os.path.exists(path):
            info: Dict[str, Any] = {"mb": round(os.path.getsize(path) / 1e6, 2)}
            conn = sqlite3.connect("file:%s?mode=ro" % path.replace("\\", "/"), uri=True)
            try:
                tables = {"events.db": ("raw_requests", "raw_hits"), "replay.db": ("chunks",),
                          "derived.db": ("sessions", "pageviews", "visitors")}[name]
                for t in tables:
                    info[t] = conn.execute("SELECT COUNT(*) FROM %s" % t).fetchone()[0]
                if name == "derived.db":
                    row = conn.execute("SELECT version, last_id, updated_at FROM job_state WHERE job='enrich'").fetchone()
                    if row:
                        info["enrich"] = {"version": row[0], "last_hit_id": row[1], "updated_at": row[2]}
            except sqlite3.Error as exc:
                info["error"] = str(exc)
            finally:
                conn.close()
            out["files"][name] = info
    out["state"] = states.read(cfg)
    spool = os.path.join(cfg.data_dir, "spool")
    if os.path.isdir(spool):
        out["spool_files"] = sum(len(f) for _r, _d, f in os.walk(spool))
    return out


def write_resolved(cfg: Config, out: str, only_if_changed: bool = False) -> Dict[str, Any]:
    """Write the resolved configuration: a new file, mode 600, renamed over the old one (an existing file keeps no
    looser mode)."""
    text = json.dumps(cfg.resolved(), indent=2, sort_keys=True) + "\n"
    if only_if_changed:
        try:
            with open(out, "r", encoding="utf-8") as fh:
                if fh.read() == text:
                    return {"unchanged": out}
        except OSError:
            pass
    tmp = out + ".tmp"
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w", encoding="utf-8") as fh:
        fh.write(text)
    os.chmod(tmp, 0o600)
    os.replace(tmp, out)
    return {"written": out}


def cmd_config_json(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    """The resolved configuration as JSON, for the PHP/Node/Worker connectors (contains the secret)."""
    if args.out and args.out != "-":
        return write_resolved(cfg, args.out)
    print(json.dumps(cfg.resolved(), indent=2, sort_keys=True))
    return {}


def cmd_space(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    """Disk space per property, in MB, the largest first."""
    from . import space
    doc = space.measure(cfg, max_seconds=86400, restart=True)
    mb = [{k: (round(v / 1e6, 2) if k in ("visits", "reports", "replays", "trails", "total") else v)
           for k, v in p.items() if k not in ("months", "label")} for p in doc.get("properties", [])]
    return {"mb": mb, "shared_mb": {k: round(v / 1e6, 2) for k, v in (doc.get("shared") or {}).items()}}


def cmd_prune(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    from . import space, states
    from .enrich.db import JobLock
    if bool(args.site) == bool(args.all):
        raise SystemExit("Name the properties (--site ID, several times if need be), or --all")
    try:
        before = space.day_start(args.before)
    except ValueError:
        raise SystemExit("--before is a day, YYYY-MM-DD")
    sites = sorted(cfg.sites) if args.all else args.site
    if args.apply and states.derived(cfg)["state"] == "rebuilding":
        raise SystemExit("The reports are being recomputed: try again once jobs.py status says so no more")
    lock = JobLock(cfg.data_dir)
    if args.apply and not lock.acquire():
        raise SystemExit("Another job is running: try again in a moment")
    try:
        out: Dict[str, Any] = {"pruned": [space.prune(cfg, s, args.what, before, apply=args.apply) for s in sites]}
        if args.apply:
            out["shrunk"] = space.shrink(cfg)
        else:
            out["note"] = "dry run: re-run with --apply to delete"
    finally:
        if args.apply:
            lock.release()
    return out


def cmd_purge_site(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    from .maintenance import purge_site
    if args.apply and cfg.site(args.site) is not None:
        raise SystemExit("%r is still configured: remove it from the configuration (or the dashboard) first" % args.site)
    return purge_site(cfg, args.site, apply=args.apply)


def _new_password(name: str, from_stdin: bool) -> str:
    if from_stdin:  # for scripts: the first line of standard input
        password = sys.stdin.readline().rstrip("\r\n")
    else:
        password = getpass.getpass("Password for %s: " % name)
        if getpass.getpass("Repeat it: ") != password:
            raise SystemExit("The passwords differ: nothing changed.")
    if len(password) < users_mod.MIN_PASSWORD:
        raise SystemExit("Use at least %d characters: nothing changed." % users_mod.MIN_PASSWORD)
    return password


def cmd_user(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    """Dashboard users kept in data_dir/users.json (those of the configuration file are changed there)."""
    try:
        return _user(cfg, args)
    except (users_mod.UsersError, TimeoutError) as exc:
        raise SystemExit("%s: nothing changed." % exc)


def _user(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    if args.action == "list":
        stored = users_mod.records(cfg.data_dir)
        rows = [{"user": n, "where": "configuration file", "role": cfg.role(n)} for n in sorted(cfg.file_users)]
        rows += [{"user": n, "where": "users.json", "role": cfg.role(n),
                  "password": "set" if stored[n]["hash"] else "not yet (invited)"}
                 for n in sorted(stored) if n not in cfg.file_users]
        return {"users": rows}
    name = args.name or ""
    if not name:
        raise SystemExit("Name the user: user %s NAME" % args.action)
    if name in cfg.file_users:
        raise SystemExit("%s is defined in the configuration file (%s, [dashboard] users): change it there."
                         % (name, cfg.path))
    if args.action == "remove":
        def remove(table: Dict[str, Dict[str, Any]]) -> bool:
            if table.pop(name, None) is None:
                return False
            if not users_mod.active_admins(cfg.file_users, cfg.dashboard.get("admins") or [], table):
                raise SystemExit("%s is the last admin who can sign in: make someone else an admin first." % name)
            return True
        if not users_mod.update(cfg.data_dir, remove):
            raise SystemExit("There is no user %s in %s." % (name, users_mod.path(cfg.data_dir)))
        from .webdb import WebDB
        WebDB(cfg.data_dir).forget_user(name)
        return {"removed": name}
    if args.action == "link":
        return _user_link(cfg, name)
    if not users_mod.NAME_RE.match(name):
        raise SystemExit("A user name has 1 to 64 letters, digits and . _ @ + - (and starts with a letter or digit).")
    encoded = hash_password(_new_password(name, args.password_stdin))

    def put(table: Dict[str, Dict[str, Any]]) -> bool:
        existed = name in table
        rec = dict(table.get(name) or {"created_at": int(time.time() * 1000)}, hash=encoded)
        if args.role:  # else the role stays as it is (none: users.role_of decides)
            rec["role"] = args.role
        table[name] = rec
        return existed

    changed = users_mod.update(cfg.data_dir, put)
    users_mod.remove_setup_code(cfg.data_dir)  # a user exists: the dashboard's first-account form is closed
    from .webdb import WebDB
    web = WebDB(cfg.data_dir)
    web.delete_user_sessions(name)
    web.delete_links(name)  # a password link made before the new password must not override it
    url = (cfg.server.get("public_url") or "").rstrip("/")
    return {"user": name, "role": Config(cfg.raw, cfg.path).role(name),
            "password": "changed (their sessions ended)" if changed else "set", "sign_in": (url or "") + "/dashboard/"}


def _user_link(cfg: Config, name: str) -> Dict[str, Any]:
    """A one-time link to choose a password, printed: for someone who cannot sign in (the last admin too)."""
    from .webdb import WebDB
    rec = users_mod.records(cfg.data_dir).get(name)
    if rec is None:
        raise SystemExit("There is no user %s in %s." % (name, users_mod.path(cfg.data_dir)))
    kind = "reset" if rec["hash"] else "invite"
    token, expires = WebDB(cfg.data_dir).create_link(name, kind, None, users_mod.RESET_HOURS if kind == "reset"
                                                     else users_mod.INVITE_HOURS)
    url = (cfg.server.get("public_url") or "").rstrip("/") or "https://<Tidesight's address>"
    print("Open this address to choose the password of %s (once, before %s UTC):"
          % (name, time.strftime("%Y-%m-%d %H:%M", time.gmtime(expires / 1000))))
    print("  %s/dashboard/#password=%s" % (url, token))
    return {}


def cmd_update(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    """Newer releases: look now, install one now (rather than at the next cron run), or go back to the previous."""
    from . import updates
    try:
        if args.rollback:
            return updates.rollback(cfg, web_dirs=webcheck.web_folders(cfg))
        if args.automatic:
            updates.set_automatic(cfg, args.automatic == "on")
            return updates.state(cfg)
        if args.requested:  # what the dashboard starts when an admin asks for an update (else cron does it)
            return {"update": updates.run_requested(cfg, web_dirs=webcheck.web_folders(cfg))}
        found = updates.check(cfg) if args.check or args.install else updates.state(cfg)
        if args.install:
            if args.install == "latest" and not found["latest"]:
                raise SystemExit("No release to install: %s." % (found["error"] or "none found"))
            if args.install == "latest" and not found["available"]:
                raise SystemExit("Tidesight %s is the latest release: nothing to install." % found["current"])
            version = found["latest"] if args.install == "latest" else args.install
            done = updates.install_now(cfg, str(version), web_dirs=webcheck.web_folders(cfg))
            if done.get("error"):
                raise SystemExit("No update: %s" % done["error"])
            return done
        return found
    except updates.UpdateError as exc:
        raise SystemExit("No update: %s" % exc)


def cmd_search(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    """Search engines (docs/search-engines.md): the accounts, the imports, the sites an account sees."""
    from . import searchengines as se
    action = args.action
    try:
        if action == "status":
            out: Dict[str, Any] = {"accounts": se.describe(se.credentials(cfg.data_dir)), "properties": {}}
            for sid in sorted(cfg.sites):
                links = {e: cfg.sites[sid].settings[se.SETTINGS[e]] for e in se.ENGINES
                         if cfg.sites[sid].settings[se.SETTINGS[e]]}
                if links:
                    out["properties"][sid] = {"linked": links, "imports": se.status(cfg, sid)}
            return out
        if action == "import":
            return se.run(cfg, max_seconds=args.max_seconds, site_id=args.site, engine=args.engine, force=True)                 or {"nothing": "no property is linked to a connected search engine"}
        engine = args.engine or (args.values[0] if args.values else None)
        if engine not in se.ENGINES:
            raise SystemExit("Name the engine: search %s google|bing" % action)
        if action == "sites":
            return {"sites": se.engine_sites(cfg, engine)}
        if action == "disconnect":
            return {"disconnected": engine} if se.disconnect_engine(cfg, engine) else {"not_connected": engine}
        if action == "connect":
            rest = args.values[1:] if args.values and args.values[0] == engine else args.values
            if not rest:
                raise SystemExit("connect google KEY_FILE.json | connect bing API_KEY")
            value = rest[0]
            if engine == "google":
                with open(value, "r", encoding="utf-8") as fh:
                    value = fh.read()
            found = se.connect_engine(cfg, engine, value, "jobs.py")
            return {"connected": engine, "account": se.describe(se.credentials(cfg.data_dir))[engine], **found}
    except se.SearchEngineError as exc:
        raise SystemExit("%s: %s" % (se.LABELS.get(args.engine or "", "Search engines"), exc))
    raise SystemExit("unknown action")


def cmd_history(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    """History imported from Google Analytics 4, Plausible or Matomo (docs/history.md)."""
    import shutil
    import secrets

    from . import history, searchengines
    action, values = args.action, args.values
    if action == "run":
        return history.run(cfg, max_seconds=args.max_seconds) or {"nothing": "no import to carry out"}
    site = cfg.site(args.site or "")
    if site is None:
        raise SystemExit("Name the property: --site ID (%s)" % ", ".join(sorted(cfg.sites)))
    span = {k: v for k, v in (("from", args.start), ("to", args.end)) if v}
    try:
        if action == "list":
            return {"imports": history.jobs(cfg, site.id), "first_tidesight_day": history.first_tidesight_day(
                cfg.data_dir, site.id)}
        if action == "delete":
            if not values or not values[0].isdigit():
                raise SystemExit("history delete JOB_ID --site ID")
            return {"deleted": history.delete_job(cfg, site.id, int(values[0]))}
        if action == "plausible":
            if not values:
                raise SystemExit("history plausible EXPORT.zip --site ID")
            folder = history.uploads_dir(cfg.data_dir)
            os.makedirs(folder, mode=0o700, exist_ok=True)
            name = secrets.token_hex(16) + ".zip"
            shutil.copyfile(values[0], os.path.join(folder, name))
            job = history.create_job(cfg, site.id, "plausible", dict(span, file=name), "jobs.py")
        elif action == "ga4":
            if not values or not values[0].isdigit():
                raise SystemExit("history ga4 PROPERTY_ID --site ID (the number in GA4's Admin, Property details)")
            if not searchengines.credentials(cfg.data_dir).get("google"):
                raise SystemExit("Connect the Google service account first: jobs.py search connect google KEY.json")
            job = history.create_job(cfg, site.id, "ga4", dict(span, property=values[0]), "jobs.py")
        elif action == "matomo":
            if len(values) != 3:
                raise SystemExit("history matomo URL SITE_ID TOKEN --site ID")
            found = history.check_matomo(*values)
            job = history.create_job(cfg, site.id, "matomo", dict(span, url=values[0], id_site=values[1],
                                                                  token=values[2], name=found["name"]), "jobs.py")
        else:
            raise SystemExit("unknown action")
    except history.HistoryError as exc:
        raise SystemExit("No import: %s" % exc)
    done = history.run(cfg, max_seconds=args.max_seconds, job_id=job)
    return {"job": job, "run": done, "status": next((j for j in history.jobs(cfg, site.id) if j["id"] == job), None)}


def cmd_property(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    """The websites Tidesight counts: added, or listed with what arrives, as in the dashboard."""
    from .admin import Admin
    from .config import ConfigHolder
    from .properties import origin_from_domain
    from .query import ApiError
    admin = Admin(ConfigHolder(config=cfg), "jobs.py", True, signed_in=False)
    base = (cfg.server.get("public_url") or "").rstrip("/") or "https://<Tidesight's address>"

    def told(site_id: str) -> Dict[str, Any]:
        p = admin.call("GET", "property", {"site": site_id}, {})
        return {"id": p["id"], "name": p["label"], "origins": p["origins"], "last_hit": p.get("last_hit"),
                "refused_origins": p.get("rejected_origins") or [],
                "tag": '<script async src="%s/ts.js" data-site="%s"></script>' % (base, p["id"])}

    try:
        if args.action == "list":
            return {"properties": [told(i) for i in sorted(cfg.sites)]}
        if not args.addresses:
            raise SystemExit("Give the website's address: property add example.com www.example.com")
        if not args.id:  # the same command again: not a second property
            wanted = {origin_from_domain(a).split("://", 1)[1] for a in args.addresses if a.strip()}
            for site in cfg.sites.values():
                have = {o.split("://", 1)[1] for o in site.origins if "://" in o}
                if wanted and wanted <= have:
                    return dict(told(site.id), note="this property was there already: nothing was added")
                if wanted & have:
                    raise SystemExit("%s: the property %s has it already. Add the other addresses in its settings, or give the new property a name of its own "
                                     "with --id." % (", ".join(sorted(wanted & have)), site.id))
        body = {"domains": args.addresses, "name": args.name, "timezone": args.timezone, "id": args.id, "preset": args.preset}
        return told(admin.call("POST", "properties", {}, {k: v for k, v in body.items() if v is not None})["id"])
    except ApiError as exc:
        raise SystemExit("No property: %s" % exc)


def cmd_setup_link(cfg: Config, args: argparse.Namespace) -> Dict[str, Any]:
    """The address that opens the dashboard's first-account form with the setup code filled in."""
    if cfg.access == "unreadable":
        raise SystemExit("Tidesight has users, but they cannot be read: %s. Repair the file or restore it from a backup."
                         % cfg.users_error)
    if cfg.dashboard["users"]:
        raise SystemExit("Tidesight already has users (jobs.py user list): add people on the dashboard's Users page, "
                         "or with `user set NAME`.")
    code = users_mod.setup_code(cfg.data_dir)
    if not code:
        raise SystemExit("The setup code could not be written in %s." % cfg.data_dir)
    url = (cfg.server.get("public_url") or "").rstrip("/") or (args.url or "").rstrip("/") or "https://<Tidesight's address>"
    # The code travels after the #: browsers never send that part to the server, so no log keeps it.
    print("Open this address to create the first user (the code also is in %s):" % users_mod.setup_path(cfg.data_dir))
    print("  %s/dashboard/#setup=%s" % (url, code))
    return {}


def cmd_hash_password(cfg: Optional[Config], args: argparse.Namespace) -> Dict[str, Any]:
    password = args.password
    if not password:
        password = getpass.getpass("Password: ")
        if getpass.getpass("Repeat: ") != password:
            raise SystemExit("passwords differ")
    encoded = hash_password(password)
    print("Add this to the [dashboard] users table of your config (or let `user set %s` keep it in users.json):"
          % args.user)
    print('  %s = "%s"' % (args.user, encoded))
    return {}


# ---------------------------------------------------------------------------
# CLI
# ---------------------------------------------------------------------------

def build_parser() -> argparse.ArgumentParser:
    ap = argparse.ArgumentParser(prog="tidesight.jobs", description="Tidesight maintenance jobs (cron).")
    ap.add_argument("--config", help="config file (default: $TIDESIGHT_CONFIG or conventional locations)")
    ap.add_argument("-v", "--verbose", action="store_true")
    ap.add_argument("-q", "--quiet", action="store_true", help="print nothing unless something fails (for cron)")
    sub = ap.add_subparsers(dest="command", required=True)

    p = sub.add_parser("cron", help="load the spool, enrich, roll up (run every few minutes)")
    p.add_argument("--max-seconds", type=float, default=50.0)
    p.add_argument("--offline", action="store_true", help="only the jobs that ask no other server")
    p.set_defaults(func=cmd_cron)

    p = sub.add_parser("enrich", help="process new raw hits into derived.db")
    p.add_argument("--rebuild", action="store_true", help="rebuild derived.db from scratch")
    p.add_argument("--max-seconds", type=float, default=None)
    p.set_defaults(func=cmd_enrich)

    p = sub.add_parser("rollup", help="recompute daily aggregates")
    p.add_argument("--all", action="store_true", help="every day, not only the changed ones")
    p.set_defaults(func=cmd_rollup)

    p = sub.add_parser("load-spool", help="import spool files into SQLite")
    p.set_defaults(func=cmd_load_spool)

    p = sub.add_parser("backup", help="online backup of the databases, rotated")
    p.add_argument("--dest", default=None, help="backup folder (default <data_dir>/backups)")
    p.add_argument("--keep", type=int, default=7, help="backups to keep (default 7)")
    p.add_argument("--with-replay", action="store_true", help="also back up replay.db")
    p.add_argument("--with-derived", action="store_true", help="also back up derived.db (it can be rebuilt)")
    p.set_defaults(func=cmd_backup)

    p = sub.add_parser("geo-update", help="download or refresh the geo databases")
    p.add_argument("--source", choices=["dbip", "maxmind", "ip-location-db"], default=None)
    p.set_defaults(func=cmd_geo_update)

    p = sub.add_parser("privacy-clean", help="anonymise or drop personal data (dry run unless --apply)")
    p.add_argument("--hash-ip", action="store_true", help="replace stored IPs by keyed hashes")
    p.add_argument("--truncate-ip", action="store_true", help="keep only the /24 (IPv4) or /48 (IPv6)")
    p.add_argument("--drop-fingerprint", action="store_true", help="delete fingerprint events and signals")
    p.add_argument("--drop-replay", action="store_true", help="delete session replay chunks")
    p.add_argument("--drop-mouse", action="store_true", help="delete mouse-movement chunks")
    p.add_argument("--retention", action="store_true", help="apply the [retention] windows")
    p.add_argument("--apply", action="store_true", help="really change data (default: dry run)")
    p.add_argument("--no-backup", action="store_true", help="skip the automatic backup before --apply")
    p.set_defaults(func=cmd_privacy_clean)

    p = sub.add_parser("archive", help="move old raw data into yearly archive databases (dry run unless --apply)")
    p.add_argument("--before", required=True, help="archive raw data received before this date (YYYY-MM-DD)")
    p.add_argument("--apply", action="store_true")
    p.set_defaults(func=cmd_archive)

    p = sub.add_parser("export", help="export derived data as CSV or JSON")
    p.add_argument("--site", required=True)
    p.add_argument("--what", default="sessions", choices=["sessions", "pageviews", "events", "visitors", "daily",
                                                          "errors", "vitals", "clicks", "forms", "search", "raw"])
    p.add_argument("--from", dest="start", default=None, help="first day (YYYY-MM-DD)")
    p.add_argument("--to", dest="end", default=None, help="last day (YYYY-MM-DD)")
    p.add_argument("--format", default="csv", choices=["csv", "json", "jsonl"])
    p.add_argument("--out", default="-", help="output file (default stdout)")
    p.set_defaults(func=cmd_export)

    p = sub.add_parser("space", help="disk space per property")
    p.set_defaults(func=cmd_space)

    p = sub.add_parser("prune", help="delete what properties received before a day (dry run unless --apply)")
    p.add_argument("--site", action="append", help="a property id; may be repeated")
    p.add_argument("--all", action="store_true", help="every property")
    p.add_argument("--what", choices=["replays", "recordings", "all"], default="replays",
                   help="session replays (default); recordings: with mouse trails and page snapshots; all: visits and reports too")
    p.add_argument("--before", required=True, help="YYYY-MM-DD (UTC)")
    p.add_argument("--apply", action="store_true")
    p.set_defaults(func=cmd_prune)

    p = sub.add_parser("purge-site", help="delete every row stored for a site (dry run unless --apply)")
    p.add_argument("site")
    p.add_argument("--apply", action="store_true")
    p.set_defaults(func=cmd_purge_site)

    p = sub.add_parser("vacuum", help="optimise and compact the databases")
    p.set_defaults(func=cmd_vacuum)

    p = sub.add_parser("status", help="show storage, counts and job state")
    p.set_defaults(func=cmd_status)

    p = sub.add_parser("config-json", help="write the resolved configuration as JSON (for other connectors)")
    p.add_argument("--out", default="-", help="output file (default stdout); created with mode 600")
    p.set_defaults(func=cmd_config_json)

    p = sub.add_parser("user", help="dashboard users: set (add, or change a password), link (a one-time password "
                                    "link), remove, list")
    p.add_argument("action", choices=["set", "link", "remove", "list"])
    p.add_argument("name", nargs="?", default=None)
    p.add_argument("--password-stdin", action="store_true", help="read the password from standard input")
    p.add_argument("--role", choices=["admin", "viewer"], default=None,
                   help="for set: the role (else unchanged; a new user without one is an admin while [dashboard] "
                        "admins is empty)")
    p.set_defaults(func=cmd_user)

    p = sub.add_parser("update", help="newer releases of Tidesight: show, --check, --install [VERSION], --rollback, --automatic on|off")
    p.add_argument("--check", action="store_true", help="ask GitHub for the latest release now")
    p.add_argument("--install", nargs="?", const="latest", default=None, help="install a release now (default: the latest)")
    p.add_argument("--rollback", action="store_true", help="go back to the code the last update replaced")
    p.add_argument("--automatic", choices=["on", "off"], default=None, help="whether new versions install themselves (as the Status page's switch)")
    p.add_argument("--requested", action="store_true", help="install the update an admin asked for in the dashboard")
    p.set_defaults(func=cmd_update)

    p = sub.add_parser("search", help="search engines: status, import now, connect an account, the sites it sees")
    p.add_argument("action", choices=["status", "import", "connect", "sites", "disconnect"])
    p.add_argument("values", nargs="*", help="connect: ENGINE KEY_FILE|API_KEY; sites, disconnect: ENGINE")
    p.add_argument("--site", default=None, help="import: only this property")
    p.add_argument("--engine", choices=["google", "bing"], default=None)
    p.add_argument("--max-seconds", type=float, default=300.0, help="import: time budget (default 300)")
    p.set_defaults(func=cmd_search)

    p = sub.add_parser("history", help="history imported from Google Analytics 4, Plausible or Matomo")
    p.add_argument("action", choices=["list", "plausible", "ga4", "matomo", "run", "delete"])
    p.add_argument("values", nargs="*", help="plausible: EXPORT.zip; ga4: PROPERTY_ID; matomo: URL SITE_ID TOKEN; "
                                             "delete: JOB_ID")
    p.add_argument("--site", default=None, help="the property")
    p.add_argument("--from", dest="start", default=None, help="first day to import (default: the first with data)")
    p.add_argument("--to", dest="end", default=None, help="last day (default: the day before Tidesight's first)")
    p.add_argument("--max-seconds", type=float, default=600.0, help="time budget now (the rest in cron)")
    p.set_defaults(func=cmd_history)

    p = sub.add_parser("property", help="the websites Tidesight counts: add one (prints its tag), or list them with what arrives")
    p.add_argument("action", choices=["add", "list"])
    p.add_argument("addresses", nargs="*", help="add: example.com www.example.com '*.example.com' http://localhost:3000")
    p.add_argument("--name", help="how the dashboard calls it (default: its domain)")
    p.add_argument("--timezone", help="Europe/Paris: where its days start at midnight (default UTC)")
    p.add_argument("--id", help="its data-site (default: made from the domain)")
    p.add_argument("--preset", choices=["standard", "privacy", "complete"], help="what to record (default: standard)")
    p.set_defaults(func=cmd_property)

    p = sub.add_parser("setup-link", help="the address of the dashboard's first-account form, setup code included")
    p.add_argument("--url", help="Tidesight's address, when [server] public_url does not say it")
    p.set_defaults(func=cmd_setup_link)

    p = sub.add_parser("hash-password", help="hash a dashboard password for the config")
    p.add_argument("--user", default="admin")
    p.add_argument("--password", default=None, help="(prompted when omitted)")
    p.set_defaults(func=cmd_hash_password, no_config=True)
    return ap


def main(argv: Optional[List[str]] = None) -> int:
    os.umask(0o077)  # databases, backups, archives and exports are for this account only
    args = build_parser().parse_args(argv)
    logging.basicConfig(level=logging.DEBUG if args.verbose else logging.WARNING if args.quiet else logging.INFO,
                        format="%(asctime)s %(name)s %(levelname)s %(message)s")
    cfg = None if getattr(args, "no_config", False) else load(args.config)
    started = time.time()
    result = args.func(cfg, args)
    if result and not args.quiet:
        if isinstance(result, dict):
            result.setdefault("seconds", round(time.time() - started, 2))
        _print(result)
    return 1 if args.func is cmd_cron and result.get("failed") else 0


if __name__ == "__main__":
    sys.exit(main())
