"""The Python that runs Tidesight: which versions it is made for, and what it says when it finds itself on another.

A new installation needs MIN: install.py and serve.py refuse an older Python. One that is there already never stops
because the server's Python changed. On an older one it goes on, and every page of the dashboard says so to the admins (the
tests run on RUNS too, for that). A newer one than TESTED is taken as it comes, as Python's own packaging advises: nobody
can know what a version to come will break, and most break nothing. The Status page mentions it.

A release needs the oldest Python that is still supported that day (https://devguide.python.org/versions/): 3.11 until
2027-10, then 3.12. updates.py reads MIN in a release before it installs it. install.py reads this file with whatever
Python it was given: nothing here that an old one cannot read.

The PHP edition and the WordPress plugin have PHP's versions here (tools/py2php/native/runtime.php, which takes them from
server/php/requires.php).
"""

import sys

NAME = "Python"
RUNS = (3, 9)
MIN = (3, 11)
TESTED = (3, 15)


def now():
    """The version that runs: (3, 13, 1)."""
    return tuple(sys.version_info[:3])


def said(version):
    return ".".join(str(n) for n in version)


def warning():
    """What the owner should know, and do, when an installation finds itself on an older version than MIN."""
    return ("This server runs Tidesight with Python %s, older than this version is made for. Tidesight goes on, but give it Python %s or "
            "later. If something stopped working when the server's Python changed, go back to the one it had, or restore a backup from before."
            % (said(now()[:2]), said(MIN)))


def state():
    """What the dashboard and `jobs.py status` say. `state` is "ok", "old" (older than MIN: `warning` says what to do) or
    "new" (newer than any version this Tidesight was tested with)."""
    here = now()
    name = "old" if here[:2] < MIN else "new" if here[:2] > TESTED else "ok"
    return {"state": name, "name": NAME, "version": said(here), "needs": said(MIN), "tested": said(TESTED),
            "warning": warning() if name == "old" else None}
