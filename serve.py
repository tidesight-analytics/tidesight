#!/usr/bin/env python3
"""Runs Tidesight by itself, on a server of your own or in a container: the collector, the dashboard and the jobs, in one
command and without anything to install but Python 3.11 or later.

    python3 serve.py --data ~/tidesight-data --url https://stats.example.com

It listens on 127.0.0.1:8080 (--host, --port): put the HTTPS server you already have in front of it (Caddy, nginx, a
Cloudflare tunnel…), passing the visitor's address in X-Forwarded-For, as they do. The first start writes tidesight.toml in
the data folder and prints the link that creates the first account. The jobs that cron would run (reports every two
minutes, a backup every night, a clean-up every week) run from here. docs/deploy-server.md has the service file and the
proxy's lines.
"""

from __future__ import annotations

import argparse
import errno
import gc
import logging
import os
import re
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import threading
import time
import urllib.error
import urllib.request
from socketserver import ThreadingMixIn
from typing import Any, Dict, List, Optional
from wsgiref.simple_server import WSGIRequestHandler, WSGIServer, make_server

CODE = os.path.dirname(os.path.abspath(__file__))
SERVER = os.path.join(CODE, "server", "python")
sys.path.insert(0, SERVER)

from tidesight import runtime  # noqa: E402  (any Python 3 can read it)
if sys.version_info[:2] < runtime.RUNS:  # too old to read the rest
    sys.exit("Tidesight needs Python %s or later; this is %s." % (runtime.said(runtime.MIN), runtime.said(runtime.now())))
from tidesight.fcgi import CodeWatch  # noqa: E402
from tidesight.wsgi import create_app  # noqa: E402

log = logging.getLogger("tidesight.serve")
THREADS = 64            # requests answered at the same time; the others wait their turn
JOBS_EVERY = 120
# Whose X-Forwarded-For is believed: a proxy on this machine or on its private network, such as a container's.
PROXIES = ["127.0.0.0/8", "::1/128", "10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16", "fc00::/7"]


class Server(ThreadingMixIn, WSGIServer):
    daemon_threads = True
    allow_reuse_address = os.name != "nt"  # Windows would let two servers have the same port
    request_queue_size = 128
    places = threading.BoundedSemaphore(THREADS)

    def process_request(self, request: Any, client_address: Any) -> None:
        self.places.acquire()
        super().process_request(request, client_address)

    def process_request_thread(self, request: Any, client_address: Any) -> None:
        try:
            super().process_request_thread(request, client_address)
        finally:
            self.places.release()

    def handle_error(self, request: Any, client_address: Any) -> None:
        if not isinstance(sys.exc_info()[1], (ConnectionError, socket.timeout)):  # the browser went away: not worth a word
            log.exception("a request failed")


class Server6(Server):
    address_family = socket.AF_INET6


class Handler(WSGIRequestHandler):
    timeout = 30  # a client that says nothing for so long does not keep a place

    def get_environ(self) -> Any:
        for name in [n for n in self.headers if "_" in n]:  # X_Real_IP would pass for X-Real-IP
            del self.headers[name]
        return super().get_environ()

    def address_string(self) -> str:
        return str(self.client_address[0])

    def log_message(self, format: str, *args: Any) -> None:  # noqa: A002
        log.debug(format, *args)


def prepare(data: str, url: str) -> str:
    """The configuration, written at the first start."""
    path = os.path.join(data, "tidesight.toml")
    if not os.path.isdir(data):
        os.makedirs(data, 0o700)
    if os.path.exists(path):
        if url:
            with open(path, encoding="utf-8") as fh:
                old = fh.read()
            new = re.sub(r'(?m)^public_url\s*=.*$', lambda m: 'public_url = "%s"' % url, old, count=1)
            if new != old:
                with open(path + ".tmp", "w", encoding="utf-8") as fh:  # cut short, the file would point to an empty installation
                    fh.write(new)
                os.chmod(path + ".tmp", 0o600)
                os.replace(path + ".tmp", path)
        return path
    lines = ["# Tidesight's configuration. People and properties are added in the dashboard.",
             "# All the settings: https://github.com/tidesight-analytics/tidesight/blob/main/docs/configuration.md", "", "[server]",
             'data_dir = "."', 'public_url = "%s"' % url if url else '# public_url = "https://stats.example.com/"',
             'rate_limit_key = "x-forwarded-for"', "rate_limit_proxies = [%s]" % ", ".join('"%s"' % p for p in PROXIES), ""]
    with open(path, "w", encoding="utf-8", newline="\n") as fh:
        fh.write("\n".join(lines))
    os.chmod(path, 0o600)
    return path


class Jobs(threading.Thread):
    """What cron would run, each in a process of its own."""

    def __init__(self, config: str, data: str) -> None:
        super().__init__(daemon=True)
        self.config, self.data = config, data
        self.stopping = threading.Event()
        self.child: Optional[subprocess.Popen[bytes]] = None
        self.failed: Dict[str, float] = {}  # when a nightly job last failed: tried again an hour later

    def job(self, *args: str) -> bool:
        code = 1
        try:
            self.child = subprocess.Popen([sys.executable, "-m", "tidesight.jobs", "-q", "--config", self.config, *args], cwd=SERVER, stdout=subprocess.DEVNULL)
            code = self.child.wait()
            if code and not self.stopping.is_set():
                log.warning("the job %s ended with %d", args[0], code)
        except OSError as exc:
            log.warning("the job %s could not start: %s", args[0], exc)
        return code == 0

    def nightly(self, days: float, *args: str) -> None:
        """Once every so many days, in the night, also after a restart."""
        mark = os.path.join(self.data, ".last-" + args[0])
        try:
            age = time.time() - os.path.getmtime(mark)
        except OSError:
            age = 1e9
        if age < (days - 0.5) * 86400 or (time.localtime().tm_hour != 3 and age < (days + 1) * 86400):
            return
        if time.time() - self.failed.get(args[0], 0) < 3600:
            return
        self.failed[args[0]] = time.time()
        if self.job(*args):
            with open(mark, "w"):
                pass
            del self.failed[args[0]]

    def run(self) -> None:
        while not self.stopping.is_set():
            started = time.time()
            for job in (lambda: self.job("cron"), lambda: self.nightly(1, "backup", "--keep", "14"), lambda: self.nightly(7, "vacuum")):
                try:
                    if not self.stopping.is_set():
                        job()
                except Exception:  # a full disk, for one: the jobs go on when there is room again
                    log.exception("the jobs met an error")
            self.stopping.wait(max(5.0, JOBS_EVERY - (time.time() - started)))

    def stop(self, update: bool = False) -> None:
        self.stopping.set()
        if update:  # the job may be the one that installed the new code: it looks whether this server answers with it
            return
        if self.child and self.child.poll() is None:
            self.child.terminate()
        self.join(10)


def check() -> int:
    """An update runs this in the new code before it takes the place of the old (updates.py): 0 when it serves here,
    75 when this machine let it try nothing (no temporary folder, no free port, no answer in a minute)."""
    try:
        data = tempfile.mkdtemp(prefix="tidesight-check-")
    except OSError as exc:
        print(exc)
        return 75
    try:
        app = create_app(prepare(data, ""))
        try:
            server = make_server("127.0.0.1", 0, app, Server, Handler)
        except OSError as exc:
            print(exc)
            return 75
        threading.Thread(target=server.serve_forever, daemon=True).start()
        direct = urllib.request.build_opener(urllib.request.ProxyHandler({}))  # whatever http_proxy says
        try:
            with direct.open("http://127.0.0.1:%d/health" % server.server_port, timeout=60) as res:
                res.read()
        except (socket.timeout, urllib.error.URLError) as exc:
            if not isinstance(getattr(exc, "reason", exc), socket.timeout):
                raise
            print("no answer in a minute")
            return 75
        server.shutdown()
        server.server_close()
    finally:
        for _ in range(20):
            shutil.rmtree(data, ignore_errors=True)
            if not os.path.exists(data):
                break
            time.sleep(0.1)  # Windows deletes no open file: the database is closed when the thread that answered is forgotten
            gc.collect()
    return 0


def main(argv: Optional[List[str]] = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--data", default=os.environ.get("TIDESIGHT_DATA") or os.path.expanduser("~/tidesight-data"), help="the data folder (default: ~/tidesight-data)")
    ap.add_argument("--url", default=os.environ.get("TIDESIGHT_URL", ""), help="the address people use: https://stats.example.com")
    ap.add_argument("--host", default=os.environ.get("TIDESIGHT_HOST", "127.0.0.1"))
    ap.add_argument("--port", type=int, default=int(os.environ.get("TIDESIGHT_PORT", "8080")))
    ap.add_argument("--check", action="store_true", help="answer one request with an empty data folder on a free port, and stop: an update tries itself so")
    a = ap.parse_args(argv)
    if a.check:
        return check()
    talk = logging.StreamHandler()
    talk.setFormatter(logging.Formatter("%(asctime)s %(levelname)s %(message)s"))
    log.addHandler(talk)
    log.setLevel(logging.INFO)
    log.propagate = False  # Tidesight's own messages have their handler
    if a.url and not re.fullmatch(r"https?://[A-Za-z0-9.-]+(:\d+)?(/[^\s\"\\]*)?", a.url):
        ap.error("--url is the whole address, such as https://stats.example.com")
    if CODE == os.path.abspath(a.data) or os.path.abspath(a.data).startswith(CODE + os.sep):
        ap.error("the data folder must be outside Tidesight's own (updates replace that one)")
    if sys.version_info[:2] < runtime.MIN:
        if not os.path.exists(os.path.join(a.data, "tidesight.toml")):
            sys.exit("Tidesight needs Python %s or later; this is %s." % (runtime.said(runtime.MIN), runtime.said(runtime.now())))
        log.warning(runtime.warning())
    config = prepare(os.path.abspath(a.data), a.url.rstrip("/") + "/" if a.url else "")
    host = "127.0.0.1" if a.host in ("0.0.0.0", "") else "::1" if a.host == "::" else a.host
    os.environ["TIDESIGHT_SERVES_ITSELF"] = "http://%s:%d" % ("[%s]" % host if ":" in host else host, a.port)  # for the jobs (webcheck.py)
    try:
        server = make_server(a.host, a.port, create_app(config), Server6 if ":" in a.host else Server, Handler)
    except OSError as exc:
        taken = exc.errno == errno.EADDRINUSE or getattr(exc, "winerror", 0) in (10013, 10048)
        sys.exit("Port %d is in use, or not allowed: choose another with --port." % a.port if taken
                 else "Tidesight cannot listen on %s, port %d: %s" % (a.host, a.port, exc.strerror or exc))
    jobs = Jobs(config, os.path.abspath(a.data))
    jobs.start()
    here = "http://%s:%d/" % ("localhost" if a.host in ("0.0.0.0", "::", "127.0.0.1") else "[%s]" % a.host if ":" in a.host else a.host, a.port)
    log.info("Tidesight listens on %sdashboard/", here)
    subprocess.call([sys.executable, "-m", "tidesight.jobs", "--config", config, "setup-link", "--url", here], cwd=SERVER, stderr=subprocess.DEVNULL)

    again = threading.Event()

    def watch() -> None:  # an update replaced the code: start again with it
        code = CodeWatch([os.path.abspath(__file__)])
        while not jobs.stopping.wait(5):
            if code.changed(0):
                again.set()
                server.shutdown()
                return

    threading.Thread(target=watch, daemon=True).start()
    signal.signal(signal.SIGTERM, lambda *_: threading.Thread(target=server.shutdown).start())
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    server.server_close()
    jobs.stop(again.is_set())
    if again.is_set():
        log.info("new code: starting again")
        os.execv(sys.executable, [sys.executable, os.path.abspath(__file__)] + (sys.argv[1:] if argv is None else argv))
    return 0


if __name__ == "__main__":
    sys.exit(main())
