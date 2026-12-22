"""install.py: from an unpacked release to a website that answers, in a folder served as Apache would."""

import importlib.util
import os
import sys
import threading

import pytest

REPO = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "..", ".."))


@pytest.fixture()
def site(tmp_path, monkeypatch):
    """A web folder with app/ in it, its website, and an account's crontab."""
    from devserver import QuietHandler, ThreadingWSGIServer
    from tidesight.wsgi import create_app
    from wsgiref.simple_server import make_server

    spec = importlib.util.spec_from_file_location("tidesight_install", os.path.join(REPO, "install.py"))
    install = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(install)
    web = tmp_path / "stats.example.com"
    web.mkdir()
    cron = {"text": "0 1 * * * /home/me/own-job\n"}
    apps = {}

    def answer(environ, start_response):
        path = environ["PATH_INFO"]
        if not (web / "tidesight.fcgi").exists() or not (web / ".htaccess").exists():
            start_response("404 Not Found", [("Content-Type", "text/plain")])
            return [b"nothing here"]
        if cron.get("open") and (web / path.lstrip("/")).is_file():
            start_response("200 OK", [("Content-Type", "text/plain")])
            return [(web / path.lstrip("/")).read_bytes()]
        if "app" not in apps:
            apps["app"] = create_app(str(web / "tidesight.toml"))
        return apps["app"](environ, start_response)

    server = make_server("127.0.0.1", 0, answer, ThreadingWSGIServer, QuietHandler)
    threading.Thread(target=server.serve_forever, daemon=True).start()

    def crontab(new=None):
        if new is not None:
            cron["text"] = new
        return cron["text"]

    monkeypatch.setattr(install, "supported", lambda: True)
    monkeypatch.setattr(install, "crontab", crontab)
    monkeypatch.setattr(install.os, "chmod", lambda path, mode: None if path == install.CODE else os.lstat(path))
    monkeypatch.setattr(install, "storage", lambda web: ("sqlite", "delete"))
    monkeypatch.setattr(install, "ask", lambda *a: pytest.fail("asked: %s" % (a,)))

    def run(*args):
        with pytest.raises(SystemExit) as end:
            install.main(["--web", str(web), *args])
        return end.value.code

    yield run, web, cron, "http://127.0.0.1:%d" % server.server_port
    server.shutdown()


def test_an_agent_installs_it_in_one_command(site, capfd):
    run, web, cron, url = site
    assert run("--url", url, "--cron", "--yes") == 0
    out = capfd.readouterr().out
    assert "health answers" in out and "cannot be downloaded" in out and "/dashboard/#setup=" in out
    toml = (web / "tidesight.toml").read_text(encoding="utf-8")
    assert 'public_url = "%s/"' % url in toml and 'data_dir = "data"' in toml and 'journal_mode = "delete"' in toml
    assert cron["text"].startswith("0 1 * * * /home/me/own-job\n") and cron["text"].count("tidesight.jobs") == 3
    from tidesight.config import load
    cfg = load(str(web / "tidesight.toml"))
    assert os.path.normpath(cfg.data_dir) == str(web / "data") and cfg.server["journal_mode"] == "delete"

    # Again: nothing that is there changes, and the address is known.
    (web / "tidesight.toml").write_text(toml + "\n# mine\n", encoding="utf-8")
    before = cron["text"]
    assert run("--yes", "--cron") == 0
    assert (web / "tidesight.toml").read_text(encoding="utf-8").endswith("# mine\n") and cron["text"] == before


def test_without_leave_cron_lines_are_shown_not_added(site, capfd):
    run, web, cron, url = site
    assert run("--url", url, "--yes") == 1
    assert "tidesight.jobs" not in cron["text"]
    assert "*/2 * * * *" in capfd.readouterr().out


def test_it_stops_when_the_folder_belongs_to_another_website(site):
    run, web, cron, url = site
    (web / ".htaccess").write_text("# BEGIN WordPress\n", encoding="utf-8")
    assert "belongs to another website" in run("--url", url, "--yes", "--cron")
    assert (web / ".htaccess").read_text(encoding="utf-8") == "# BEGIN WordPress\n"


def test_it_says_when_files_can_be_downloaded(site):
    run, web, cron, url = site
    cron["open"] = True
    assert "can be downloaded" in run("--url", url, "--yes", "--cron")


def test_an_address_that_does_not_answer_yet(site, capfd):
    run, web, cron, url = site
    assert run("--url", "http://127.0.0.1:9", "--yes", "--cron") == 1
    out = capfd.readouterr().out
    assert "does not answer yet" in out and "--check" in out and "#setup=" in out


@pytest.mark.parametrize("given, url", [("stats.example.com", "https://stats.example.com/"), ("HTTP://Example.com/stats/", "http://example.com/stats/")])
def test_addresses(given, url):
    spec = importlib.util.spec_from_file_location("tidesight_install", os.path.join(REPO, "install.py"))
    install = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(install)
    assert install.address(given) == url
    with pytest.raises(SystemExit):
        install.address("ftp://example.com")
