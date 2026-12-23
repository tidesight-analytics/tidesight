#!/usr/bin/env python3
"""Installs Tidesight in a website's folder, on a host with Python, Apache (FastCGI or CGI) and cron.

    cd ~/stats.example.com                      # the website's folder
    curl -L https://github.com/tidesight-analytics/tidesight/releases/latest/download/tidesight.tar.gz | tar xz
    python3 app/install.py

It asks for the website's address and whether to add the cron lines, then prints the link that creates the first
account. For scripts and agents, nothing is asked with:

    python3 app/install.py --url https://stats.example.com --cron --yes

It exits with 0 when all is in place, with 3 when only the cron lines are left to add, and with 1 when something is wrong.
What is already there is kept as it is (configuration, data, cron lines): run it again at any time, for instance once the
website's DNS or certificate is ready. --check only looks. docs/deploy-dreamhost.md describes each step by hand.
"""

from __future__ import print_function

import argparse
import glob
import json
import os
import re
import shutil
import subprocess
import sys
import time

try:
    from urllib.error import HTTPError
    from urllib.parse import urlsplit
    from urllib.request import Request, urlopen
except ImportError:
    sys.exit("Python 3 is needed: python3 app/install.py")

CODE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(CODE, "server", "python"))

from tidesight.runtime import MIN, said, warning  # noqa: E402  (any Python 3 can read it)

AGENT = {"User-Agent": "Tidesight install"}


def say(text=""):
    print(text)
    sys.stdout.flush()


def done(what):
    say("  ok    " + what)


def note(what):
    say("  note  " + what)


def stop(text):
    sys.exit("\n" + text)


def newer_python():
    """The newest Python of this account that Tidesight can use, when this one is too old."""
    found = []
    names = ["python3.%d" % n for n in range(MIN[1] + 20, MIN[1] - 1, -1)]
    places = [os.path.join(d, n) for d in os.environ.get("PATH", "").split(os.pathsep) for n in names]
    for path in places + sorted(glob.glob(os.path.expanduser("~/.pyenv/versions/3.*/bin/python3")), reverse=True):
        if os.access(path, os.X_OK):
            try:
                out = subprocess.check_output([path, "-c", "import sys, sqlite3; print('%d %d' % sys.version_info[:2])"], stderr=subprocess.STDOUT)
                version = tuple(int(x) for x in out.split())
            except (OSError, ValueError, subprocess.CalledProcessError):
                continue
            if version >= MIN:
                found.append((version, path))
    return max(found)[1] if found else None


def ask(question, default=""):
    try:
        answer = input("%s%s " % (question, " [%s]" % default if default else "")).strip()
    except EOFError:
        answer = ""
    return answer or default


def address(url):
    url = url.strip()
    if url and "://" not in url:
        url = "https://" + url
    parts = urlsplit(url)
    if parts.scheme not in ("http", "https") or not re.match(r"^[A-Za-z0-9.-]+(:\d+)?$", parts.netloc):
        stop("This is not a website's address: %r. It looks like https://stats.example.com" % url)
    return "%s://%s%s/" % (parts.scheme, parts.netloc.lower(), parts.path.rstrip("/"))


def get(url, timeout=20):
    """Status and the beginning of the body, or (0, why)."""
    try:
        with urlopen(Request(url, headers=AGENT), timeout=timeout) as r:
            return r.status, r.read(4096).decode("utf-8", "replace")
    except HTTPError as e:
        return e.code, e.read(4096).decode("utf-8", "replace")
    except Exception as e:  # DNS, TLS, refused: the reason is what the person needs
        return 0, str(getattr(e, "reason", e))


def storage(web):
    """How SQLite can be used on this host's disk: tools/sqlite_host_test.py tries it."""
    folder = os.path.join(web, "data", ".hosttest")
    try:
        out = subprocess.check_output([sys.executable, os.path.join(CODE, "tools", "sqlite_host_test.py"), "--quick", "--json", "--data-dir", folder,
                                       "--outbound-url", ""], stderr=subprocess.DEVNULL)
        advice = json.loads(out.decode("utf-8")).get("recommendation") or ""
    except (OSError, ValueError, subprocess.CalledProcessError) as e:
        note("the SQLite test did not finish (%s): the usual settings are used" % e)
        advice = ""
    finally:
        shutil.rmtree(folder, ignore_errors=True)
    mode = re.search(r'storage_mode = "(\w+)"', advice)
    journal = re.search(r'journal_mode = "(\w+)"', advice)
    return mode.group(1) if mode else "sqlite", journal.group(1) if journal else "wal"


def write(path, text, mode):
    with open(path, "w", encoding="utf-8", newline="\n") as fh:
        fh.write(text)
    os.chmod(path, mode)


def of_the_host(rules):
    """Whether an .htaccess holds only what a host's panel writes by itself, such as the choice of the PHP version."""
    lines = [line.strip() for line in rules.splitlines()]
    return all(re.match(r"(?i)</?IfModule|(AddHandler|AddType|SetHandler|suPHP_\w+|php_(value|flag|admin_\w+)|Options)\s", line) for line in lines if line and not line.startswith("#"))


def another_website(web):
    """What says that the folder serves a website already, or None."""
    for name in ("wp-config.php", "index.php", "index.html", "index.htm", "index.shtml", "default.html"):
        if os.path.exists(os.path.join(web, name)):
            return name
    path = os.path.join(web, ".htaccess")
    if os.path.exists(path):
        with open(path, encoding="utf-8", errors="replace") as fh:
            old = fh.read()
        if "tidesight" not in old.lower() and "collect.cgi" not in old and not of_the_host(old):
            return ".htaccess"
    return None


def configure(web, url):
    path = os.path.join(web, "tidesight.toml")
    data = os.path.join(web, "data")
    if not os.path.isdir(data):
        os.makedirs(data, 0o700)
    os.chmod(data, 0o700)
    if os.path.exists(path):
        done("tidesight.toml is there: kept as it is")
        return
    say("  ...   trying SQLite on this disk (a few seconds)")
    mode, journal = storage(web)
    with open(os.path.join(CODE, "config", "tidesight.example.toml"), encoding="utf-8") as fh:
        text = fh.read()
    for key, value in (("data_dir", "data"), ("public_url", url), ("storage_mode", mode), ("journal_mode", journal), ("log_file", "data/tidesight.log")):
        text, n = re.subn(r'(?m)^#?\s*%s\s*=\s*"[^"]*"' % key, lambda m, k=key, v=value: '%s = "%s"' % (k, v), text, count=1)
        if not n:
            text = text.replace("[server]\n", '[server]\n%s = "%s"\n' % (key, value), 1)
    write(path, text, 0o600)
    done("tidesight.toml written (SQLite: %s, %s)" % (mode, journal))


def entry(web, kind):
    """The file the web server runs, and the .htaccess that sends it every request."""
    server = os.path.join(CODE, "server", "python")
    name = "tidesight.fcgi" if kind == "fcgi" else "collect.cgi"
    with open(os.path.join(server, name), encoding="utf-8") as fh:
        program = fh.read()
    if os.path.basename(sys.executable) != "python3" or shutil.which("python3") != sys.executable:
        program = re.sub(r"\A#![^\n]*", lambda m: "#!" + sys.executable, program)
    target = os.path.join(web, name)
    if not os.path.exists(target):
        write(target, program, 0o755)
    with open(os.path.join(server, "web.htaccess"), encoding="utf-8") as fh:
        rules = first = fh.read()
    if kind == "cgi":
        rules = rules.replace("tidesight.fcgi", name).replace(r"tidesight\.fcgi", r"collect\.cgi") + "AddHandler cgi-script .cgi\n"
    path = os.path.join(web, ".htaccess")
    if os.path.exists(path):
        with open(path, encoding="utf-8", errors="replace") as fh:
            old = fh.read()
        if rules in old:
            return True
        if "tidesight" not in old.lower() and "collect.cgi" not in old:
            if not of_the_host(old):
                stop("The .htaccess in %s has another website's rules, and Tidesight would answer in its place. Move them away if they are not needed any "
                     "more, or install Tidesight in a folder of its own; then run this again. The file was not changed." % web)
            rules = old.rstrip() + "\n\n" + rules        # what the host's panel wrote: kept
        elif kind == "fcgi" or first not in old:
            return False                # Tidesight's, edited by hand or for CGI: kept
        else:
            rules = old.replace(first, rules)
    write(path, rules, 0o644)
    return True


def answers(url):
    status, text = get(url + "health")
    return status == 200 and '"status"' in text, status, text


def cron_lines(web):
    job = "cd %s && %s -m tidesight.jobs -q --config %s" % (os.path.join(CODE, "server", "python"), sys.executable, os.path.join(web, "tidesight.toml"))
    log = ">> %s 2>&1" % os.path.join(web, "data", "cron.log")
    return ["*/2 * * * * %s cron %s" % (job, log), "15 3 * * * %s backup --keep 14 %s" % (job, log), "45 4 * * 0 %s vacuum %s" % (job, log)]


def supported():
    return os.name == "posix"


def crontab(new=None):
    """This account's cron lines, as bytes: b"" when it has none, None when that cannot be told. Or puts $new in their place."""
    try:
        p = subprocess.Popen(["crontab", "-l" if new is None else "-"], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                             env=dict(os.environ, LC_ALL="C"))
        out, said = p.communicate(new)
    except OSError:
        return None
    if p.returncode == 0:
        return out
    # Only "no crontab for …" means that there is none: any other failure must not look like an empty table, which would be replaced.
    return b"" if new is None and re.search(b"no crontab|no such file", said.lower()) else None


def schedule(web, wanted, quiet):
    now = crontab()
    if now is not None and b"tidesight.jobs" in now and os.fsencode(os.path.join(web, "tidesight.toml")) in now:
        done("the cron lines are there")
        return True
    lines = cron_lines(web)
    if now is not None and not wanted and not quiet:
        say("\nTidesight's jobs (reports every 2 minutes, a backup every night) need these cron lines:\n")
        for line in lines:
            say("  " + line)
        wanted = ask("\nAdd them to this account's crontab? (y/n)", "y").lower().startswith("y")
    if now is None or not wanted:
        say("\nAdd these cron jobs, in your host's panel or with `crontab -e`: without them, no report is made.\n")
        for line in lines:
            say("  " + line)
        say()
        return False
    if now:
        kept = os.path.join(web, "data", "crontab-before-tidesight.txt")
        with os.fdopen(os.open(kept, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600), "wb") as fh:
            fh.write(now)
    text = now + (b"" if now.endswith(b"\n") or not now else b"\n") + os.fsencode("\n".join(lines) + "\n")
    if crontab(text) is None:
        note("crontab refused the lines: add them by hand\n  " + "\n  ".join(lines))
        return False
    done("cron lines added")
    return True


def check(web, url, install=True):
    """What the website answers. Returns whether it is Tidesight, out of reach where it should be. $install: may change FastCGI for CGI."""
    good, status, text = answers(url)
    if install and not good and status not in (0, 404) and not os.path.exists(os.path.join(web, "collect.cgi")):
        note("%shealth answered %d with FastCGI: trying CGI" % (url, status))
        path = os.path.join(web, ".htaccess")
        with open(path, "rb") as fh:
            before = fh.read()
        if entry(web, "cgi"):
            time.sleep(1)
            good, status, text = answers(url)
            if not good:                # neither: as it was, for the next try
                with open(path, "wb") as fh:
                    fh.write(before)
                os.remove(os.path.join(web, "collect.cgi"))
    if not good:
        again = "  %s %s" % (sys.executable, os.path.join(CODE, "install.py"))
        if status == 0:
            say("\n%shealth does not answer yet: %s\n" % (url, text[:200]))
            say("If the address is new, its DNS or its HTTPS certificate may not be ready. Once a browser opens it, run again:\n" + again)
        elif status >= 500:
            say("\n%shealth does not answer: the web server says %d. Its error log has the reason, or data/tidesight.log. See "
                "Troubleshooting in docs/deploy-dreamhost.md, then run again:\n%s" % (url, status, again))
        else:
            say("\n%shealth does not answer: the web server says %d. Either that address leads to another folder than %s, or the server "
                "does not obey the .htaccess in it (AllowOverride All). Then run again:\n%s" % (url, status, web, again))
        return False
    done("%shealth answers" % url)
    for name in ("tidesight.toml", "data/.htaccess", "app/install.py"):
        if get(url + name)[0] == 200:
            stop("STOP: %s%s can be downloaded, so Tidesight's data could be too. The .htaccess of %s is not obeyed: ask your host to allow it "
                 "(AllowOverride All), or see docs/deploy-dreamhost.md." % (url, name, web))
    done("its files cannot be downloaded")
    return True


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--url", help="the website's address: https://stats.example.com")
    ap.add_argument("--web", help="the website's folder (default: the one app/ is in)")
    ap.add_argument("--cron", action="store_true", help="add the cron lines without asking")
    ap.add_argument("--yes", action="store_true", help="ask nothing")
    ap.add_argument("--check", action="store_true", help="only look whether the website answers")
    a = ap.parse_args(argv)
    web = os.path.abspath(a.web or os.path.dirname(CODE))
    toml = os.path.join(web, "tidesight.toml")
    if sys.version_info[:2] < MIN:
        other = newer_python()
        if other:
            say("Python %d.%d is too old: going on with %s" % (sys.version_info[:2] + (other,)))
            os.execv(other, [other, os.path.abspath(__file__)] + sys.argv[1:])
        if not os.path.exists(toml):
            stop("Tidesight needs Python %s or later; this is %d.%d. Your host's panel or support may offer a newer one, or install one with pyenv." % ((said(MIN),) + sys.version_info[:2]))
        note(warning())
    if not supported():
        stop("This installs Tidesight on a web host (Linux, macOS, BSD). To try it on this computer: python tools/demo.py --out demo-data (README.md).")
    if not os.path.isdir(web):
        stop("No such folder: " + web)
    url = a.url or ""
    if not url and os.path.exists(toml):
        with open(toml, encoding="utf-8") as fh:
            m = re.search(r'(?m)^\s*public_url\s*=\s*"([^"]+)"', fh.read())
        url = m.group(1) if m else ""
    if not url:
        guess = os.path.basename(web)
        guess = "https://" + guess if re.match(r"^[a-z0-9-]+(\.[a-z0-9-]+)+$", guess) else ""
        url = guess if a.yes else ask("The address of this website?", guess)
        if not url:
            stop("Which address leads to %s? Say it with --url https://stats.example.com" % web)
    url = address(url)
    say("Tidesight in %s, at %s\n" % (web, url))
    if a.check:
        sys.exit(0 if check(web, url, install=False) else 1)
    if web == CODE or not os.access(web, os.W_OK):
        stop("Unpack Tidesight in the website's folder (it makes app/ there), then run app/install.py.")
    if not os.path.exists(toml):
        other = another_website(web)
        if other:
            stop("This folder already holds another website (%s in %s). Install Tidesight in an empty folder, best a subdomain of its own. If the "
                 "file is only the page your host puts in a new folder, delete it and run this again. Nothing was changed." % (other, web))
    configure(web, url)
    entry(web, "fcgi")
    if not os.path.exists(os.path.join(web, "robots.txt")):
        write(os.path.join(web, "robots.txt"), "User-agent: *\nDisallow: /\n", 0o644)
    os.chmod(CODE, 0o700)
    done("the web server's files are in place")
    scheduled = schedule(web, a.cron, a.yes)
    ready = check(web, url)
    say("" if ready else "\nThen, once it answers:")
    subprocess.call([sys.executable, "-m", "tidesight.jobs", "--config", toml, "setup-link"], cwd=os.path.join(CODE, "server", "python"))
    if ready and scheduled:
        say("\nTidesight is installed. In the dashboard, add your website: it gives the line to put on its pages.")
    elif ready:
        say("\nTidesight answers. One thing is left: the cron lines above. Then add your website in the dashboard: it gives the line to put on its pages.")
    sys.exit((0 if scheduled else 3) if ready else 1)


if __name__ == "__main__":
    main()
