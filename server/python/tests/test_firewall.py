"""API requests as the dashboard sends them past a firewall: wrapped, in base64 (wsgi.unwrap(); docs/api.md)."""

from __future__ import annotations

import base64
import json
import os

import pytest

from conftest import call
from test_enrich import world  # noqa: F401  (fixture)
from test_history import ready  # noqa: F401  (fixture)
from test_history import plausible_zip
from test_team import api, team  # noqa: F401  (fixture)
from test_users import WRITE, fresh  # noqa: F401  (fixture)
from tidesight import history
from tidesight.auth import hash_password
from tidesight.wsgi import MAX_WRAPPED, create_app

FORM = "application/x-www-form-urlencoded"


def pack(text):
    return base64.urlsafe_b64encode(text.encode()).decode().rstrip("=")


def wrapped(app, method, question, cookie="", body=None, root="/dashboard/api/", headers=None, outer=None):
    form = b"" if method == "GET" else b"b=" + (pack(json.dumps(body)) if body is not None else "").encode()
    h = dict({"X-Tidesight": "1"} if method == "GET" else dict(WRITE, **{"Content-Type": FORM}), **({"Cookie": cookie} if cookie else {}))
    h.update(headers or {})
    return call(app, outer or ("GET" if method == "GET" else "POST"), root, headers=h, body=form,
                query="r=" + pack(question) + ("&m=" + method if method != "GET" else ""))


def status(res):
    assert res.code == 200  # always: some servers put a page of their own over any other
    return int(res.headers["x-tidesight-status"])


def test_a_wrapped_request_is_the_request_inside(team):  # noqa: F811
    app, data_dir, path, owner = team
    made = wrapped(app, "POST", "properties", owner, {"id": "shop", "name": "Bob's <shop>; union select é", "domains": ["shop.example"]})
    assert status(made) == 201
    assert status(wrapped(app, "PUT", "property?site=shop", owner, {"timezone": "Europe/Paris"})) == 200
    direct = api(app, "GET", "property", owner, query="site=shop")
    inside = wrapped(app, "GET", "property?site=shop", owner)
    assert status(inside) == 200 and inside.json() == direct.json()
    assert direct.json()["timezone"] == "Europe/Paris" and direct.json()["name"] == "Bob's <shop>; union select é"
    login = wrapped(app, "POST", "login", body={"user": "owner", "password": "owner password"})
    assert status(login) == 200 and login.headers["set-cookie"].startswith("ts_login=")
    assert "Path=/dashboard/;" in login.headers["set-cookie"]
    assert status(wrapped(app, "POST", "logout", login.headers["set-cookie"].split(";")[0])) == 200


def test_wrapping_gives_no_right(team):  # noqa: F811
    app, data_dir, path, owner = team
    assert status(wrapped(app, "POST", "properties", owner, {"id": "shop", "domains": ["shop.example"]})) == 201
    delete = "property?site=shop"
    assert status(wrapped(app, "DELETE", delete)) == 401  # nobody
    assert status(wrapped(app, "DELETE", delete, owner, headers={"Origin": "https://evil.example"})) == 403
    assert status(wrapped(app, "DELETE", delete, owner, headers={"Sec-Fetch-Site": "cross-site"})) == 403
    assert status(wrapped(app, "DELETE", delete, owner, headers={"X-Tidesight": ""})) == 403  # what a form of another site can send
    assert wrapped(app, "DELETE", delete, owner, outer="GET").json()["id"] == "shop"  # a link: it reads, whatever it says
    assert api(app, "GET", "property", owner, query="site=shop").code == 200


@pytest.mark.parametrize("question,method,code", [
    ("", "GET", 404), ("../../collect", "GET", 404), ("me/", "GET", 404), ("nothing_like_it", "GET", 404), ("me", "TRACE", 405),
])
def test_unknown_requests(team, question, method, code):  # noqa: F811
    app, data_dir, path, owner = team
    assert status(wrapped(app, method, question, owner)) == code


def test_unreadable_requests(team):  # noqa: F811
    app, data_dir, path, owner = team
    head = dict(WRITE, Cookie=owner, **{"Content-Type": FORM})
    ask = lambda query, body=b"", **h: status(call(app, "POST", "/dashboard/api/", headers=dict(head, **h), body=body, query=query))  # noqa: E731
    assert ask("r=%25%25") == 400 and ask("r=a") == 400 and ask("r=_w") == 400  # not base64, and not text
    assert ask("r=" + pack("property?site=x"), b"b=%7B%7D") == 400
    assert ask("r=" + pack("property?site=x"), b"b=" + b"%" * MAX_WRAPPED) == 413  # refused before it is read
    assert ask("r=" + pack("property?site=x"), b"b=" + pack("not JSON").encode()) == 400
    assert call(app, "GET", "/dashboard/api/", headers=head).code == 404  # nothing wrapped


def part(data, mark="----x7"):
    return ("--%s\r\nContent-Disposition: form-data; name=\"f\"; filename=\"a.zip\"\r\nContent-Type: application/zip\r\n\r\n" % mark).encode() \
        + data + ("\r\n--%s--\r\n" % mark).encode()


def test_a_wrapped_file(ready):  # noqa: F811
    cfg = ready
    for table in (cfg.dashboard, cfg.raw.setdefault("dashboard", {})):
        table["users"] = {"admin": hash_password("pw", iterations=1000)}
    app = create_app(config=cfg)
    head = {"Authorization": "Basic " + base64.b64encode(b"admin:pw").decode(), "X-Tidesight": "1", "Origin": "https://127.0.0.1",
            "Content-Type": "multipart/form-data; boundary=----x7"}
    up = lambda body, **h: call(app, "POST", "/dashboard/api/", body, dict(head, **h), query="r=" + pack("history_upload?site=example") + "&m=POST")  # noqa: E731
    data = plausible_zip()
    res = up(part(data))
    assert status(res) == 201 and res.json()["jobs"][0]["status"] == "queued"
    folder = history.uploads_dir(cfg.data_dir)
    with open(os.path.join(folder, os.listdir(folder)[0]), "rb") as fh:
        assert fh.read() == data  # to the byte
    assert status(up(b"no part")) == 400 and status(up(part(b"not a zip"))) == 400
    assert status(up(part(data), **{"Content-Type": "multipart/form-data"})) == 400


def test_a_public_page_stays_read_only(make_harness):
    cfg = make_harness().cfg
    site = next(iter(cfg.sites.values()))
    site.settings["public"] = True
    app, root = create_app(config=cfg), "/share/%s/api/" % site.id
    assert status(wrapped(app, "GET", "sites", root=root)) in (200, 503)  # 503: no visit was ever counted
    assert status(wrapped(app, "GET", "property?site=open", root=root)) in (403, 404)
    assert status(wrapped(app, "PUT", "property?site=open", root=root, body={"public": False})) == 405
