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
        assert get(base + "/dashboard/")[0] == 200
        assert get(base + "/tidesight.toml")[0] == 404
        for _ in range(150):  # the first round of jobs makes the reports' database
            if (data / "derived.db").exists():
                break
            time.sleep(0.2)
        assert (data / "derived.db").exists()
        assert 'public_url = "https://stats.example.com/"' in (data / "tidesight.toml").read_text(encoding="utf-8")
    finally:
        p.terminate()
        out = p.communicate(timeout=30)[0].decode()
    assert "#setup=" in out
    assert os.name != "posix" or p.returncode == 0, out
