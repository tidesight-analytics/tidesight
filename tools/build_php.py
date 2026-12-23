#!/usr/bin/env python3
"""Builds Tidesight's PHP edition: the whole of Tidesight for a website with PHP and no Python.

    python tools/build_php.py [--out _php]

Writes _php/tidesight-php/ (what to upload) and _php/tidesight-php.zip, to unpack in the website's folder. Nothing in it is maintained by hand twice: the
analysis, the API and the web app are translated from server/python (tools/py2php), the collector is server/php, the
dashboard and the tracker are the ones every installation has, and server/php-app holds what is PHP's own.
tools/build_wordpress.py puts the same engine() in the WordPress plugin.
"""
from __future__ import annotations

import argparse
import os
import re
import shutil
import subprocess
import sys
import time
import zipfile

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.dirname(HERE)
sys.path.insert(0, os.path.join(HERE, "py2php"))
import py2php  # noqa: E402

README = """Tidesight {version}, PHP edition
{line}

1. Upload everything in this folder to a folder of your website (stats.example.com, or example.com/stats).
2. Open that address in your browser.
3. Type the setup code, which is in the file setup-code.txt of the folder data-… that has just appeared there (your host's
   file manager shows it), and choose a name and a password.

The dashboard then gives the tag to put on your pages. There is no database to create and no cron job to add.

It needs PHP {php} or later with SQLite, which nearly every host offers, and Apache or LiteSpeed. It does not install on an older PHP. For nginx, updates and moving
the data elsewhere: https://github.com/tidesight-analytics/tidesight/blob/main/docs/install-php.md
"""


def version() -> str:
    with open(os.path.join(REPO, "server", "python", "tidesight", "__init__.py"), encoding="utf-8") as fh:
        return re.search(r'__version__ = "([^"]+)"', fh.read()).group(1)  # type: ignore[union-attr]


def php_min() -> str:
    """The oldest PHP that runs Tidesight (server/php/requires.php). What people read must give the same number."""
    def read(path: str) -> str:
        with open(os.path.join(REPO, *path.split("/")), encoding="utf-8") as fh:
            return fh.read()
    least = re.search(r"PHP_MIN = '([\d.]+)'", read("server/php/requires.php")).group(1)  # type: ignore[union-attr]
    for path in ("AGENTS.md", "INSTALL.md", "README.md", "docs/connectors.md", "docs/install-php.md", "docs/wordpress.md", "docs/roadmap.md", "server/php/README.md",
                 "server/php/tidesight.php", "site/index.html", "tools/py2php/README.md", "tools/py2php/py2php.py", "wordpress/readme.txt", "wordpress/tidesight.php"):
        for said in re.findall(r"PHP:? \(?(\d+\.\d+)(?:\+| or later|\n)", read(path)):
            if said != least:
                raise SystemExit("%s says PHP %s, and server/php/requires.php %s" % (path, said, least))
    return least


def when() -> tuple:
    try:
        at = int(subprocess.run(["git", "log", "-1", "--format=%ct"], cwd=REPO, capture_output=True, text=True, check=True).stdout)
    except (OSError, ValueError, subprocess.CalledProcessError):  # not a git checkout
        at = int(os.path.getmtime(os.path.join(REPO, "server", "python", "tidesight", "__init__.py")))
    return time.gmtime(at)[:6]


def copy(src: str, dst: str, *ignore: str) -> None:
    os.makedirs(os.path.dirname(dst), exist_ok=True)
    if os.path.isdir(src):
        shutil.copytree(src, dst, ignore=shutil.ignore_patterns(*ignore))
    else:
        shutil.copyfile(src, dst)


def engine(out: str) -> None:
    """Everything that runs, in one folder: the translated code, the connector, the dashboard and the tracker."""
    php_min()
    py2php.build(os.path.join(out, "engine"))
    copy(os.path.join(REPO, "server", "php-app", "Engine.php"), os.path.join(out, "Engine.php"))
    for name in ("tidesight.php", "requires.php"):
        copy(os.path.join(REPO, "server", "php", name), os.path.join(out, "collector", name))
    copy(os.path.join(REPO, "server", "php", "src"), os.path.join(out, "collector", "src"))
    copy(os.path.join(REPO, "dashboard"), os.path.join(out, "dashboard"), "node_modules", "package*.json", "*.mjs", ".*")
    copy(os.path.join(REPO, "tracker", "build"), os.path.join(out, "tracker", "build"))
    copy(os.path.join(REPO, "LICENSE"), os.path.join(out, "LICENSE"))


def pack(folder: str, path: str, inside: str = "") -> None:
    """A zip of what is in the folder (under the name `inside`), with the same bytes for the same commit: names in order, one
    date for all, the commit's. The date must change with the version: PHP's opcode cache keeps running the old file when a
    new one has the same date."""
    date = when()
    if os.path.exists(path):
        os.remove(path)
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED, compresslevel=9) as z:
        for root, dirs, files in os.walk(folder):
            dirs.sort()
            for name in sorted(files):
                full = os.path.join(root, name)
                info = zipfile.ZipInfo(inside + os.path.relpath(full, folder).replace(os.sep, "/"), date)
                info.compress_type = zipfile.ZIP_DEFLATED
                info.external_attr = 0o644 << 16
                with open(full, "rb") as fh:
                    z.writestr(info, fh.read())


def build(out: str) -> str:
    folder = os.path.join(out, "tidesight-php")
    if os.path.isdir(folder):
        shutil.rmtree(folder)
    os.makedirs(folder)
    engine(os.path.join(folder, "tidesight"))
    app = os.path.join(REPO, "server", "php-app")
    for name in ("front.php", "trial.php"):
        copy(os.path.join(app, name), os.path.join(folder, "tidesight", name))
    for src, dst in (("index.php", "index.php"), ("htaccess.txt", ".htaccess"), ("user.ini", ".user.ini")):
        copy(os.path.join(app, src), os.path.join(folder, dst))
        copy(os.path.join(app, src), os.path.join(folder, "tidesight", "site", src))  # as made: an update tells an edited one
    v = version()
    with open(os.path.join(folder, "README.txt"), "w", encoding="utf-8", newline="\n") as fh:
        fh.write(README.format(version=v, php=php_min(), line="=" * len("Tidesight %s, PHP edition" % v)))
    path = os.path.join(out, "tidesight-php.zip")
    pack(folder, path)
    return path


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--out", default=os.path.join(REPO, "_php"))
    args = ap.parse_args()
    path = build(args.out)
    print("%s (%.1f MB)" % (path, os.path.getsize(path) / 1e6))
    return 0


if __name__ == "__main__":
    sys.exit(main())
