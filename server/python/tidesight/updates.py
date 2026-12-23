"""New versions of Tidesight: looked for once a day, installed in place by themselves or when an admin asks.

`jobs.py cron` asks GitHub, once a day, which release of the repository (__repository__) is the latest: the
address github.com/<repository>/releases/latest redirects to that release, so no API key is needed and no API
allowance is shared with the other accounts of a shared server. The answer is kept in data_dir/update.json, and
the dashboard shows admins when a newer version exists.

A newer release installs itself (plan() says when, and why not) unless [server] auto_update or the switch of the Status
page says no: once it has been the latest for AUTO_AFTER_MS, so that one withdrawn meanwhile never gets here, and if its
first number is the one that runs. A new first number is for what people have to know or do before, and waits for
an admin, like a version that failed here or that somebody went back from.

An update that is due, or that an admin asks for (the Status page, or `jobs.py update --install`), is carried out by the
next cron run, never inside a web request: the release's archive is downloaded from GitHub over HTTPS, unpacked beside
the code, checked (it must announce the version asked for, take the Python that runs here, compile, and start), then
swapped in. The previous code stays beside it (<code folder>.previous) for `jobs.py update --rollback`, and comes back by
itself when the website, which answered before, does not answer any more. Files of the old folder that the
release does not have (a configuration file kept there by the layout of earlier versions) are carried over, and
the copies of tidesight.fcgi and of the .htaccess in the website's folder are refreshed when nobody edited them.
Running FastCGI processes pick the new code up by themselves; database migrations run as usual. A git checkout is
left to `git pull`.

Where something else installs new versions (TIDESIGHT_MANAGED_BY: Docker, WordPress), the dashboard says who, and
Tidesight never touches its own code. The PHP edition runs this module too, with its own way to get, unpack and check
an archive (tools/py2php/native/updates.php).
"""

from __future__ import annotations

import http.client
import json
import logging
import os
import re
import secrets
import shutil
import stat
import ssl
import subprocess
import sys
import tarfile
import time
from typing import Any, Callable, Dict, List, Optional, Tuple
from urllib.parse import urlsplit

from . import __repository__, __version__, runtime, webcheck

log = logging.getLogger("tidesight.updates")

STATE_FILE = "update.json"
REQUEST_FILE = "update-request.json"
CHECK_EVERY_MS = 24 * 3600 * 1000
RECHECK_MIN_MS = 30 * 1000  # the dashboard's "Check now": GitHub is not asked twice in this time
AUTO_AFTER_MS = 2 * 24 * 3600 * 1000  # how long a release has been the latest when it installs itself
AUTO_TRIES = 3  # a day apart; then it is left to an admin
ANSWER_TRIES = 7  # times the website is asked whether it still answers after an update, 3 seconds apart
MAX_ARCHIVE = 50 * 1024 * 1024    # bytes downloaded
MAX_UNPACKED = 300 * 1024 * 1024  # bytes unpacked
MAX_MEMBERS = 20000
VERSION_RE = re.compile(r"v?(\d{1,4})\.(\d{1,4})\.(\d{1,4})\Z")
CODE_DIR = os.path.realpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "..", ".."))
MANAGED_BY = os.environ.get("TIDESIGHT_MANAGED_BY") or None  # who installs new versions here, when it is not Tidesight
ASKS_GITHUB = True  # False where MANAGED_BY looks for them itself
ROLLBACK = "jobs.py update --rollback"  # how to go back to the version before, in the dashboard's words

Head = Callable[[str], Tuple[int, Optional[str]]]
Download = Callable[[str, str, int], None]


class UpdateError(Exception):
    """An update could not be made; nothing was changed."""


class Refused(UpdateError):
    """This release does not run here: trying again on the same server would not change that."""


def parse_version(text: Any) -> Optional[Tuple[int, int, int]]:
    m = VERSION_RE.match(text) if isinstance(text, str) else None
    return (int(m.group(1)), int(m.group(2)), int(m.group(3))) if m else None


def _path(cfg: Any, name: str) -> str:
    return os.path.join(cfg.data_dir, name)


def _read(path: str) -> Dict[str, Any]:
    try:
        with open(path, "r", encoding="utf-8") as fh:
            doc = json.load(fh)
        return doc if isinstance(doc, dict) else {}
    except (OSError, ValueError):
        return {}


def _write(path: str, doc: Dict[str, Any]) -> None:
    tmp = "%s.%d.%s.tmp" % (path, os.getpid(), secrets.token_hex(4))
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(fd, "w", encoding="utf-8") as fh:
        json.dump(doc, fh)
    os.replace(tmp, path)


def is_checkout(code_dir: str) -> bool:
    """Whether git owns the code: `.git` is a folder in a clone, a file in a worktree or a submodule."""
    return os.path.exists(os.path.join(code_dir, ".git"))


def state(cfg: Any) -> Dict[str, Any]:
    """What the dashboard shows: the running version, the latest release, a pending request, the last update."""
    doc = _read(_path(cfg, STATE_FILE))
    latest = doc.get("latest")
    return {"current": __version__, "repository": __repository__, "latest": latest, "available": _newer(latest), "automatic": plan(cfg),
            "release_url": doc.get("release_url"), "checked_at": doc.get("checked_at"), "error": doc.get("error"),
            "request": _read(_path(cfg, REQUEST_FILE)) or None, "last_update": doc.get("last_update"),
            "git": is_checkout(CODE_DIR), "managed_by": MANAGED_BY, "rollback": ROLLBACK, "state": phase(cfg)}


def _newer(latest: Any) -> bool:
    version = parse_version(latest)
    return version is not None and version > parse_version(__version__)


def plan(cfg: Any) -> Dict[str, Any]:
    """Whether new releases install themselves here (`on`), and what becomes of the newer one there is: `at`, when it
    is due, or `why` it waits for an admin: "off", "major" (its first number is new), "failed" (as many times as it is tried,
    or in a way that trying again does not change), "rolled_back" (somebody went back from it). `fixed`: the
    configuration file or the way it was installed says no, and the switch cannot say otherwise."""
    doc = _read(_path(cfg, STATE_FILE))
    fixed = bool(MANAGED_BY) or is_checkout(CODE_DIR) or not cfg.server["auto_update"]
    on = not fixed and doc.get("automatic") is not False
    out: Dict[str, Any] = {"on": on, "fixed": fixed, "at": None, "why": None}
    latest = doc.get("latest")
    if not _newer(latest):
        return out
    last = doc.get("last_update") if isinstance(doc.get("last_update"), dict) else {}
    failed = bool(last.get("error")) and last.get("to") == latest
    if last.get("rollback"):
        left = last.get("from") == latest
    else:  # it was put in place, and does not run: somebody went back by hand
        left = last.get("to") == latest and not failed
    if not on:
        out["why"] = "off"
    elif parse_version(latest)[0] != parse_version(__version__)[0]:  # type: ignore[index]
        out["why"] = "major"
    elif left:
        out["why"] = "rolled_back"
    elif failed and last.get("on") == runtime.state()["version"] and (last.get("refused") or last.get("tries", 1) >= AUTO_TRIES):
        out["why"] = "failed"
    else:
        found = doc.get("found_at")
        out["at"] = (found if isinstance(found, int) else int(time.time() * 1000)) + AUTO_AFTER_MS
        if failed:
            out["at"] = max(out["at"], last["at"] + CHECK_EVERY_MS)
    return out


def set_automatic(cfg: Any, on: bool) -> None:
    """The switch of the Status page."""
    if on and plan(cfg)["fixed"]:
        raise UpdateError("Tidesight is updated by %s here" % MANAGED_BY if MANAGED_BY else
                          "this installation is a git checkout: update it with git pull" if is_checkout(CODE_DIR) else
                          "the configuration file says no ([server] auto_update)")
    doc = _read(_path(cfg, STATE_FILE))
    doc["automatic"] = on
    _write(_path(cfg, STATE_FILE), doc)


def phase(cfg: Any) -> str:
    """Where updating stands, in one word (nothing else should work it out from the files):

    "requested" (an admin asked; it starts at once, else with the next cron run), "installing", "interrupted" (the
    process installing it was stopped: it can be asked for again, or withdrawn), "failed" (the code is as it was),
    "rolled_back", "available" (a newer release), "installed" (the last update, which runs), or "idle"."""
    req = _read(_path(cfg, REQUEST_FILE))
    if req and not req.get("started_at"):
        return "requested"
    if req:
        if not _abandoned(cfg, req):
            return "installing"
        return "installed" if _announced_version(CODE_DIR) == req.get("version") else "interrupted"
    doc = _read(_path(cfg, STATE_FILE))
    latest = parse_version(doc.get("latest"))
    last = doc.get("last_update") if isinstance(doc.get("last_update"), dict) else {}
    newer = _newer(doc.get("latest"))
    if last.get("error") or last.get("rollback"):  # said until something newer than what it was about comes out
        about = parse_version(last.get("to") if last.get("error") else last.get("from"))
        passed = about is None or parse_version(__version__) >= about or (newer and latest > about)  # type: ignore[operator]
        if not passed:
            return "failed" if last.get("error") else "rolled_back"
    if newer:
        return "available"
    return "installed" if last.get("to") == __version__ and not last.get("error") and not last.get("rollback") else "idle"


def _abandoned(cfg: Any, req: Dict[str, Any]) -> bool:
    """Whether the installation this request says has started is over without having said so: its process holds the
    update lock for as long as it lives."""
    lock = _lock(cfg)
    try:
        if not lock.acquire():
            return False
    except OSError:  # the lock file cannot be opened: no way to tell
        return False
    try:
        return _read(_path(cfg, REQUEST_FILE)).get("started_at") == req.get("started_at")  # not ended just now
    finally:
        lock.release()


def _head(url: str) -> Tuple[int, Optional[str]]:
    """Status and Location of a HEAD request, redirects not followed."""
    parts = urlsplit(url)
    conn = http.client.HTTPSConnection(parts.netloc, timeout=20, context=ssl.create_default_context())
    try:
        conn.request("HEAD", parts.path or "/", headers={"User-Agent": "Tidesight/%s update check" % __version__})
        res = conn.getresponse()
        return res.status, res.getheader("Location")
    finally:
        conn.close()


def check(cfg: Any, head: Optional[Head] = None) -> Dict[str, Any]:
    """Ask GitHub for the latest release and remember it."""
    if not ASKS_GITHUB:
        return state(cfg)
    now = int(time.time() * 1000)
    try:
        status, location = (head or _head)(__repository__ + "/releases/latest")
    except Exception as exc:  # offline, DNS, TLS: try again tomorrow
        doc = _read(_path(cfg, STATE_FILE))  # read after the answer came: the switch may have been used meanwhile
        doc.update({"checked_at": now, "error": "the latest release could not be asked for: %s" % exc})
        _write(_path(cfg, STATE_FILE), doc)
        return state(cfg)
    doc = _read(_path(cfg, STATE_FILE))
    doc["checked_at"] = now
    tag = location.rsplit("/releases/tag/", 1)[1] if location and "/releases/tag/" in location else ""
    if status in (301, 302, 303, 307, 308) and parse_version(tag):
        if doc.get("latest") != tag.lstrip("v") or not doc.get("found_at"):
            doc["found_at"] = now
        doc.update({"latest": tag.lstrip("v"), "release_url": location, "error": None})
    else:
        doc.update({"latest": None, "release_url": None,
                    "error": "no release published at %s yet" % __repository__ if status in (301, 302, 404) or not tag
                    else "GitHub answered %s" % status})
    _write(_path(cfg, STATE_FILE), doc)
    return state(cfg)


def due(cfg: Any) -> bool:
    if not ASKS_GITHUB:
        return False
    checked = _read(_path(cfg, STATE_FILE)).get("checked_at")
    return not isinstance(checked, int) or time.time() * 1000 - checked > CHECK_EVERY_MS


def request(cfg: Any, version: Any, user: Optional[str]) -> Dict[str, Any]:
    """An admin asks for the latest release: the next cron run installs it."""
    st = state(cfg)
    if MANAGED_BY:
        raise UpdateError("Tidesight is updated by %s here" % MANAGED_BY)
    if not st["available"] or version != st["latest"]:
        raise UpdateError("%s is not the newer release Tidesight knows of (latest: %s)" % (version, st["latest"]))
    if st["git"]:
        raise UpdateError("this installation is a git checkout: update it with git pull")
    if st["state"] == "installing":
        raise UpdateError("an update is being installed")
    doc = {"version": version, "requested_by": user, "requested_at": int(time.time() * 1000)}
    _write(_path(cfg, REQUEST_FILE), doc)
    return doc


def cancel(cfg: Any) -> None:
    try:
        os.remove(_path(cfg, REQUEST_FILE))
    except FileNotFoundError:
        pass


def _archive_url(version: str) -> str:
    return "%s/archive/refs/tags/v%s.tar.gz" % (__repository__, version)


def _download(url: str, dest: str, limit: int) -> None:
    import urllib.request
    req = urllib.request.Request(url, headers={"User-Agent": "Tidesight/%s update" % __version__})
    with urllib.request.urlopen(req, timeout=120, context=ssl.create_default_context()) as res, open(dest, "wb") as out:
        total = 0
        while True:
            chunk = res.read(1024 * 1024)
            if not chunk:
                break
            total += len(chunk)
            if total > limit:
                raise UpdateError("the archive is larger than %d MB" % (limit // (1024 * 1024)))
            out.write(chunk)


def _unpack(archive: str, dest: str) -> None:
    """Unpack the release archive into `dest`, without its top folder; only plain files and folders, every path
    inside `dest` (an archive cannot write anywhere else)."""
    with tarfile.open(archive, "r:gz") as tar:
        members = tar.getmembers()
        if not members or len(members) > MAX_MEMBERS:
            raise UpdateError("unexpected archive (%d entries)" % len(members))
        top = members[0].name.split("/")[0]
        size = 0
        for m in members:
            parts = m.name.split("/")
            if parts[0] != top or ".." in parts or m.name.startswith("/") or "\\" in m.name:
                raise UpdateError("unexpected path in the archive: %r" % m.name)
            rel = parts[1:]
            if not rel or not rel[-1]:
                continue
            target = os.path.join(dest, *rel)
            if m.isdir():
                os.makedirs(target, exist_ok=True)
            elif m.isfile():
                size += m.size
                if size > MAX_UNPACKED:
                    raise UpdateError("the archive unpacks to more than %d MB" % (MAX_UNPACKED // (1024 * 1024)))
                os.makedirs(os.path.dirname(target), exist_ok=True)
                src = tar.extractfile(m)
                if src is None:
                    raise UpdateError("unreadable entry %r" % m.name)
                with src, open(target, "wb") as out:
                    shutil.copyfileobj(src, out)
                os.chmod(target, 0o755 if m.mode & 0o111 else 0o644)
            # links and devices are skipped: a release has none


def _announced_version(code: str) -> Optional[str]:
    try:
        with open(os.path.join(code, "server", "python", "tidesight", "__init__.py"), encoding="utf-8") as fh:
            m = re.search(r'^__version__ = "([^"]+)"', fh.read(), re.M)
        return m.group(1) if m else None
    except OSError:
        return None


def _runs_here(code: str) -> None:
    """The new code takes the Python that runs here."""
    try:
        with open(os.path.join(code, "server", "python", "tidesight", "runtime.py"), encoding="utf-8") as fh:
            m = re.search(r"^MIN = \((\d+), (\d+)\)", fh.read(), re.M)
    except OSError:
        return
    if m and sys.version_info[:2] < (int(m.group(1)), int(m.group(2))):
        raise Refused("it needs Python %s.%s or later, and this server runs Tidesight with Python %d.%d"
                      % (m.group(1), m.group(2), sys.version_info[0], sys.version_info[1]))


def _starts(code: str, config: Optional[str]) -> None:
    """The new code starts: a process of its own loads it and reads the configuration. It touches no data."""
    exe = sys.executable or ""
    if "python" not in os.path.basename(exe).lower():
        return
    folder = os.path.join(code, "server", "python")
    names = [n for n in ("config", "wsgi", "jobs", "fcgi") if os.path.exists(os.path.join(folder, "tidesight", n + ".py"))]
    text = "import sys; sys.path.insert(0, sys.argv[1]); " + "".join("import tidesight.%s; " % n for n in names)
    if "config" in names and config and os.path.exists(config):
        text += "tidesight.config.load(sys.argv[2])"
    try:
        run = subprocess.run([exe, "-B", "-c", text, folder, config or ""], cwd=folder, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                             stderr=subprocess.STDOUT, timeout=120)
    except (OSError, subprocess.SubprocessError) as exc:  # this host lets no process start, or is very slow: not the code's fault
        log.warning("the new code could not be tried before it is put in place: %s", exc)
        return
    if run.returncode:
        said = run.stdout.decode("utf-8", "replace").strip().splitlines()
        raise Refused("the new code does not start here: %s" % (said[-1][:300] if said else "exit code %d" % run.returncode))


def _compile_all(code: str) -> None:
    """Every Python file of the new code parses (nothing is written: the check leaves no .pyc behind)."""
    for root, dirs, files in os.walk(os.path.join(code, "server", "python", "tidesight")):
        dirs[:] = [d for d in dirs if d != "__pycache__"]
        for name in files:
            if name.endswith(".py"):
                path = os.path.join(root, name)
                try:
                    with open(path, "rb") as fh:
                        compile(fh.read(), path, "exec", dont_inherit=True)
                except (SyntaxError, ValueError) as exc:
                    raise Refused("the new code does not compile: %s" % exc)


def _same_file(a: str, b: str) -> bool:
    try:
        with open(a, "rb") as fa, open(b, "rb") as fb:
            return fa.read() == fb.read()
    except OSError:
        return False


def install(cfg: Any, version: str, code_dir: Optional[str] = None, download: Optional[Download] = None,
            web_dirs: Optional[List[str]] = None) -> Dict[str, Any]:
    """Download, check and swap in a release; returns what was done. Raises UpdateError, changing nothing."""
    code_dir, download = code_dir or CODE_DIR, download or _download
    if MANAGED_BY:
        raise UpdateError("Tidesight is updated by %s here" % MANAGED_BY)
    if parse_version(version) is None:
        raise UpdateError("not a version: %r" % version)
    if is_checkout(code_dir):
        raise UpdateError("this installation is a git checkout: update it with git pull")
    data = os.path.realpath(cfg.data_dir)
    if data == code_dir or data.startswith(code_dir.rstrip(os.sep) + os.sep):
        raise UpdateError("the data directory is inside the code folder: update by hand (docs/deploy-dreamhost.md)")
    parent = os.path.dirname(code_dir)
    for name in os.listdir(parent):  # left by an update that was stopped half-way (none runs: the lock is held)
        if name.startswith(".%s.update-" % os.path.basename(code_dir)):
            shutil.rmtree(os.path.join(parent, name), ignore_errors=True)
    work = os.path.join(parent, ".%s.update-%s" % (os.path.basename(code_dir), secrets.token_hex(4)))
    fresh = os.path.join(work, "code")
    os.makedirs(work, mode=0o700)  # the download is for this account only, like the code it becomes
    os.makedirs(fresh)
    notes: List[str] = []
    try:
        archive = os.path.join(work, "release.tar.gz")
        download(_archive_url(version), archive, MAX_ARCHIVE)
        _unpack(archive, fresh)
        announced = _announced_version(fresh)
        if announced != version:
            raise UpdateError("the archive announces version %s, not %s" % (announced, version))
        _runs_here(fresh)
        _compile_all(fresh)
        _starts(fresh, cfg.path)
        for name in os.listdir(code_dir):  # what the release does not have stays (a configuration file kept here)
            src, dst = os.path.join(code_dir, name), os.path.join(fresh, name)
            if not os.path.exists(dst):
                if os.path.isdir(src):
                    shutil.copytree(src, dst, symlinks=True)
                else:
                    shutil.copy2(src, dst)
                notes.append("kept %s" % name)
        match_privacy(fresh, code_dir)  # as private as the code it replaces (chmod 700 in the guide)
        previous, before = code_dir + ".previous", os.path.join(work, "previous")
        if os.path.exists(previous):  # moved, then deleted with the rest: stopped half-way, a rollback never finds half of it
            os.rename(previous, before)
        try:
            os.rename(code_dir, previous)
            try:
                os.rename(fresh, code_dir)
            except OSError:
                os.rename(previous, code_dir)
                raise
        except OSError:
            if os.path.exists(before):
                os.rename(before, previous)
            raise
    finally:
        shutil.rmtree(work, ignore_errors=True)
    done = {"from": __version__, "to": version, "at": int(time.time() * 1000), "previous": previous, "notes": notes}
    return _follow_web_copies(done, code_dir, web_dirs)


def _follow_web_copies(done: Dict[str, Any], code_dir: str, web_dirs: Optional[List[str]]) -> Dict[str, Any]:
    """The new code is in place: its copies in the website's folder follow, unless someone edited them. What is left
    to do by hand is in `notes`, and again in `to_do`, for the Status page: it does not make the update a failure."""
    notes, to_do, previous = done["notes"], [], done["previous"]
    for web in web_dirs or []:
        for copy, old, new in (("tidesight.fcgi", "server/python/tidesight.fcgi", "server/python/tidesight.fcgi"),
                               (".htaccess", "server/python/web.htaccess", "server/python/web.htaccess")):
            target = os.path.join(web, copy)
            if not os.path.exists(target):
                continue
            fresh = os.path.join(code_dir, *new.split("/"))
            if _same_file(target, fresh):
                continue
            if _same_file(target, os.path.join(previous, *old.split("/"))):
                tmp = target + ".new"
                try:
                    shutil.copyfile(fresh, tmp)
                    os.chmod(tmp, 0o755 if copy == "tidesight.fcgi" else 0o644)  # the web server reads them
                    os.replace(tmp, target)
                    notes.append("refreshed %s" % target)
                except OSError as exc:
                    to_do.append("%s could not be refreshed (%s): copy %s over it" % (target, exc.strerror or exc, fresh))
            else:
                to_do.append("%s was edited by hand: compare it with %s" % (target, fresh))
    notes += to_do
    if to_do:
        done["to_do"] = to_do
    return done


def match_privacy(root: str, like: str) -> bool:
    """Give `root` the mode of the folder `like`; when `like` is closed to other accounts (no group or other
    permission), close everything inside `root` too. Returns whether anything changed."""
    want = stat.S_IMODE(os.stat(like).st_mode)
    changed = False
    if stat.S_IMODE(os.stat(root).st_mode) != want:
        os.chmod(root, want)
        changed = True
    if want & 0o077:
        return changed
    for base, dirs, files in os.walk(root):
        for name in dirs + files:
            path = os.path.join(base, name)
            if os.path.islink(path):
                continue
            mode = stat.S_IMODE(os.lstat(path).st_mode)
            if mode & 0o077:
                os.chmod(path, mode & ~0o077)
                changed = True
    return changed


def settle(cfg: Any, code_dir: Optional[str] = None) -> bool:
    """After an update (jobs.py cron): the new code is as private as the code it replaced. Updaters before 0.2.1
    unpacked with the default permissions; this repairs what they installed, once."""
    code_dir = code_dir or CODE_DIR
    doc = _read(_path(cfg, STATE_FILE))
    last = doc.get("last_update")
    if not isinstance(last, dict) or last.get("error") or last.get("settled"):
        return False
    previous = code_dir + ".previous"
    changed = os.path.isdir(previous) and os.path.isdir(code_dir) and match_privacy(code_dir, previous)
    last["settled"] = True
    _write(_path(cfg, STATE_FILE), doc)
    if changed:
        log.info("the updated code in %s was made as private as the code it replaced", code_dir)
    return changed


def _lock(cfg: Any) -> Any:
    """One update (or rollback) at a time: overlapping cron runs, or a cron run and the command line."""
    from .enrich.db import JobLock
    return JobLock(cfg.data_dir, "update")


def _remember(cfg: Any, result: Dict[str, Any]) -> None:
    """The last update's outcome, for the Status page."""
    doc = _read(_path(cfg, STATE_FILE))
    doc["last_update"] = result
    _write(_path(cfg, STATE_FILE), doc)


def _still_answers(cfg: Any, version: str) -> bool:
    """Whether the website, which answered before the update, still does. For some seconds the previous code may go on
    answering, or the new one start, or meet an error that passes: only what lasts counts."""
    status: Optional[int] = None
    for n in range(ANSWER_TRIES):
        if n:
            time.sleep(3)
        status, runs = webcheck.health(cfg)
        if runs == version:
            return True
    return status is not None and status < 500


def _carry_out(cfg: Any, version: str, about: Dict[str, Any], code_dir: str, download: Optional[Download],
               web_dirs: Optional[List[str]]) -> Dict[str, Any]:
    """Install `version` (the update lock held), and remember how it went: an error leaves the code as it was.
    `about`: who asked for it (`requested_by`), or `automatic`."""
    last = _read(_path(cfg, STATE_FILE)).get("last_update")
    try:
        answered = webcheck.health(cfg)[1] is not None  # else there is nothing to compare with
        result = install(cfg, version, code_dir=code_dir, download=download, web_dirs=web_dirs)
        if answered and not _still_answers(cfg, version):
            _swap_back(code_dir, web_dirs)
            raise Refused("the website did not answer once it was in place, so %s was put back" % result["from"])
        result.update(about)
        log.info("updated Tidesight from %s to %s", result["from"], result["to"])
    except Exception as exc:  # nothing changed: say why on the Status page
        result = dict(about, error=str(exc), to=version, at=int(time.time() * 1000), on=runtime.state()["version"], tries=1)
        if isinstance(exc, Refused):
            result["refused"] = True
        if isinstance(last, dict) and last.get("error") and last.get("to") == version and last.get("on") == result["on"]:
            result["tries"] += last.get("tries", 1)
        log.error("the update to %s failed: %s", version, exc)
    _remember(cfg, result)
    return result


def _due(cfg: Any) -> bool:
    """Asks for the release that is due to install itself, as an admin would."""
    at = plan(cfg)["at"]
    now = int(time.time() * 1000)
    if at is None or now < at:
        return False
    version = _read(_path(cfg, STATE_FILE)).get("latest")
    _write(_path(cfg, REQUEST_FILE), {"version": version, "requested_by": None, "automatic": True, "requested_at": now})
    return True


def run_requested(cfg: Any, web_dirs: Optional[List[str]] = None, download: Optional[Download] = None,
                  code_dir: Optional[str] = None) -> Optional[Dict[str, Any]]:
    """The update an admin asked for, or the one that is due (jobs.py cron): marked as started (the Status page says so),
    carried out, then spent whatever happened. One found already started was interrupted (the process was stopped): an
    admin may ask for it again, and one that installs itself tries again the day after."""
    code_dir = code_dir or CODE_DIR
    asked = os.path.exists(_path(cfg, REQUEST_FILE))
    if not asked and plan(cfg)["at"] is None:
        return None
    lock = _lock(cfg)
    if not lock.acquire():  # another run is updating
        return None
    try:
        if not asked and not _due(cfg):
            return None
        req = _read(_path(cfg, REQUEST_FILE))
        if not req:
            return None
        version, about = str(req.get("version")), {"requested_by": req.get("requested_by"), "automatic": bool(req.get("automatic"))}
        if req.get("started_at"):
            now, previous = int(time.time() * 1000), code_dir + ".previous"
            if _announced_version(code_dir) == version:  # stopped after the new code was put in place: finish
                result = _follow_web_copies({"from": _announced_version(previous), "to": version, "at": now,
                                             "previous": previous, "notes": []}, code_dir, web_dirs)
                result.update(about)
            else:
                last = _read(_path(cfg, STATE_FILE)).get("last_update")
                tries = last.get("tries", 1) if isinstance(last, dict) and last.get("error") and last.get("to") == version else 0
                result = dict(about, error="its installation was interrupted (see the log); ask for it again", to=version,
                              at=now, on=runtime.state()["version"], tries=tries + 1)
            _remember(cfg, result)
            cancel(cfg)
            return result
        _write(_path(cfg, REQUEST_FILE), dict(req, started_at=int(time.time() * 1000)))
        try:
            return _carry_out(cfg, version, about, code_dir, download, web_dirs)
        finally:
            cancel(cfg)
    finally:
        lock.release()


_children: List[Any] = []  # installs started by this (long-lived) web process: reaped when the next one starts


def start_requested(cfg: Any) -> bool:
    """Carry out the update an admin just asked for at once, in a process of its own (`jobs.py update --requested`),
    so the web request answers immediately and the install does not depend on it. False when it cannot be started
    (no configuration file, or not running under a Python interpreter): the next cron run carries it out, as it does
    when the process started here is stopped before it begins (the update lock prevents two installs)."""
    _children[:] = [child for child in _children if child.poll() is None]
    exe = sys.executable or ""
    if not cfg.path or "python" not in os.path.basename(exe).lower():
        return False
    cmd = [exe, "-m", "tidesight.jobs", "-q", "--config", os.path.abspath(cfg.path), "update", "--requested"]
    options: Dict[str, Any] = {"start_new_session": True} if os.name == "posix" else {
        "creationflags": getattr(subprocess, "CREATE_NEW_PROCESS_GROUP", 0) | getattr(subprocess, "DETACHED_PROCESS", 0)}
    try:
        _children.append(subprocess.Popen(cmd, cwd=os.path.join(CODE_DIR, "server", "python"), stdin=subprocess.DEVNULL,
                                          stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, close_fds=True, **options))
    except (OSError, ValueError) as exc:
        log.warning("the update could not be started at once (the next cron run will install it): %s", exc)
        return False
    return True


def install_now(cfg: Any, version: str, web_dirs: Optional[List[str]] = None, download: Optional[Download] = None,
                code_dir: Optional[str] = None) -> Dict[str, Any]:
    """`jobs.py update --install`: at once, in place of a pending request. The result has `error` on failure."""
    code_dir = code_dir or CODE_DIR
    lock = _lock(cfg)
    if not lock.acquire():
        raise UpdateError("another update is running")
    try:
        cancel(cfg)
        return _carry_out(cfg, version, {"requested_by": None}, code_dir, download, web_dirs)
    finally:
        lock.release()


def _swap_back(code_dir: str, web_dirs: Optional[List[str]]) -> Dict[str, Any]:
    """The code and the one before it swap places, and the copies in the website's folder follow."""
    previous = code_dir + ".previous"
    if not os.path.isdir(previous) or not _announced_version(previous):
        raise UpdateError("there is no previous version to go back to (%s)" % previous)
    swap = code_dir + ".rollback-%s" % secrets.token_hex(4)
    os.rename(code_dir, swap)
    try:
        os.rename(previous, code_dir)
    except OSError:
        os.rename(swap, code_dir)
        raise
    os.rename(swap, previous)
    return _follow_web_copies({"from": _announced_version(previous), "to": _announced_version(code_dir), "rollback": True,
                               "at": int(time.time() * 1000), "previous": previous, "notes": []}, code_dir, web_dirs)


def rollback(cfg: Any, code_dir: Optional[str] = None, web_dirs: Optional[List[str]] = None) -> Dict[str, Any]:
    """Back to the code the last update replaced. It does not install itself again: plan()."""
    code_dir = code_dir or CODE_DIR
    lock = _lock(cfg)
    if not lock.acquire():
        raise UpdateError("an update is running")
    try:
        result = _swap_back(code_dir, web_dirs)
        _remember(cfg, result)
        return result
    finally:
        lock.release()
