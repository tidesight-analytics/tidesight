#!/usr/bin/env python3
"""Builds Tidesight's WordPress plugin.

    python tools/build_wordpress.py [--out _wordpress] [--org]

Writes _wordpress/tidesight/ (the plugin's folder) and _wordpress/tidesight-wordpress.zip (Plugins > Add New > Upload).
Everything that is Tidesight comes from this repository as it is, through build_php.engine(): the analysis, API and web app
translated from server/python, the collector of server/php, the dashboard and the tracker. wordpress/ holds what only
WordPress needs. --org: the copy for wordpress.org, which updates plugins itself (no Updates.php, no Update URI).
"""
from __future__ import annotations

import argparse
import os
import shutil
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.dirname(HERE)
sys.path.insert(0, HERE)
import build_php  # noqa: E402

SOURCE = os.path.join(REPO, "wordpress")


def edit(path: str, change) -> None:  # type: ignore[no-untyped-def]
    with open(path, encoding="utf-8", newline="") as fh:
        text = fh.read()
    with open(path, "w", encoding="utf-8", newline="\n") as fh:
        fh.write(change(text))


def once(text: str, old: str, new: str) -> str:
    if text.count(old) != 1:
        raise SystemExit("build_wordpress.py: expected %r once, found it %d times" % (old, text.count(old)))
    return text.replace(old, new)


def frame(page: str) -> str:
    """The dashboard's page as it is inside wp-admin: WordPress's way to the API before its scripts, a few styles after its own."""
    page = once(page, '<link rel="stylesheet" href="app.css">', '<link rel="stylesheet" href="app.css">\n  <link rel="stylesheet" href="../assets/frame.css">')
    return once(page, '<script type="module" src="js/main.js"></script>',
                '<script src="../assets/api.js"></script>\n  <script src="../assets/frame.js"></script>\n  <script type="module" src="js/main.js"></script>')


def build(out: str, org: bool = False) -> str:
    folder = os.path.join(out, "tidesight")
    if os.path.isdir(folder):
        shutil.rmtree(folder)
    shutil.copytree(SOURCE, folder, ignore=shutil.ignore_patterns("tests", "*.md"))
    build_php.engine(folder)
    version = build_php.version()
    main = os.path.join(folder, "tidesight.php")
    edit(main, lambda s: once(s, " * Version: 0.0.0\n", " * Version: %s\n" % version))
    edit(os.path.join(folder, "readme.txt"), lambda s: once(s, "Stable tag: 0.0.0\n", "Stable tag: %s\n" % version))
    if org:
        os.remove(os.path.join(folder, "includes", "Updates.php"))
        os.remove(os.path.join(folder, "collector", "src", ".htaccess"))  # no hidden files there; its files print nothing by themselves
    else:
        edit(main, lambda s: once(s, " * Text Domain: tidesight\n", " * Text Domain: tidesight\n * Update URI: https://github.com/tidesight-analytics/tidesight\n"))
    with open(os.path.join(folder, "dashboard", "index.html"), encoding="utf-8") as fh:
        page = frame(fh.read())
    with open(os.path.join(folder, "dashboard", "wordpress.html"), "w", encoding="utf-8", newline="\n") as fh:
        fh.write(page)
    path = os.path.join(out, "tidesight-wordpress.zip" if not org else "tidesight-wordpress-org.zip")
    build_php.pack(folder, path, "tidesight/")
    return path


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--out", default=os.path.join(REPO, "_wordpress"))
    ap.add_argument("--org", action="store_true", help="the copy for wordpress.org")
    args = ap.parse_args()
    path = build(args.out, args.org)
    print("%s (%.1f MB)" % (path, os.path.getsize(path) / 1e6))
    return 0


if __name__ == "__main__":
    sys.exit(main())
