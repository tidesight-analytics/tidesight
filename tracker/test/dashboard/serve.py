"""Demo data and the dashboard servers for the dashboard tests (tracker/playwright.dashboard.config.mjs).

    http://127.0.0.1:8795  the dashboard without signing in (--no-auth)
    http://127.0.0.1:8796  the same data, signing in required: admin / test-pass (an admin), viewer / view-pass
    http://127.0.0.1:8797  a new installation without any user (the first-account form), in .data/setup
    http://127.0.0.1:8798  the same data as a read-only demo ([dashboard] demo = true)

8795, 8796 and 8798 share test/dashboard/.data/8795, rebuilt from tools/demo.py at every start. TIDESIGHT_TEST_PORT
changes the first port, and the data folder with it, so that several sets can run side by side; they then share one
set of demo data, made once (serve.py --build FOLDER) and copied (TIDESIGHT_TEST_DEMO=FOLDER).
"""

from __future__ import annotations

import os
import shutil
import sys
import threading

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(HERE, "..", "..", ".."))
sys.path[:0] = [os.path.join(ROOT, "server", "python"), os.path.join(ROOT, "tools")]
PORT = int(os.environ.get("TIDESIGHT_TEST_PORT") or 8795)
DATA = os.path.join(HERE, ".data", str(PORT))
SETUP = os.path.join(DATA, "setup")


def build(out: str) -> None:
    import demo

    demo.main(["--out", out, "--days", "21", "--visitors", "400", "--seed", "3", "--sites", "demo", "--no-team"])


def main() -> None:
    from devserver import serve
    from tidesight.auth import hash_password
    from tidesight.wsgi import create_app

    os.makedirs(DATA, exist_ok=True)
    for name in ("properties.json", "users.json", "update.json", "update-request.json", "cron.json", "rebuild.json", "web.db",
                 "web.db-wal", "web.db-shm"):  # what the tests change
        try:
            os.remove(os.path.join(DATA, "data", name))
        except OSError:
            pass
    made = os.environ.get("TIDESIGHT_TEST_DEMO")
    if made:
        shutil.rmtree(DATA)
        shutil.copytree(made, DATA)
    else:
        build(DATA)
    with open(os.path.join(DATA, "tidesight.toml"), encoding="utf-8") as fh:
        base = fh.read()
    with open(os.path.join(DATA, "auth.toml"), "w", encoding="utf-8") as fh:
        fh.write(base + '\n[dashboard]\nusers = { admin = "%s", viewer = "%s" }\nadmins = ["admin"]\n'
                 % (hash_password("test-pass", iterations=1000), hash_password("view-pass", iterations=1000)))
    with open(os.path.join(DATA, "demo.toml"), "w", encoding="utf-8") as fh:
        fh.write(base + "\n[dashboard]\ndemo = true\n")
    shutil.rmtree(SETUP, ignore_errors=True)  # no user, no setup code yet
    os.makedirs(SETUP)
    with open(os.path.join(SETUP, "tidesight.toml"), "w", encoding="utf-8") as fh:
        fh.write('[server]\ndata_dir = "%s"\n' % os.path.join(SETUP, "data").replace("\\", "/"))
    servers = [serve(create_app(os.path.join(DATA, "tidesight.toml"), auth=False), "127.0.0.1", PORT),
               serve(create_app(os.path.join(DATA, "auth.toml")), "127.0.0.1", PORT + 1),
               serve(create_app(os.path.join(SETUP, "tidesight.toml")), "127.0.0.1", PORT + 2),
               serve(create_app(os.path.join(DATA, "demo.toml")), "127.0.0.1", PORT + 3)]
    print("dashboard test servers on %d (open), %d (sign-in), %d (no user yet) and %d (demo)" % tuple(range(PORT, PORT + 4)), flush=True)
    threads = [threading.Thread(target=s.serve_forever, daemon=True) for s in servers]
    for t in threads:
        t.start()
    try:
        for t in threads:
            t.join()
    except KeyboardInterrupt:
        pass


if __name__ == "__main__":
    if sys.argv[1:2] == ["--build"]:
        build(os.path.abspath(sys.argv[2]))
    else:
        main()
