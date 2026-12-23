"""Updates: the daily look for a newer release, and installing one in place (updates.py)."""

from __future__ import annotations

import io
import json
import os
import tarfile

import pytest

from test_team import api, cookie_of, link_call, team  # noqa: F401  (fixtures)
from test_users import fresh  # noqa: F401
from tidesight import __repository__, __version__, runtime, updates, webcheck
from tidesight.config import loads
from tidesight.enrich.db import JobLock


@pytest.fixture
def cfg(tmp_path):
    data = str(tmp_path / "data").replace("\\", "/")
    os.makedirs(data)
    return loads('[server]\ndata_dir = "%s"\n' % data, str(tmp_path / "tidesight.toml"))


def write(path, text):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w", encoding="utf-8", newline="\n") as fh:
        fh.write(text)


def code_tree(root, version, fcgi="#!/usr/bin/env python3\n# entry, old\n", htaccess="RewriteEngine On\n# old\n",
              extra=None):
    write(os.path.join(root, "server", "python", "tidesight", "__init__.py"), '__version__ = "%s"\n' % version)
    write(os.path.join(root, "server", "python", "tidesight", "jobs.py"), "X = 1\n")
    write(os.path.join(root, "server", "python", "tidesight.fcgi"), fcgi)
    write(os.path.join(root, "server", "python", "web.htaccess"), htaccess)
    write(os.path.join(root, "README.md"), "Tidesight %s\n" % version)
    for rel, text in (extra or {}).items():
        write(os.path.join(root, *rel.split("/")), text)


def release(tmp_path, version, members=None, **kw):
    """A download function serving a release archive as GitHub makes it (one top folder)."""
    src = tmp_path / ("release-src-" + version)
    code_tree(str(src), version, fcgi="#!/usr/bin/env python3\n# entry, new\n", htaccess="RewriteEngine On\n# new\n", **kw)
    buf = io.BytesIO()
    with tarfile.open(fileobj=buf, mode="w:gz") as tar:
        tar.add(str(src), arcname="Tidesight-%s" % version)
        for name, data in (members or {}).items():
            info = tarfile.TarInfo(name)
            info.size = len(data)
            tar.addfile(info, io.BytesIO(data))
    asked = []

    def download(url, dest, limit):
        asked.append(url)
        with open(dest, "wb") as fh:
            fh.write(buf.getvalue())

    download.asked = asked
    return download


def test_versions_and_the_daily_look(cfg):
    assert updates.parse_version("v1.10.2") == (1, 10, 2) and updates.parse_version("1.2") is None
    assert updates.due(cfg)
    st = updates.check(cfg, head=lambda url: (302, __repository__ + "/releases/tag/v99.0.0"))
    assert st["latest"] == "99.0.0" and st["available"] is True and st["current"] == __version__
    assert not updates.due(cfg)
    st = updates.check(cfg, head=lambda url: (302, __repository__ + "/releases"))  # a repository without releases
    assert st["latest"] is None and st["available"] is False and "no release" in st["error"]
    st = updates.check(cfg, head=lambda url: (_ for _ in ()).throw(OSError("offline")))
    assert "offline" in st["error"]
    st = updates.check(cfg, head=lambda url: (302, __repository__ + "/releases/tag/v" + __version__))
    assert st["available"] is False  # the running version


def test_a_clone_and_a_worktree_are_checkouts(tmp_path):
    assert not updates.is_checkout(str(tmp_path))
    write(str(tmp_path / "worktree" / ".git"), "gitdir: /elsewhere\n")
    os.makedirs(str(tmp_path / "clone" / ".git"))
    assert updates.is_checkout(str(tmp_path / "worktree")) and updates.is_checkout(str(tmp_path / "clone"))


def test_install_swaps_the_code_and_keeps_what_the_release_lacks(cfg, tmp_path):
    app, web = str(tmp_path / "site" / "app"), str(tmp_path / "site")
    code_tree(app, "0.1.0", extra={"tidesight.toml": "[server]\n", "notes.txt": "mine\n"})
    write(os.path.join(web, "tidesight.fcgi"), "#!/usr/bin/env python3\n# entry, old\n")  # an untouched copy
    write(os.path.join(web, ".htaccess"), "RewriteEngine On\n# edited by the owner\n")
    download = release(tmp_path, "9.9.9")
    done = updates.install(cfg, "9.9.9", code_dir=app, download=download, web_dirs=[web])
    assert download.asked == [__repository__ + "/archive/refs/tags/v9.9.9.tar.gz"]
    assert done["to"] == "9.9.9" and updates._announced_version(app) == "9.9.9"
    assert updates._announced_version(app + ".previous") == "0.1.0"
    assert open(os.path.join(app, "tidesight.toml")).read() == "[server]\n"  # carried over
    assert open(os.path.join(app, "notes.txt")).read() == "mine\n"
    assert open(os.path.join(web, "tidesight.fcgi")).read().endswith("# entry, new\n")  # refreshed
    assert open(os.path.join(web, ".htaccess")).read().endswith("# edited by the owner\n")  # left alone, and said
    assert any("edited by hand" in n for n in done["notes"])
    assert not [n for n in os.listdir(os.path.dirname(app)) if ".update-" in n]  # no leftovers

    rolled = updates.rollback(cfg, code_dir=app)
    assert (rolled["from"], rolled["to"]) == ("9.9.9", "0.1.0") and updates._announced_version(app) == "0.1.0"
    assert updates.state(cfg)["last_update"]["rollback"] is True
    assert updates._announced_version(app + ".previous") == "9.9.9"


def test_a_rollback_never_puts_back_half_a_version(cfg, tmp_path, monkeypatch):
    app = str(tmp_path / "site" / "app")
    code_tree(app, "0.1.0")
    code_tree(app + ".previous", "0.0.9")
    real, moved = os.rename, []

    def refuse(src, dst):  # the new code cannot be put in place
        moved.append(dst)
        if dst == app and len(moved) == 3:
            raise PermissionError("in use")
        real(src, dst)
    with monkeypatch.context() as m, pytest.raises((PermissionError, updates.UpdateError)):  # Windows: with what to do
        m.setattr(updates.os, "rename", refuse)
        updates.install(cfg, "9.9.9", code_dir=app, download=release(tmp_path, "9.9.9"))
    assert updates._announced_version(app) == "0.1.0" and updates._announced_version(app + ".previous") == "0.0.9"
    os.remove(os.path.join(app + ".previous", "server", "python", "tidesight", "__init__.py"))  # what an older update left
    with pytest.raises(updates.UpdateError, match="no previous version"):
        updates.rollback(cfg, code_dir=app)
    assert updates._announced_version(app) == "0.1.0"


@pytest.mark.parametrize("problem", ["git", "version", "path", "syntax", "link"])
def test_a_failed_install_changes_nothing(cfg, tmp_path, problem):
    app = str(tmp_path / "app")
    code_tree(app, "0.1.0")
    kw = {}
    if problem == "git":
        os.makedirs(os.path.join(app, ".git"))
    if problem == "path":
        kw["members"] = {"Tidesight-9.9.9/../escaped.txt": b"x"}
    if problem == "syntax":
        kw["extra"] = {"server/python/tidesight/broken.py": "def (:\n"}
    download = release(tmp_path, "9.9.8" if problem == "version" else "9.9.9", **kw)
    if problem == "link":
        def download(url, dest, limit):  # noqa: F811  an archive with a symbolic link out of the folder
            buf = io.BytesIO()
            with tarfile.open(fileobj=buf, mode="w:gz") as tar:
                info = tarfile.TarInfo("Tidesight-9.9.9/server/python/tidesight/__init__.py")
                data = b'__version__ = "9.9.9"\n'
                info.size = len(data)
                tar.addfile(info, io.BytesIO(data))
                link = tarfile.TarInfo("Tidesight-9.9.9/evil")
                link.type, link.linkname = tarfile.SYMTYPE, "/etc/passwd"
                tar.addfile(link)
            open(dest, "wb").write(buf.getvalue())
    if problem == "link":
        updates.install(cfg, "9.9.9", code_dir=app, download=download)  # the link is skipped, never followed
        assert not os.path.lexists(os.path.join(app, "evil"))
        return
    with pytest.raises(updates.UpdateError):
        updates.install(cfg, "9.9.9", code_dir=app, download=download)
    assert updates._announced_version(app) == "0.1.0" and not os.path.exists(app + ".previous")
    assert not os.path.exists(str(tmp_path / "escaped.txt"))
    assert not [n for n in os.listdir(str(tmp_path)) if ".update-" in n]


def test_a_requested_update_runs_once(cfg, tmp_path, monkeypatch):
    app = str(tmp_path / "app")
    code_tree(app, "0.1.0")
    monkeypatch.setattr(updates, "CODE_DIR", app)  # (the repository running the tests is a git checkout)
    updates.check(cfg, head=lambda url: (302, __repository__ + "/releases/tag/v9.9.9"))
    with pytest.raises(updates.UpdateError):
        updates.request(cfg, "9.9.8", "owner")  # only the latest
    updates.request(cfg, "9.9.9", "owner")
    assert updates.state(cfg)["request"]["requested_by"] == "owner"
    done = updates.run_requested(cfg, download=release(tmp_path, "9.9.9"), code_dir=app)
    assert done["to"] == "9.9.9" and updates.state(cfg)["request"] is None
    assert updates.state(cfg)["last_update"]["requested_by"] == "owner"
    assert updates.run_requested(cfg, download=release(tmp_path, "9.9.9"), code_dir=app) is None  # spent
    updates.check(cfg, head=lambda url: (302, __repository__ + "/releases/tag/v9.9.10"))
    updates.request(cfg, "9.9.10", "owner")
    failed = updates.run_requested(cfg, download=release(tmp_path, "9.9.9"), code_dir=app)  # announces 9.9.9
    assert "announces" in failed["error"] and updates.state(cfg)["last_update"]["error"]
    assert updates._announced_version(app) == "9.9.9"


def test_admins_ask_for_an_update_in_the_dashboard(team, tmp_path, monkeypatch):
    app, data_dir, path, owner = team
    monkeypatch.setattr(updates, "CODE_DIR", str(tmp_path / "app"))  # not the git checkout running the tests
    from tidesight.config import load
    cfg = load(path)
    st = api(app, "GET", "update", owner).json()
    assert st["current"] == __version__ and st["available"] is False and st["repository"] == __repository__
    updates.check(cfg, head=lambda url: (302, __repository__ + "/releases/tag/v99.0.0"))
    assert api(app, "GET", "update", owner).json()["available"] is True
    # "Check now": GitHub is asked at once, but not twice in 30 seconds.
    asked_github = []
    monkeypatch.setattr(updates, "_head", lambda url: asked_github.append(url) or (302, __repository__ + "/releases/tag/v99.0.0"))
    assert api(app, "POST", "update_check", owner).json()["latest"] == "99.0.0" and asked_github == []  # just checked
    monkeypatch.setattr(updates, "RECHECK_MIN_MS", 0)
    checked = api(app, "POST", "update_check", owner).json()
    assert checked["available"] is True and asked_github == [__repository__ + "/releases/latest"]
    assert api(app, "POST", "update", owner, {"version": "98.0.0"}).code == 409
    asked = api(app, "POST", "update", owner, {"version": "99.0.0"})
    assert asked.code == 201 and asked.json()["request"]["version"] == "99.0.0"
    assert api(app, "DELETE", "update", owner).json()["request"] is None
    token = api(app, "POST", "users", owner, {"name": "viewer1", "role": "viewer"}).json()["token"]
    viewer = cookie_of(link_call(app, {"token": token, "password": "viewer password"}))
    assert api(app, "POST", "update_check", viewer).code == 403
    assert api(app, "GET", "update", viewer).code == 403 and api(app, "POST", "update", viewer, {"version": "99.0.0"}).code == 403
    os.makedirs(str(tmp_path / "app" / ".git"))
    refused = api(app, "POST", "update", owner, {"version": "99.0.0"})
    assert refused.code == 409 and "git pull" in refused.json()["error"]  # a git checkout is left to git


def test_one_update_at_a_time(cfg, tmp_path, monkeypatch):
    from tidesight import jobs
    app = str(tmp_path / "app")
    code_tree(app, "0.1.0")
    monkeypatch.setattr(updates, "CODE_DIR", app)
    updates.check(cfg, head=lambda url: (302, __repository__ + "/releases/tag/v9.9.9"))
    updates.request(cfg, "9.9.9", "owner")
    with JobLock(cfg.data_dir, "update"):  # another run is updating: the request waits for the next run
        assert updates.run_requested(cfg, download=release(tmp_path, "9.9.9"), code_dir=app) is None
        with pytest.raises(updates.UpdateError):
            updates.install_now(cfg, "9.9.9", download=release(tmp_path, "9.9.9"), code_dir=app)
        with pytest.raises(updates.UpdateError):
            updates.rollback(cfg, code_dir=app)
    assert updates.state(cfg)["request"]["version"] == "9.9.9"
    failed = updates.install_now(cfg, "9.9.9", download=release(tmp_path, "9.9.8"), code_dir=app)
    assert "announces" in failed["error"] and updates.state(cfg)["request"] is None  # the command line replaces it
    assert updates.state(cfg)["last_update"]["error"] == failed["error"]

    path = str(tmp_path / "tidesight.toml")
    with open(path, "w", encoding="utf-8") as fh:
        fh.write('[server]\ndata_dir = "%s"\n' % cfg.data_dir.replace("\\", "/"))
    with pytest.raises(SystemExit, match="No release to install: no release published"):
        jobs.main(["-q", "--config", path, "update", "--install"])  # (the stand-in GitHub has no release)


def test_an_interrupted_install_is_said_and_not_tried_again(cfg, tmp_path, monkeypatch):
    app = str(tmp_path / "app")
    code_tree(app, "0.1.0")
    monkeypatch.setattr(updates, "CODE_DIR", app)
    os.makedirs(str(tmp_path / ".app.update-dead" / "code"))  # left by a run that was stopped half-way
    updates.check(cfg, head=lambda url: (302, __repository__ + "/releases/tag/v9.9.9"))
    updates.request(cfg, "9.9.9", "owner")
    seen = {}

    def download(url, dest, limit):  # while it downloads, the request says the installation started
        seen["request"] = updates.state(cfg)["request"]
        release(tmp_path, "9.9.9")(url, dest, limit)

    assert updates.run_requested(cfg, download=download, code_dir=app)["to"] == "9.9.9"
    assert seen["request"]["started_at"] >= seen["request"]["requested_at"]
    with pytest.raises(updates.UpdateError):
        updates.request(cfg, "9.9.8", "owner")
    assert not os.path.exists(str(tmp_path / ".app.update-dead"))
    assert updates.state(cfg)["request"] is None

    updates.check(cfg, head=lambda url: (302, __repository__ + "/releases/tag/v9.9.10"))
    updates.request(cfg, "9.9.10", "owner")
    started = dict(updates.state(cfg)["request"], started_at=1)  # the process installing it was killed
    updates._write(updates._path(cfg, updates.REQUEST_FILE), started)
    assert updates.phase(cfg) == "interrupted"
    done = updates.run_requested(cfg, download=release(tmp_path, "9.9.10"), code_dir=app)
    assert "interrupted" in done["error"] and updates.state(cfg)["request"] is None
    assert updates._announced_version(app) == "9.9.9"  # not tried again


def test_an_update_being_installed_cannot_be_withdrawn(team, tmp_path, monkeypatch):
    app, data_dir, path, owner = team
    monkeypatch.setattr(updates, "CODE_DIR", str(tmp_path / "app"))
    from tidesight.config import load
    cfg = load(path)
    updates.check(cfg, head=lambda url: (302, __repository__ + "/releases/tag/v99.0.0"))
    assert api(app, "POST", "update", owner, {"version": "99.0.0"}).code == 201
    updates._write(updates._path(cfg, updates.REQUEST_FILE), dict(updates.state(cfg)["request"], started_at=1))
    with JobLock(cfg.data_dir, "update"):  # held by the process installing it
        refused = api(app, "DELETE", "update", owner)
        assert refused.code == 409 and "being installed" in refused.json()["error"]
        assert api(app, "POST", "update", owner, {"version": "99.0.0"}).code == 409
        now = api(app, "GET", "update", owner).json()
        assert now["request"]["started_at"] == 1 and now["state"] == "installing"
    # Its process was stopped (no cron here to say so): it can be asked for again, or withdrawn.
    assert api(app, "GET", "update", owner).json()["state"] == "interrupted"
    again = api(app, "POST", "update", owner, {"version": "99.0.0"})
    assert again.code == 201 and again.json()["state"] == "requested" and "started_at" not in again.json()["request"]
    updates._write(updates._path(cfg, updates.REQUEST_FILE), dict(updates.state(cfg)["request"], started_at=1))
    gone = api(app, "DELETE", "update", owner)
    assert gone.code == 200 and gone.json()["request"] is None and gone.json()["state"] == "available"


@pytest.mark.skipif(os.name == "nt", reason="POSIX permissions")
def test_an_update_keeps_the_code_private(cfg, tmp_path):
    site = tmp_path / "site"
    app, web = str(site / "app"), str(site)
    code_tree(app, "0.1.0")
    write(os.path.join(web, "tidesight.fcgi"), "#!/usr/bin/env python3\n# entry, old\n")
    write(os.path.join(web, ".htaccess"), "RewriteEngine On\n# old\n")
    os.chmod(os.path.join(web, "tidesight.fcgi"), 0o755)
    os.chmod(os.path.join(web, ".htaccess"), 0o644)
    for root, dirs, files in os.walk(app):
        for name in files:
            os.chmod(os.path.join(root, name), 0o600)
    os.chmod(app, 0o700)  # the guide's chmod 700 app
    updates.install(cfg, "9.9.9", code_dir=app, download=release(tmp_path, "9.9.9"), web_dirs=[web])
    assert os.stat(app).st_mode & 0o777 == 0o700
    loose = [os.path.join(r, n) for r, ds, fs in os.walk(app) for n in ds + fs
             if os.stat(os.path.join(r, n)).st_mode & 0o077]
    assert not loose
    assert os.stat(os.path.join(web, "tidesight.fcgi")).st_mode & 0o777 == 0o755  # the web server runs it
    assert os.stat(os.path.join(web, ".htaccess")).st_mode & 0o777 == 0o644  # and reads it


@pytest.mark.skipif(os.name == "nt", reason="POSIX permissions")
def test_cron_repairs_what_an_older_updater_left_open(cfg, tmp_path):
    app = str(tmp_path / "app")
    code_tree(app, "0.2.0")
    code_tree(app + ".previous", "0.1.0")
    os.chmod(app + ".previous", 0o700)
    os.chmod(app, 0o755)
    os.chmod(os.path.join(app, "README.md"), 0o644)
    updates._write(updates._path(cfg, updates.STATE_FILE), {"last_update": {"from": "0.1.0", "to": "0.2.0", "at": 1}})
    assert updates.settle(cfg, code_dir=app) is True
    assert os.stat(app).st_mode & 0o777 == 0o700 and os.stat(os.path.join(app, "README.md")).st_mode & 0o077 == 0
    assert updates.state(cfg)["last_update"]["settled"] is True
    assert updates.settle(cfg, code_dir=app) is False  # once


def test_settling_needs_an_update(cfg, tmp_path):
    assert updates.settle(cfg, code_dir=str(tmp_path / "app")) is False


def test_an_update_asked_for_starts_at_once(team, tmp_path, monkeypatch):
    app, data_dir, path, owner = team
    monkeypatch.setattr(updates, "CODE_DIR", str(tmp_path / "app"))
    from tidesight.config import load
    updates.check(load(path), head=lambda url: (302, __repository__ + "/releases/tag/v99.0.0"))
    started = []
    monkeypatch.setattr(updates, "start_requested", lambda cfg: started.append(cfg.path) or True)
    assert api(app, "POST", "update", owner, {"version": "99.0.0"}).code == 201
    assert started == [path]


def test_start_requested_runs_jobs_update_requested_on_its_own(cfg, tmp_path, monkeypatch):
    import subprocess
    import sys
    from conftest import REAL_START_REQUESTED as real  # the conftest stand-in replaced it
    monkeypatch.setattr(updates, "CODE_DIR", str(tmp_path / "app"))
    calls = []

    class Child:
        def __init__(self, cmd, **kw):
            calls.append((cmd, kw))

        def poll(self):
            return 0

    monkeypatch.setattr(subprocess, "Popen", Child)
    cfg.path = str(tmp_path / "tidesight.toml")
    assert real(cfg) is True
    cmd, kw = calls[0]
    assert cmd == [sys.executable, "-m", "tidesight.jobs", "-q", "--config", os.path.abspath(cfg.path), "update", "--requested"]
    assert kw["cwd"] == os.path.join(str(tmp_path / "app"), "server", "python")
    assert kw["stdin"] is subprocess.DEVNULL and kw["stdout"] is subprocess.DEVNULL
    monkeypatch.setattr(subprocess, "Popen", lambda *a, **k: (_ for _ in ()).throw(OSError("no processes")))
    assert real(cfg) is False  # the next cron run installs it
    cfg.path = None
    assert real(cfg) is False


def test_jobs_update_requested(cfg, tmp_path, monkeypatch):
    from tidesight import jobs
    path = str(tmp_path / "tidesight.toml")
    with open(path, "w", encoding="utf-8") as fh:
        fh.write('[server]\ndata_dir = "%s"\n' % cfg.data_dir.replace("\\", "/"))
    seen = []
    monkeypatch.setattr(updates, "run_requested", lambda c, web_dirs=None: seen.append(c.data_dir) or {"to": "9.9.9"})
    assert jobs.main(["-q", "--config", path, "update", "--requested"]) == 0
    assert seen == [cfg.data_dir]


class Killed(BaseException):
    """The process is stopped there: nothing after it runs, not even what cleans up."""


def test_an_update_stopped_after_the_new_code_is_in_place_is_an_update(cfg, tmp_path, monkeypatch):
    app, web = str(tmp_path / "app"), str(tmp_path / "web")
    code_tree(app, "0.1.0")
    write(os.path.join(web, "tidesight.fcgi"), "#!/usr/bin/env python3\n# entry, old\n")
    monkeypatch.setattr(updates, "CODE_DIR", app)
    updates._write(updates._path(cfg, updates.REQUEST_FILE), {"version": "9.9.9", "requested_by": "owner", "requested_at": 1})

    def killed(*args):
        raise Killed()

    with monkeypatch.context() as m, pytest.raises(Killed):
        m.setattr(updates, "_follow_web_copies", killed)
        m.setattr(updates, "cancel", lambda cfg: None)
        updates.run_requested(cfg, download=release(tmp_path, "9.9.9"), code_dir=app, web_dirs=[web])
    assert updates.phase(cfg) == "installed" and updates.state(cfg)["request"]["started_at"]
    done = updates.run_requested(cfg, code_dir=app, web_dirs=[web])  # the next cron run
    assert (done["from"], done["to"], done["requested_by"]) == ("0.1.0", "9.9.9", "owner") and "error" not in done
    with open(os.path.join(web, "tidesight.fcgi"), encoding="utf-8") as fh:
        assert "entry, new" in fh.read()  # what was left to do is done
    assert updates.state(cfg)["request"] is None and updates.state(cfg)["last_update"]["to"] == "9.9.9"


def test_trouble_with_the_website_copies_is_a_note_not_a_failure(cfg, tmp_path, monkeypatch):
    app, web = str(tmp_path / "app"), str(tmp_path / "web")
    code_tree(app, "0.1.0")
    write(os.path.join(web, "tidesight.fcgi"), "#!/usr/bin/env python3\n# entry, old\n")
    write(os.path.join(web, ".htaccess"), "# mine\n")
    copy = updates.shutil.copyfile

    def refused(src, dst, *args, **kw):
        if dst.endswith(".new"):
            raise PermissionError(13, "Permission denied", dst)
        return copy(src, dst, *args, **kw)

    monkeypatch.setattr(updates.shutil, "copyfile", refused)
    done = updates.install_now(cfg, "9.9.9", download=release(tmp_path, "9.9.9"), code_dir=app, web_dirs=[web])
    assert "error" not in done and updates._announced_version(app) == "9.9.9"
    assert len(done["to_do"]) == 2 and "tidesight.fcgi could not be refreshed (Permission denied)" in done["to_do"][0]
    assert ".htaccess was edited by hand" in done["to_do"][1] and set(done["to_do"]) <= set(done["notes"])


DAY = 24 * 3600 * 1000
NOW = 1_800_000_000_000
SERIES = "%s.9999.0" % __version__.split(".")[0]  # a later version whose first number is the same


@pytest.fixture
def alone(cfg, tmp_path, monkeypatch):
    """An installation, not a git checkout, at a time that the test sets: alone.now."""
    class Alone:
        now = NOW
        app = str(tmp_path / "site" / "app")
        github = (404, None)  # what it answers when it is asked for the latest release

        def found(self, version):
            self.github = (302, __repository__ + "/releases/tag/v" + version)
            updates.check(cfg)

        def cron(self, version, **kw):
            return updates.run_requested(cfg, download=release(tmp_path, version, **kw), code_dir=self.app)

    a = Alone()
    code_tree(a.app, __version__)
    monkeypatch.setattr(updates, "CODE_DIR", a.app)
    monkeypatch.setattr(updates, "_head", lambda url: a.github)
    monkeypatch.setattr(updates.time, "time", lambda: a.now / 1000)
    monkeypatch.setattr(updates.time, "sleep", lambda seconds: None)
    return a


def test_a_new_version_installs_itself_after_two_days(cfg, tmp_path, alone):
    assert updates.plan(cfg) == {"on": True, "fixed": False, "at": None, "why": None} and alone.cron(SERIES) is None
    alone.found(SERIES)
    due = updates.state(cfg)["automatic"]["at"]
    assert due == NOW + 2 * DAY and updates.phase(cfg) == "available" and alone.cron(SERIES) is None
    alone.now += DAY
    alone.found(SERIES)  # the daily look: the two days count from the first
    assert updates.plan(cfg)["at"] == due
    later = SERIES[:-1] + "1"
    alone.found(later)  # another release took its place: its own two days
    assert updates.plan(cfg)["at"] == NOW + 3 * DAY
    alone.now += 2 * DAY
    done = alone.cron(later)
    assert done["to"] == later and done["automatic"] is True and done["requested_by"] is None and "error" not in done
    assert updates._announced_version(alone.app) == later and updates.state(cfg)["request"] is None


def test_a_release_withdrawn_meanwhile_is_not_installed(cfg, alone):
    alone.found(SERIES)
    alone.now += DAY
    alone.found(SERIES)
    alone.now += DAY  # due before the next daily look
    alone.github = (302, __repository__ + "/releases/tag/v" + __version__)
    assert alone.cron(SERIES) is None and updates._announced_version(alone.app) == __version__
    alone.found(SERIES)
    alone.now += 2 * DAY
    alone.github = (429, None)  # GitHub refuses for a while: what was known stays, and it is asked again an hour later
    assert alone.cron(SERIES) is None and updates.state(cfg)["latest"] == SERIES and "429" in updates.state(cfg)["error"]
    alone.github = (302, __repository__ + "/releases/tag/v" + SERIES)
    assert alone.cron(SERIES) is None
    alone.now += DAY // 24 + 1
    assert alone.cron(SERIES)["to"] == SERIES


def test_a_clock_that_was_ahead(cfg, alone):
    alone.now += 400 * DAY
    alone.found(SERIES)
    alone.now -= 400 * DAY
    assert updates.due(cfg) and updates.plan(cfg)["at"] == alone.now + 2 * DAY
    alone.found(SERIES)  # the look that this asks for: from here on the two days pass
    alone.now += 2 * DAY
    assert alone.cron("%s.9998.0" % SERIES[0])["error"]
    alone.now -= 30 * DAY  # it was ahead again when that failed
    alone.found(SERIES)
    alone.now += 2 * DAY
    assert alone.cron(SERIES)["to"] == SERIES


def test_what_does_not_install_itself(cfg, tmp_path, alone):
    major = "%d.0.0" % (int(__version__.split(".")[0]) + 1)
    alone.found(major)
    alone.now += 9 * DAY
    assert updates.plan(cfg)["why"] == "major" and alone.cron(major) is None
    alone.found(SERIES)
    updates.set_automatic(cfg, False)
    assert updates.plan(cfg) == {"on": False, "fixed": False, "at": None, "why": "off"}
    alone.now += 9 * DAY
    assert alone.cron(SERIES) is None and updates._announced_version(alone.app) == __version__
    updates.set_automatic(cfg, True)
    assert updates.plan(cfg)["at"] < alone.now
    cfg.server["auto_update"] = False  # the configuration file wins
    assert updates.plan(cfg) == {"on": False, "fixed": True, "at": None, "why": "off"} and alone.cron(SERIES) is None
    with pytest.raises(updates.UpdateError, match="auto_update"):
        updates.set_automatic(cfg, True)
    cfg.server["auto_update"] = True
    os.makedirs(os.path.join(alone.app, ".git"))
    assert updates.plan(cfg)["fixed"] and alone.cron(SERIES) is None


def test_the_switch_is_not_lost_while_github_is_asked(cfg, alone):
    def slow(url):
        updates.set_automatic(cfg, False)  # an admin, meanwhile
        return 302, __repository__ + "/releases/tag/v" + SERIES
    updates.check(cfg, head=slow)
    assert updates.plan(cfg)["why"] == "off"


def test_going_back_is_respected(cfg, alone):
    alone.found(SERIES)
    alone.now += 2 * DAY
    assert alone.cron(SERIES)["to"] == SERIES
    updates.rollback(cfg, code_dir=alone.app)
    alone.now += 9 * DAY
    # The version in the file is what a rollback left; the running code is __version__ again.
    assert updates.plan(cfg)["why"] == "rolled_back" and alone.cron(SERIES) is None and updates.phase(cfg) == "rolled_back"
    doc = updates._read(updates._path(cfg, updates.STATE_FILE))
    doc["last_update"] = {"from": __version__, "to": SERIES, "at": 1}  # the folders swapped by hand: nothing said so
    updates._write(updates._path(cfg, updates.STATE_FILE), doc)
    assert updates.plan(cfg)["why"] == "rolled_back"
    doc["last_update"] = {"from": SERIES, "to": __version__, "at": 1}  # jobs.py update --install, of the older one
    updates._write(updates._path(cfg, updates.STATE_FILE), doc)
    assert updates.plan(cfg)["why"] == "rolled_back"
    alone.found(SERIES[:-1] + "1")
    assert updates.plan(cfg)["at"] == alone.now + 2 * DAY


def test_a_failure_is_tried_again_the_day_after_three_times(cfg, alone, monkeypatch):
    alone.found(SERIES)
    alone.now += 2 * DAY
    for n in (1, 2, 3):
        failed = alone.cron("%s.9998.0" % SERIES[0])  # the archive announces another version
        assert "announces" in failed["error"] and failed["tries"] == n and updates.phase(cfg) == "failed"
        if n < 3:
            assert updates.plan(cfg)["at"] == alone.now + DAY and alone.cron(SERIES) is None
            alone.now += DAY
    assert updates.plan(cfg)["why"] == "failed"
    alone.now += 9 * DAY
    assert alone.cron(SERIES) is None
    monkeypatch.setattr(runtime, "now", lambda: (9, 9, 9))  # the server's Python changed: worth trying
    assert alone.cron(SERIES)["to"] == SERIES


def test_a_version_for_a_newer_python_waits_for_it(cfg, alone, monkeypatch):
    needs = {"server/python/tidesight/runtime.py": "RUNS = (3, 9)\nMIN = (98, 0)\n"}
    alone.found(SERIES)
    alone.now += 2 * DAY
    failed = alone.cron(SERIES, extra=needs)
    assert "needs Python 98.0 or later" in failed["error"] and failed["refused"] is True
    assert updates._announced_version(alone.app) == __version__ and not os.path.exists(alone.app + ".previous")
    assert updates.plan(cfg)["why"] == "failed"  # once is enough: the same server would say the same
    monkeypatch.setattr(runtime, "now", lambda: (98, 0, 0))
    assert updates.plan(cfg)["at"] == alone.now + DAY


def test_a_version_that_does_not_start_is_not_put_in_place(cfg, tmp_path, alone):
    broken = {"server/python/tidesight/wsgi.py": "import a_module_this_python_lacks\n"}
    with pytest.raises(updates.Refused, match="does not start here.*a_module_this_python_lacks"):
        updates.install(cfg, "9.9.9", code_dir=alone.app, download=release(tmp_path, "9.9.9", extra=broken))
    assert updates._announced_version(alone.app) == __version__


@pytest.mark.parametrize("answers,stays", [
    ([(200, __version__), (200, __version__), (500, None), (200, "9.9.9")], True),    # the previous code, a hiccup, the new one
    ([(200, __version__), (200, __version__)], True),                                 # still the previous code: nothing wrong
    ([(None, None), (500, None)], True),                                              # it did not answer before either
    ([(200, __version__), (500, None)], False),
    ([(200, __version__), (None, None)], False),
    ([(200, __version__), (404, None)], False),                                       # its .htaccess, for one
])
def test_the_version_before_comes_back_when_the_website_stops_answering(cfg, tmp_path, alone, monkeypatch, answers, stays):
    web = str(tmp_path / "site")
    write(os.path.join(web, "tidesight.fcgi"), "#!/usr/bin/env python3\n# entry, old\n")
    monkeypatch.setattr(webcheck, "health", lambda cfg: answers.pop(0) if len(answers) > 1 else answers[0])
    monkeypatch.setattr(updates.time, "sleep", lambda seconds: None)
    done = updates.install_now(cfg, "9.9.9", download=release(tmp_path, "9.9.9"), code_dir=alone.app, web_dirs=[web])
    with open(os.path.join(web, "tidesight.fcgi"), encoding="utf-8") as fh:
        entry = fh.read()
    if stays:
        assert "error" not in done and updates._announced_version(alone.app) == "9.9.9" and "entry, new" in entry
    else:
        assert "did not answer" in done["error"] and "%s was put back" % __version__ in done["error"] and done["refused"]
        assert updates._announced_version(alone.app) == __version__ and "entry, old" in entry
        assert sorted(os.listdir(web)) == ["app", "tidesight.fcgi"]  # nobody goes back to a version that fails


@pytest.mark.parametrize("then,stays", [((200, "9.9.9"), True), ((500, None), False)])
def test_stopped_while_the_website_was_asked(cfg, tmp_path, alone, monkeypatch, then, stays):
    asked = []

    def health(cfg):
        asked.append(1)
        if len(asked) == 2:
            raise Killed()
        return (200, __version__) if len(asked) == 1 else then
    monkeypatch.setattr(webcheck, "health", health)
    with pytest.raises(Killed):
        updates.install_now(cfg, "9.9.9", download=release(tmp_path, "9.9.9"), code_dir=alone.app)
    assert updates._announced_version(alone.app) == "9.9.9" and updates.state(cfg)["request"]["answered"] is True
    done = updates.run_requested(cfg, code_dir=alone.app)  # the next cron run
    assert updates.state(cfg)["request"] is None and updates.state(cfg)["last_update"] == done
    if stays:
        assert "error" not in done and (done["from"], done["to"]) == (__version__, "9.9.9")
    else:
        assert "did not answer" in done["error"] and done["refused"] and updates._announced_version(alone.app) == __version__


def test_put_back_by_the_php_edition_s_watch(cfg, tmp_path, alone):
    updates._write(updates._path(cfg, updates.REQUEST_FILE), {"version": "9.9.9", "started_at": 1, "answered": True, "automatic": True})
    write(os.path.join(alone.app, "put-back"), "")
    done = updates.run_requested(cfg, code_dir=alone.app)
    assert "%s was put back" % __version__ in done["error"] and done["refused"] and not os.path.exists(os.path.join(alone.app, "put-back"))


def test_put_back_by_the_question_whether_it_answers(cfg, tmp_path, alone, monkeypatch):
    def health(cfg):  # the first request ends in an error, and the watch goes back; the next one gets the previous code
        if updates._announced_version(alone.app) == "9.9.9":
            os.rename(alone.app, str(tmp_path / "gone"))
            os.rename(alone.app + ".previous", alone.app)
            write(os.path.join(alone.app, "put-back"), "")
            return 500, None
        return 200, __version__
    monkeypatch.setattr(webcheck, "health", health)
    done = updates.install_now(cfg, "9.9.9", download=release(tmp_path, "9.9.9"), code_dir=alone.app)
    assert "%s was put back" % __version__ in done["error"] and done["refused"]


def test_a_mark_nobody_answers_for_goes(cfg, alone, monkeypatch):
    marks = []
    monkeypatch.setattr(updates, "_trial", lambda code_dir, on: marks.append((code_dir, on)))
    assert alone.cron(SERIES) is None and not marks
    write(os.path.join(alone.app + ".previous", "on-trial"), "")  # its job was stopped, and an admin withdrew the request
    assert alone.cron(SERIES) is None and marks == [(alone.app + ".previous", False)]


def test_a_version_that_is_there_is_not_installed_over_itself(cfg, tmp_path, alone):
    """Another installation that shares the code put it there, and may still go back: the version before is what it needs."""
    code_tree(alone.app, "9.9.9")
    code_tree(alone.app + ".previous", __version__)
    done = updates.install_now(cfg, "9.9.9", download=release(tmp_path, "9.9.9"), code_dir=alone.app)
    assert "in place already" in done["error"] and updates._announced_version(alone.app + ".previous") == __version__


def test_passenger_s_file_is_above_the_folder_that_the_web_shows(cfg, tmp_path, alone):
    site, entry = str(tmp_path / "site"), {"server/python/passenger_wsgi.py": "# tidesight, old\n"}
    code_tree(alone.app, __version__, extra=entry)
    write(os.path.join(site, "passenger_wsgi.py"), "# tidesight, old\n")
    write(str(tmp_path / "passenger_wsgi.py"), "# another program\n")
    write(os.path.join(site, ".htaccess"), "# somebody else's\n")
    os.makedirs(os.path.join(site, "public"))
    entry["server/python/passenger_wsgi.py"] = "# tidesight, new\n"
    done = updates.install_now(cfg, "9.9.9", download=release(tmp_path, "9.9.9", extra=entry), code_dir=alone.app, web_dirs=[os.path.join(site, "public")])
    with open(os.path.join(site, "passenger_wsgi.py"), encoding="utf-8") as fh:
        assert fh.read() == "# tidesight, new\n" and "to_do" not in done and os.path.exists(os.path.join(site, "tmp", "restart.txt"))
    write(os.path.join(site, "passenger_wsgi.py"), "# tidesight, mine\n")
    os.rename(alone.app, str(tmp_path / "code"))  # the code elsewhere
    entry["server/python/passenger_wsgi.py"] = "# tidesight, newer\n"
    done = updates.install_now(cfg, "9.9.10", download=release(tmp_path, "9.9.10", extra=entry), code_dir=str(tmp_path / "code"), web_dirs=[os.path.join(site, "public"), site])
    assert len(done["to_do"]) == 1 and "edited by hand" in done["to_do"][0] and not os.path.exists(str(tmp_path / "tmp"))


def test_the_version_before_cannot_be_put_back_yet(cfg, tmp_path, alone, monkeypatch):
    answers = [(200, __version__), (None, None)]
    monkeypatch.setattr(webcheck, "health", lambda cfg: answers.pop(0) if len(answers) > 1 else answers[0])
    back = updates._swap_back
    monkeypatch.setattr(updates, "_swap_back", lambda *args: (_ for _ in ()).throw(PermissionError("in use")))
    done = updates.install_now(cfg, "9.9.9", download=release(tmp_path, "9.9.9"), code_dir=alone.app)
    assert done["stuck"] and "in use" in done["error"] and updates.phase(cfg) == "failed" and updates.state(cfg)["request"]
    monkeypatch.setattr(updates, "_swap_back", back)  # nothing uses the folder any more: the next cron run
    done = updates.run_requested(cfg, code_dir=alone.app)
    assert done["refused"] and "%s was put back" % __version__ in done["error"] and updates._announced_version(alone.app) == __version__
    assert updates.state(cfg)["request"] is None and "stuck" not in done


def test_the_first_line_of_the_entry_point_after_a_stop_and_in_a_release(cfg, tmp_path):
    app, web = str(tmp_path / "app"), str(tmp_path / "web")
    code_tree(app + ".previous", "1.0.0", fcgi="#!/usr/bin/python3\n# entry, old\n")
    code_tree(app, "1.1.0", fcgi="#!/usr/bin/env python3\n# entry, new\n")
    for mine, then in (("#!/my/python\n# entry, new\n", "#!/my/python\n# entry, new\n"),      # the job that was stopped did it
                       ("#!/usr/bin/python3\n# entry, old\n", "#!/usr/bin/env python3\n# entry, new\n")):  # as Tidesight made it
        write(os.path.join(web, "tidesight.fcgi"), mine)
        done = updates._follow_web_copies({"previous": app + ".previous", "notes": []}, app, [web])
        with open(os.path.join(web, "tidesight.fcgi"), encoding="utf-8") as fh:
            assert fh.read() == then and "to_do" not in done


def test_the_first_line_of_the_entry_point_is_the_owner_s(cfg, tmp_path, alone):
    web = str(tmp_path / "site")
    write(os.path.join(web, "tidesight.fcgi"), "#!/home/me/.pyenv/bin/python3.13\n# entry, old\n")  # install.py wrote it
    write(os.path.join(web, "passenger_wsgi.py"), "# mine\n")
    done = updates.install_now(cfg, "9.9.9", download=release(tmp_path, "9.9.9"), code_dir=alone.app, web_dirs=[web])
    with open(os.path.join(web, "tidesight.fcgi"), encoding="utf-8") as fh:
        assert fh.read() == "#!/home/me/.pyenv/bin/python3.13\n# entry, new\n"
    assert os.path.exists(os.path.join(web, "tmp", "restart.txt"))  # Passenger loads the new code
    assert "error" not in done
    write(os.path.join(web, ".htaccess"), "# mine\n")
    again = updates.install_now(cfg, "9.9.10", download=release(tmp_path, "9.9.10"), code_dir=alone.app, web_dirs=[web])
    assert "to_do" not in again  # nothing is new in those files: nothing to compare


def test_a_serve_py_that_does_not_start(cfg, tmp_path, alone, monkeypatch):
    monkeypatch.setenv("TIDESIGHT_SERVES_ITSELF", "http://127.0.0.1:9")
    with pytest.raises(updates.Refused, match="no luck"):
        updates.install(cfg, "9.9.9", code_dir=alone.app, download=release(tmp_path, "9.9.9", extra={"serve.py": "import sys\nsys.exit('no luck' if '--check' in sys.argv else 0)\n"}))
    assert updates._announced_version(alone.app) == __version__
    unsure = {"serve.py": "import sys\nsys.exit(75)\n"}  # this server let it try nothing: not the release's fault
    assert updates.install(cfg, "9.9.9", code_dir=alone.app, download=release(tmp_path, "9.9.9", extra=unsure))["to"] == "9.9.9"


def test_what_the_website_answers(cfg):
    asked = []

    def fetch(url, timeout):
        asked.append(url)
        nonce = url.rsplit("=", 1)[1]
        return 200, json.dumps({"version": "1.2.3", "check": webcheck.check_digest(cfg, nonce)}).encode()

    assert webcheck.health(cfg, fetch) == (None, None) and not asked  # no address
    cfg.server["public_url"] = "https://stats.example.com/"
    assert webcheck.health(cfg, fetch) == (200, "1.2.3") and asked[0].startswith("https://stats.example.com/health?check=")
    assert webcheck.health(cfg, lambda url, timeout: (200, b'{"version": "1.2.3", "check": "another"}')) == (200, None)
    assert webcheck.health(cfg, lambda url, timeout: (503, b"")) == (503, None)
    assert webcheck.health(cfg, lambda url, timeout: (_ for _ in ()).throw(OSError("refused"))) == (None, None)


def test_the_switch_of_the_status_page(team, tmp_path, monkeypatch):
    app, data_dir, path, owner = team
    monkeypatch.setattr(updates, "CODE_DIR", str(tmp_path / "app"))
    assert api(app, "GET", "update", owner).json()["automatic"]["on"] is True
    off = api(app, "PUT", "update", owner, {"automatic": False})
    assert off.code == 200 and off.json()["automatic"]["on"] is False
    assert api(app, "GET", "update", owner).json()["automatic"]["on"] is False
    assert api(app, "PUT", "update", owner, {"automatic": "no"}).code == 400
    from tidesight import jobs
    assert jobs.main(["-q", "--config", path, "update", "--automatic", "on"]) == 0
    assert api(app, "GET", "update", owner).json()["automatic"]["on"] is True
    monkeypatch.setattr(updates, "MANAGED_BY", "Docker")
    assert api(app, "PUT", "update", owner, {"automatic": True}).code == 409


@pytest.mark.parametrize("latest,last,expected", [
    (None, None, "idle"),
    ("0.0.1", None, "idle"),
    ("99.0.0", None, "available"),
    (None, {"from": "0.0.1", "to": __version__}, "installed"),
    ("99.0.0", {"from": "0.0.1", "to": __version__}, "available"),
    ("99.0.0", {"to": "99.0.0", "error": "no network"}, "failed"),
    ("99.0.1", {"to": "99.0.0", "error": "no network"}, "available"),  # another release: worth trying
    ("99.0.0", {"to": __version__, "error": "no network"}, "available"),  # installed by hand since
    ("99.0.0", {"from": "99.0.0", "to": __version__, "rollback": True}, "rolled_back"),
    ("99.0.1", {"from": "99.0.0", "to": __version__, "rollback": True}, "available"),
    (None, "odd", "idle"),
])
def test_where_updating_stands(cfg, latest, last, expected):
    updates._write(updates._path(cfg, updates.STATE_FILE), {"latest": latest, "last_update": last})
    assert updates.phase(cfg) == updates.state(cfg)["state"] == expected
