"""Tests for signed single-use SSO handoff (POST /dashboard/sso)."""

import base64
import hashlib
import hmac
import io
import json
import time
from urllib.parse import urlencode

from tidesight.wsgi import create_app


def _sign(secret: str, claims: dict) -> str:
    payload = base64.urlsafe_b64encode(json.dumps(claims, separators=(",", ":")).encode("utf-8")).decode("ascii").rstrip("=")
    sig = base64.urlsafe_b64encode(
        hmac.new(secret.encode("utf-8"), payload.encode("ascii"), hashlib.sha256).digest()
    ).decode("ascii").rstrip("=")
    return f"{payload}.{sig}"


def _call(app, method: str, path: str, body: bytes = b"", ctype: str = "", headers: dict = None, scheme: str = "https"):
    env = {
        "REQUEST_METHOD": method,
        "PATH_INFO": path,
        "QUERY_STRING": "",
        "SERVER_NAME": "stats.example.com",
        "SERVER_PORT": "443",
        "HTTP_HOST": "stats.example.com",
        "REMOTE_ADDR": "203.0.113.10",
        "wsgi.url_scheme": scheme,
        "wsgi.input": io.BytesIO(body),
        "wsgi.errors": io.StringIO(),
        "CONTENT_LENGTH": str(len(body)),
        "CONTENT_TYPE": ctype,
    }
    for k, v in (headers or {}).items():
        env["HTTP_" + k.upper().replace("-", "_")] = v
    got = {}
    out = b"".join(app(env, lambda status, hdrs, exc_info=None: got.update(status=status, headers=hdrs)))
    return int(got["status"].split()[0]), dict(got["headers"]), out


def _make_cfg(tmp_path, sso_secret: str = "test-sso-secret-32-chars-minimum!!"):
    data = tmp_path / "data"
    data.mkdir()
    cfg = tmp_path / "tidesight.toml"
    cfg.write_text(
        f'[server]\ndata_dir = "{data.as_posix()}"\npublic_url = "https://stats.example.com/alsace/"\n'
        f'[dashboard]\nsso_secret = "{sso_secret}"\n',
        encoding="utf-8",
    )
    return str(cfg)


def test_sso_disabled_returns_404(tmp_path):
    app = create_app(_make_cfg(tmp_path, sso_secret=""))
    code, _, _ = _call(app, "POST", "/dashboard/sso", urlencode({"t": "a.b"}).encode(), "application/x-www-form-urlencoded")
    assert code == 404


def test_sso_happy_path_single_use_and_session(tmp_path):
    secret = "super-secret-shared-key-for-sso-test"
    app = create_app(_make_cfg(tmp_path, sso_secret=secret))
    tok = _sign(secret, {"u": "admin@example.com", "r": "admin", "exp": int(time.time()) + 60, "jti": "nonce-12345678"})

    # 1. Valid POST provisions user, sets HttpOnly SameSite=Strict cookie and redirects via meta-refresh
    code, hdrs, body = _call(app, "POST", "/dashboard/sso", urlencode({"t": tok}).encode(), "application/x-www-form-urlencoded",
                             headers={"X-Forwarded-Proto": "https"})
    assert code == 200
    assert "Set-Cookie" in hdrs
    cookie_hdr = hdrs["Set-Cookie"]
    assert "ts_login=" in cookie_hdr
    assert "HttpOnly" in cookie_hdr
    assert "SameSite=Strict" in cookie_hdr
    assert "Secure" in cookie_hdr
    assert b'http-equiv="refresh"' in body

    # 2. The cookie authenticates /dashboard/api/me as admin
    cookie_val = cookie_hdr.split(";", 1)[0]
    code2, _, body2 = _call(app, "GET", "/dashboard/api/me", headers={"Cookie": cookie_val, "Sec-Fetch-Site": "same-origin"})
    assert code2 == 200
    me = json.loads(body2)
    assert me["user"] == "admin@example.com"
    assert me["admin"] is True

    # 3. Replaying the exact same token is rejected (single-use)
    code3, _, _ = _call(app, "POST", "/dashboard/sso", urlencode({"t": tok}).encode(), "application/x-www-form-urlencoded")
    assert code3 == 401


def test_sso_signs_in_someone_invited_in_the_dashboard(tmp_path):
    from tidesight import users
    from tidesight.webdb import WebDB
    secret = "test-sso-secret-32-chars-minimum!!"
    app = create_app(_make_cfg(tmp_path, secret))
    data = str(tmp_path / "data")
    users.update(data, lambda t: t.update({"alice": {"hash": None, "role": "viewer", "created_at": 5, "created_by": "owner"}}))
    token, _expires = WebDB(data).create_link("alice", "invite", "owner", 24)

    def sso(jti, role="viewer"):
        claims = {"u": "alice", "r": role, "exp": time.time() + 60, "jti": jti}
        return _call(app, "POST", "/dashboard/sso", urlencode({"t": _sign(secret, claims)}).encode(),
                     "application/x-www-form-urlencoded")

    code, headers, _ = sso("n" * 16)
    assert code == 200 and headers["Set-Cookie"].startswith("ts_login=")
    entry = users.records(data)["alice"]
    assert entry["hash"] and entry["role"] == "viewer" and entry["created_at"] == 5 and entry["created_by"] == "owner"
    assert WebDB(data).link(token) is None  # the invitation would let anyone who has it choose her password
    # Again, with another role: the same account, the same password.
    assert sso("m" * 16, "admin")[0] == 200
    again = users.records(data)["alice"]
    assert again["role"] == "admin" and again["hash"] == entry["hash"]


def test_sso_rejects_bad_sig_expired_and_http(tmp_path):
    secret = "super-secret-shared-key-for-sso-test"
    app = create_app(_make_cfg(tmp_path, sso_secret=secret))
    good_tok = _sign(secret, {"u": "a@example.com", "r": "viewer", "exp": int(time.time()) + 60, "jti": "nonce-aaaaaaaa"})
    bad_sig = _sign("wrong-secret", {"u": "a@example.com", "r": "viewer", "exp": int(time.time()) + 60, "jti": "nonce-bbbbbbbb"})
    expired = _sign(secret, {"u": "a@example.com", "r": "viewer", "exp": int(time.time()) - 5, "jti": "nonce-cccccccc"})
    too_long = _sign(secret, {"u": "a@example.com", "r": "viewer", "exp": int(time.time()) + 600, "jti": "nonce-dddddddd"})

    assert _call(app, "GET", "/dashboard/sso")[0] == 405
    assert _call(app, "POST", "/dashboard/sso", urlencode({"t": good_tok}).encode(), "application/x-www-form-urlencoded", scheme="http")[0] == 403
    assert _call(app, "POST", "/dashboard/sso", urlencode({"t": bad_sig}).encode(), "application/x-www-form-urlencoded")[0] == 401
    assert _call(app, "POST", "/dashboard/sso", urlencode({"t": expired}).encode(), "application/x-www-form-urlencoded")[0] == 401
    assert _call(app, "POST", "/dashboard/sso", urlencode({"t": too_long}).encode(), "application/x-www-form-urlencoded")[0] == 401


def test_sso_secret_never_leaks_to_resolved_config(tmp_path):
    from tidesight.config import load
    secret = "super-secret-shared-key-for-sso-test"
    cfg = load(_make_cfg(tmp_path, sso_secret=secret))
    assert secret not in json.dumps(cfg.resolved())


def test_sso_omitted_in_existing_config_is_inert(tmp_path):
    data = tmp_path / "data"
    data.mkdir()
    cfg = tmp_path / "tidesight.toml"
    cfg.write_text(f'[server]\ndata_dir = "{data.as_posix()}"\n', encoding="utf-8")
    app = create_app(str(cfg))
    assert _call(app, "POST", "/dashboard/sso", urlencode({"t": "a.b"}).encode(), "application/x-www-form-urlencoded")[0] == 404


def test_sso_next_opens_a_dashboard_route_only(tmp_path):
    secret = "super-secret-shared-key-for-sso-test"
    app = create_app(_make_cfg(tmp_path, sso_secret=secret))

    def land(nxt, jti):
        tok = _sign(secret, {"u": "a@example.com", "r": "viewer", "exp": int(time.time()) + 60, "jti": jti})
        code, _, body = _call(app, "POST", "/dashboard/sso", urlencode({"t": tok, "next": nxt}).encode(),
                              "application/x-www-form-urlencoded", headers={"X-Forwarded-Proto": "https"})
        assert code == 200
        return body.decode()

    assert 'url=/dashboard/#/overview?site=example-site&amp;period=7d"' in land("#/overview?site=example-site&period=7d", "nonce-next0001")
    for i, bad in enumerate(("https://evil.example/", "//evil.example", "/elsewhere", '#/x"><script>', "javascript:alert(1)")):
        assert 'url=/dashboard/"' in land(bad, "nonce-bad%04d" % i)
