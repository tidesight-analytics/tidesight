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

    install = loaded()
    web = tmp_path / "stats.example.com"
    web.mkdir()
    cron = {"text": b"0 1 * * * /home/me/r\xe9pertoire/own-job\n"}  # in Latin-1, as some hosts still are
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
    monkeypatch.setattr(install, "MIN", install.sys.version_info[:2])  # the tests run on older ones too (runtime.py)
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
    own = b"0 1 * * * /home/me/r\xe9pertoire/own-job\n"
    assert cron["text"].startswith(own) and cron["text"].count(b"tidesight.jobs") == 3
    assert (web / "data" / "crontab-before-tidesight.txt").read_bytes() == own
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
    assert run("--url", url, "--yes") == 3  # all but that
    assert b"tidesight.jobs" not in cron["text"]
    assert "*/2 * * * *" in capfd.readouterr().out


@pytest.mark.parametrize("name, text", [(".htaccess", "# BEGIN WordPress\nRewriteEngine On\n"), ("index.html", "<h1>Mine</h1>"), ("wp-config.php", "<?php")])
def test_it_stops_when_the_folder_belongs_to_another_website(site, name, text):
    run, web, cron, url = site
    (web / name).write_text(text, encoding="utf-8")
    assert "already holds another website (%s in " % name in run("--url", url, "--yes", "--cron")
    assert (web / name).read_text(encoding="utf-8") == text and os.listdir(str(web)) == [name]


def test_the_host_s_own_lines_stay(site):
    run, web, cron, url = site
    php = "# php -- BEGIN cPanel-generated handler, do not edit\n<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php83 .php\n</IfModule>\n"
    (web / ".htaccess").write_text(php, encoding="utf-8")
    assert run("--url", url, "--yes", "--cron") == 0
    rules = (web / ".htaccess").read_text(encoding="utf-8")
    assert rules.startswith(php) and "tidesight.fcgi" in rules
    install = loaded()
    assert install.entry(str(web), "fcgi") and (web / ".htaccess").read_text(encoding="utf-8") == rules
    assert install.entry(str(web), "cgi")
    cgi = (web / ".htaccess").read_text(encoding="utf-8")
    assert cgi.startswith(php) and "collect.cgi" in cgi and "tidesight.fcgi" not in cgi


def test_rules_of_another_website_are_never_added_to(site):
    run, web, cron, url = site
    assert run("--url", url, "--yes", "--cron") == 0
    text = "# BEGIN WordPress\nRewriteEngine On\nRewriteRule . /index.php [L]\n"
    (web / ".htaccess").write_text(text, encoding="utf-8")
    assert "another website's rules" in run("--url", url, "--yes", "--cron")
    assert (web / ".htaccess").read_text(encoding="utf-8") == text


def test_it_says_when_files_can_be_downloaded(site):
    run, web, cron, url = site
    cron["open"] = True
    assert "can be downloaded" in run("--url", url, "--yes", "--cron")


def test_an_address_that_does_not_answer_yet(site, capfd):
    run, web, cron, url = site
    assert run("--url", "http://127.0.0.1:9", "--yes", "--cron") == 1
    out = capfd.readouterr().out
    assert "does not answer yet" in out and "install.py" in out and "#setup=" in out


def loaded():
    spec = importlib.util.spec_from_file_location("tidesight_install", os.path.join(REPO, "install.py"))
    install = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(install)
    return install


@pytest.mark.parametrize("code, out, err, table", [
    (0, b"0 1 * * * x\n", b"", b"0 1 * * * x\n"),
    (1, b"", b"no crontab for me\n", b""),
    (1, b"", b"crontab: cannot open /var/spool/cron/me: Input/output error\n", None),  # not "no lines": they are there
    (1, b"", b"You (me) are not allowed to use this program (crontab)\n", None),
])
def test_a_cron_table_that_cannot_be_read_is_not_an_empty_one(monkeypatch, code, out, err, table):
    install = loaded()

    class Program:
        returncode = code

        def __init__(self, args, **kw):
            assert args == ["crontab", "-l"]

        def communicate(self, new):
            return out, err

    monkeypatch.setattr(install.subprocess, "Popen", Program)
    assert install.crontab() == table


def test_checking_changes_nothing_and_a_failed_cgi_is_undone(site, monkeypatch, capfd):
    run, web, cron, url = site
    assert run("--url", url, "--cron", "--yes") == 0
    rules = (web / ".htaccess").read_bytes()
    good = [False]
    from tidesight.wsgi import App
    real = App.__call__

    def broken(self, environ, start_response):
        if good[0]:
            return real(self, environ, start_response)
        start_response("503 Service Unavailable", [("Content-Type", "text/plain")])
        return [b"busy"]

    monkeypatch.setattr(App, "__call__", broken)
    assert run("--check") == 1
    assert (web / ".htaccess").read_bytes() == rules and not (web / "collect.cgi").exists()
    assert run("--yes", "--cron") == 1  # CGI is tried, and does not answer either
    assert "trying CGI" in capfd.readouterr().out
    assert (web / ".htaccess").read_bytes() == rules and not (web / "collect.cgi").exists()
    good[0] = True
    assert run("--check") == 0


@pytest.mark.parametrize("given, url", [("stats.example.com", "https://stats.example.com/"), ("HTTP://Example.com/stats/", "http://example.com/stats/")])
def test_addresses(given, url):
    install = loaded()
    assert install.address(given) == url
    with pytest.raises(SystemExit):
        install.address("ftp://example.com")
