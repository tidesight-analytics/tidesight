"""serve.py: Tidesight as one program, with its jobs."""

import json
import os
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.request

REPO = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "..", ".."))


def get(url, headers=None, data=None):
    try:
        with urllib.request.urlopen(urllib.request.Request(url, headers=headers or {}, data=data), timeout=10) as r:
            return r.status, r.read()
    except urllib.error.HTTPError as e:
        return e.code, e.read()


def test_one_command_receives_visits_and_makes_reports(tmp_path):
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        port = s.getsockname()[1]
    data = tmp_path / "data"
    data.mkdir()
    (data / "tidesight.toml").write_text('[server]\ndata_dir = "."\npublic_url = "https://old.example.com/"\nrate_limit_key = "x-forwarded-for"\n'
                                         'rate_limit_proxies = ["127.0.0.0/8"]\n\n[enrich]\ngeo_refresh_days = 0\n\n[sites.shop]\norigins = ["https://shop.example.com"]\n', encoding="utf-8")
    env = dict(os.environ, PYTHONUNBUFFERED="1")
    p = subprocess.Popen([sys.executable, os.path.join(REPO, "serve.py"), "--data", str(data), "--port", str(port), "--url", "https://stats.example.com"],
                         stdout=subprocess.PIPE, stderr=subprocess.STDOUT, env=env)
    base = "http://127.0.0.1:%d" % port
    try:
        for _ in range(100):
            try:
                assert get(base + "/health")[0] == 200
                break
            except OSError:
                assert p.poll() is None, p.stdout.read().decode()
                time.sleep(0.2)
        body = {"v": 1, "site": "shop", "events": [{"t": "pageview", "id": "e1", "ts": int(time.time() * 1000), "pid": "p1", "url": "https://shop.example.com/"}]}
        status, _ = get(base + "/collect", {"Origin": "https://shop.example.com", "Content-Type": "text/plain", "X-Forwarded-For": "203.0.113.9"}, json.dumps(body).encode())
        assert status in (200, 204)
        assert urllib.request.urlopen(base + "/", timeout=10).geturl() == base + "/dashboard/"
        assert (data / "setup-code.txt").exists()
        assert get(base + "/tidesight.toml")[0] == 404
        for _ in range(150):  # the first round of jobs makes the reports' database
            if (data / "derived.db").exists() and (data / "web-check.json").exists():
                break
            time.sleep(0.2)
        assert (data / "derived.db").exists()
        assert "own server" in json.loads((data / "web-check.json").read_text(encoding="utf-8"))["skipped"]
        (tmp_path / "other").mkdir()
        (tmp_path / "other" / "tidesight.toml").write_text('[server]\ndata_dir = "."\n', encoding="utf-8")  # there already: an older Python is taken too
        other = subprocess.run([sys.executable, os.path.join(REPO, "serve.py"), "--data", str(tmp_path / "other"), "--port", str(port)],
                               capture_output=True, text=True, timeout=60)
        assert other.returncode == 1 and "Port %d is in use" % port in other.stderr, other.stderr
        assert 'public_url = "https://stats.example.com/"' in (data / "tidesight.toml").read_text(encoding="utf-8")
    finally:
        p.terminate()
        out = p.communicate(timeout=30)[0].decode()
    assert "#setup=" in out
    assert os.name != "posix" or p.returncode == 0, out


def test_an_update_tries_it_first(tmp_path):
    run = subprocess.run([sys.executable, os.path.join(REPO, "serve.py"), "--check"], capture_output=True, text=True, timeout=60, cwd=str(tmp_path),
                         env=dict(os.environ, TMP=str(tmp_path), TMPDIR=str(tmp_path), http_proxy="http://127.0.0.1:9"))
    assert run.returncode == 0 and not os.listdir(str(tmp_path)), run.stderr


def test_a_failed_job_does_not_end_the_others(tmp_path, monkeypatch):
    import importlib.util
    spec = importlib.util.spec_from_file_location("tidesight_serve", os.path.join(REPO, "serve.py"))
    serve = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(serve)
    jobs = serve.Jobs("tidesight.toml", str(tmp_path))
    ran, works = [], {"backup": False, "cron": True, "vacuum": True}

    def job(*args):
        ran.append(args[0])
        if works[args[0]] is None:
            raise OSError("no space left on device")
        return works[args[0]]

    rounds = []

    def wait(seconds):
        rounds.append(seconds)
        if len(rounds) == 3:
            jobs.stopping.set()

    monkeypatch.setattr(jobs, "job", job)
    monkeypatch.setattr(jobs.stopping, "wait", wait)
    jobs.run()
    # The backup failed: it is not marked as done, and waits an hour before the next try.
    assert ran == ["cron", "backup", "vacuum", "cron", "cron"]
    assert (tmp_path / ".last-vacuum").exists() and not (tmp_path / ".last-backup").exists()

    jobs.stopping.clear()
    jobs.failed.clear()
    rounds.clear()
    ran.clear()
    works.update(backup=True, cron=None)  # the disk is full while cron runs
    jobs.run()
    assert ran == ["cron", "backup", "cron", "cron"] and (tmp_path / ".last-backup").exists()


def test_the_link_without_an_address(tmp_path, capsys):
    from tidesight import jobs
    path = tmp_path / "tidesight.toml"
    path.write_text('[server]\ndata_dir = "."\n', encoding="utf-8")
    jobs.main(["--config", str(path), "setup-link", "--url", "http://localhost:8940/"])
    assert "  http://localhost:8940/dashboard/#setup=" in capsys.readouterr().out


def test_a_new_address_is_written_whole(tmp_path):
    import importlib.util
    spec = importlib.util.spec_from_file_location("tidesight_serve", os.path.join(REPO, "serve.py"))
    serve = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(serve)
    path = serve.prepare(str(tmp_path), "https://one.example/")
    with open(path, encoding="utf-8") as fh:
        first = fh.read()
    assert serve.prepare(str(tmp_path), "https://two.example/") == path
    with open(path, encoding="utf-8") as fh:
        assert fh.read() == first.replace("https://one.example/", "https://two.example/")
    assert os.listdir(str(tmp_path)) == ["tidesight.toml"]
