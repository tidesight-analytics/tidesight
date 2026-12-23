"""runtime.py: a new installation needs a recent Python, and one that is there goes on with an older one, and says so."""

import os
import re
import subprocess
import sys

import pytest

from test_team import api, team  # noqa: F401  (fixtures)
from test_users import fresh  # noqa: F401
from tidesight import runtime

REPO = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "..", ".."))
OLD = "import runpy, sys; sys.path.insert(0, %r); from tidesight import runtime; runtime.MIN = (98, 0); sys.argv = sys.argv[1:]; runpy.run_path(sys.argv[0], run_name='__main__')"


def in_python():
    if runtime.NAME != "Python":
        pytest.skip("PHP's own versions: server/php-app/tests/check.py (old_php) and wordpress/tests/check.py")


def test_the_state_of_the_runtime(monkeypatch):
    in_python()
    for here, state in (((3, 9, 2), "old"), ((3, 11, 0), "ok"), (runtime.TESTED + (4,), "ok"), ((4, 0, 0), "new")):
        monkeypatch.setattr(runtime, "now", lambda: here)
        st = runtime.state()
        assert st["state"] == state and bool(st["warning"]) == (state == "old"), st
    assert st["version"] == "4.0.0" and st["needs"] == "3.11"


def test_an_old_runtime_is_said_to_admins_and_everything_goes_on(team, monkeypatch):
    in_python()
    app, data_dir, path, owner = team
    monkeypatch.setattr(runtime, "now", lambda: runtime.MIN + (0,))
    assert api(app, "GET", "sites", owner).json()["warning"] is None
    monkeypatch.setattr(runtime, "now", lambda: (3, 9, 2))
    assert "give it Python 3.11 or later" in api(app, "GET", "sites", owner).json()["warning"]
    assert api(app, "GET", "status", owner).json()["state"]["runtime"]["state"] == "old"


def test_a_new_installation_refuses_an_old_python(tmp_path):
    def run(program, *args):
        code = OLD % os.path.join(REPO, "server", "python")
        return subprocess.run([sys.executable, "-c", code, os.path.join(REPO, program), *args], capture_output=True, text=True, timeout=60,
                              env=dict(os.environ, PATH=""))
    data = tmp_path / "data"
    refused = run("serve.py", "--data", str(data), "--port", "0")
    assert refused.returncode == 1 and "needs Python 98.0 or later" in refused.stderr and not data.exists(), refused.stderr
    web = tmp_path / "web"
    web.mkdir()
    refused = run("install.py", "--web", str(web), "--yes")
    assert refused.returncode == 1 and "needs Python 98.0 or later" in refused.stderr and not os.listdir(str(web)), refused.stderr
    (web / "tidesight.toml").write_text("[server]\n", encoding="utf-8")  # there already: a note, and it goes on
    said = run("install.py", "--web", str(web), "--yes", "--check", "--url", "http://127.0.0.1:9")
    assert "restore a backup" in said.stdout and "needs Python" not in said.stderr


def test_what_people_read_says_the_same_version():
    said = []
    for path in ("AGENTS.md", "INSTALL.md", "README.md", "serve.py", "docs/deploy-server.md", "docs/deploy-dreamhost.md", "server/node/README.md", "server/php/README.md",
                 "site/index.html", "tools/sqlite_host_test.py"):
        with open(os.path.join(REPO, *path.split("/")), encoding="utf-8") as fh:
            said += [(path, v) for v in re.findall(r"(?:Python|needs|python-)[ :]?(3\.\d+)(?:\+| or later|%2B)", fh.read())]
    assert len(said) > 9 and {v for _, v in said} == {runtime.said(runtime.MIN)}, said
