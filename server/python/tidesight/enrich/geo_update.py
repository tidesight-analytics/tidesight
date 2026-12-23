"""Download and refresh the offline geolocation databases.

Meant to run from cron through the jobs CLI. Each helper downloads a
database, checks that it opens as a valid MaxMind DB, then atomically
replaces the previous copy: the file is written to a temporary name in the
destination folder and moved into place with ``os.replace``. Readers never
see a partial file, and a failed download leaves the old database in place.
A download that runs out of time (``until``), or whose process is stopped,
goes on from where it was at the next call: hosts stop scripts after a while,
and these files are large.

- **MaxMind GeoLite2 / GeoIP2** need an account ID and a license key (free
  for GeoLite2).
- **ip-location-db** (https://github.com/sapics/ip-location-db) needs no key.
  It republishes GeoLite2 City under MaxMind's GeoLite licence (CC BY-SA 4.0
  and the GeoLite EULA: credit MaxMind, keep the data up to date, drop old
  copies within 30 days of a newer release), and publishes its own
  ``user-country`` database (public domain), built from the networks'
  geofeeds and routing data. Each file is checked against the project's
  published SHA-256.
- **DB-IP Lite** needs no key. Its data is licensed CC BY 4.0, so pages that
  show it must credit DB-IP ("IP Geolocation by DB-IP", https://db-ip.com).

Standard library only (``urllib``); system proxy settings are honoured.
"""

from __future__ import annotations

import base64
import datetime
import functools
import gzip
import hashlib
import json
import os
import posixpath
import re
import tarfile
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from typing import IO, Any, Callable, Dict, List, Optional, Sequence, Tuple, Union

from . import mmdb

__all__ = ["GeoUpdateError", "Paused", "clean", "download_dbip", "download_maxmind", "download_mirror"]

USER_AGENT = "tidesight-geo-update"
TIMEOUT_SECONDS = 60  # per connection attempt and per read, not for the whole download
CHUNK_SIZE = 1024 * 1024
MAX_DATABASE_SIZE = 2 * 1024 ** 3  # refuse anything larger once decompressed

MAXMIND_BASE_URL = "https://download.maxmind.com"
DBIP_BASE_URL = "https://download.db-ip.com/free"
DBIP_KINDS = ("city", "country", "asn")
MIRROR_BASE_URL = "https://github.com/sapics/ip-location-db/releases/download"
MIRROR_FILES = ("geolite2-city-ipv4", "geolite2-city-ipv6", "user-country")
_SHA256 = re.compile(r"^[0-9a-fA-F]{64}$")

_EDITION = re.compile(r"^[A-Za-z0-9][A-Za-z0-9_-]*$")
_MONTH = re.compile(r"^\d{4}-(0[1-9]|1[0-2])$")
# A few lookups exercise the search tree and data section of a new file.
_PROBE_ADDRESSES = ("1.1.1.1", "8.8.8.8", "81.2.69.160", "2001:4860:4860::8888", "2a01:cb00::1")

_MAXMIND_HINTS = {
    401: "check the MaxMind account ID and license key",
    403: "this account may not download this edition",
    404: "unknown edition",
    429: "MaxMind's daily download limit was reached; try again later",
}
_DBIP_HINTS = {429: "DB-IP is rate limiting downloads; try again later"}


class GeoUpdateError(RuntimeError):
    """One or more databases could not be downloaded or verified.

    Each database is attempted even when another fails; ``updated`` lists
    the files that were replaced successfully.
    """

    def __init__(self, message: str, updated: Optional[Sequence[str]] = None) -> None:
        super().__init__(message)
        self.updated: List[str] = list(updated or [])


class Paused(Exception):
    """The time allowed is over. What was downloaded is kept: the next call goes on from there."""


def download_maxmind(
    dest_dir: str,
    account_id: str,
    license_key: str,
    editions: Sequence[str] = ("GeoLite2-City", "GeoLite2-ASN"),
    base_url: str = MAXMIND_BASE_URL,
    until: Optional[float] = None,
) -> List[str]:
    """Download MaxMind editions into *dest_dir* as ``<edition>.mmdb``.

    Fetches ``{base_url}/geoip/databases/{edition}/download?suffix=tar.gz``
    with HTTP Basic auth and extracts the ``.mmdb`` from the archive. The
    credentials go to *base_url* only, never to the pre-signed storage URL
    MaxMind redirects to. Returns the paths that were replaced.
    """
    account, key = str(account_id).strip(), str(license_key).strip()
    if not account or not key:
        raise ValueError("MaxMind downloads need an account ID and a license key")
    names = _check_names(editions, _EDITION, "edition")
    base = _check_base_url(base_url)
    token = base64.b64encode(f"{account}:{key}".encode("utf-8")).decode("ascii")
    os.makedirs(dest_dir, exist_ok=True)
    updated: List[str] = []
    failures: List[Tuple[str, BaseException]] = []
    for edition in names:
        url = f"{base}/geoip/databases/{edition}/download?suffix=tar.gz"
        dest = os.path.join(dest_dir, f"{edition}.mmdb")
        try:
            _fetch(url, dest, functools.partial(_extract_mmdb, f"{edition}.mmdb"), until, f"Basic {token}")
        except Paused:
            raise
        except Exception as exc:  # report every edition, then raise once
            failures.append((f"{edition}: {_describe(exc, _MAXMIND_HINTS)}", exc))
        else:
            updated.append(dest)
    _raise_failures("MaxMind", failures, updated)
    return updated


def download_dbip(
    dest_dir: str,
    kinds: Sequence[str] = ("city", "asn"),
    month: Optional[str] = None,
    base_url: str = DBIP_BASE_URL,
    until: Optional[float] = None,
) -> List[str]:
    """Download DB-IP Lite databases into *dest_dir* as ``dbip-<kind>-lite.mmdb``.

    Fetches ``{base_url}/dbip-{kind}-lite-{YYYY-MM}.mmdb.gz`` for the current
    UTC month, or the previous month while the current one is not published
    yet (HTTP 404). An explicit *month* ("YYYY-MM") is fetched as is, without
    fallback. *kinds* are among "city", "country" and "asn". Returns the
    paths that were replaced.
    """
    names = [kind.lower() for kind in _check_names(kinds, None, "kind")]
    unknown = [kind for kind in names if kind not in DBIP_KINDS]
    if unknown:
        raise ValueError(f"unknown DB-IP kind(s) {unknown}; expected some of {DBIP_KINDS}")
    if month is not None and not _MONTH.match(month):
        raise ValueError(f"month must look like 2026-10, not {month!r}")
    months = [month] if month is not None else _recent_months(_utc_today())
    base = _check_base_url(base_url)
    os.makedirs(dest_dir, exist_ok=True)
    updated: List[str] = []
    failures: List[Tuple[str, BaseException]] = []
    for kind in names:
        dest = os.path.join(dest_dir, f"dbip-{kind}-lite.mmdb")
        urls = [f"{base}/dbip-{kind}-lite-{release}.mmdb.gz" for release in months]
        try:
            _fetch(urls, dest, _gunzip, until)
        except Paused:
            raise
        except Exception as exc:  # report every kind, then raise once
            failures.append((f"dbip-{kind}-lite: {_describe(exc, _DBIP_HINTS)}", exc))
        else:
            updated.append(dest)
    _raise_failures("DB-IP", failures, updated)
    return updated


def download_mirror(
    dest_dir: str,
    names: Sequence[str] = MIRROR_FILES,
    base_url: str = MIRROR_BASE_URL,
    until: Optional[float] = None,
) -> List[str]:
    """Download ip-location-db databases into *dest_dir* as ``<name>.mmdb``.

    Fetches ``{base_url}/latest/{name}.mmdb`` and its checksum
    ``{base_url}/checksum/{name}.mmdb.sha256``; a file that does not match is
    not installed. *names* are among :data:`MIRROR_FILES`. Returns the paths
    that were replaced.
    """
    files = [name.lower() for name in _check_names(names, None, "file")]
    unknown = [name for name in files if name not in MIRROR_FILES]
    if unknown:
        raise ValueError(f"unknown ip-location-db file(s) {unknown}; expected some of {MIRROR_FILES}")
    base = _check_base_url(base_url)
    os.makedirs(dest_dir, exist_ok=True)
    updated: List[str] = []
    failures: List[Tuple[str, BaseException]] = []
    for name in files:
        dest = os.path.join(dest_dir, f"{name}.mmdb")
        try:
            with _open_url(f"{base}/checksum/{name}.mmdb.sha256") as response:
                expected = response.read(1024).decode("ascii", "replace").split()
            if not expected or not _SHA256.match(expected[0]):
                raise GeoUpdateError("the published checksum is not a SHA-256")
            _fetch(f"{base}/latest/{name}.mmdb", dest, functools.partial(_copy_checked, expected[0].lower()), until)
        except Paused:
            raise
        except Exception as exc:  # report every file, then raise once
            failures.append((f"{name}: {_describe(exc, {})}", exc))
        else:
            updated.append(dest)
    _raise_failures("ip-location-db", failures, updated)
    return updated


def _fetch(
    urls: Union[str, Sequence[str]],
    dest: str,
    unpack: Callable[[IO[bytes], IO[bytes]], None],
    until: Optional[float],
    authorization: Optional[str] = None,
) -> None:
    """Download a URL (or the first published of several), and put what *unpack* makes of it in *dest*."""
    path = _partial(dest)
    try:
        _download(urls, path, until, authorization)
        with open(path, "rb") as source:
            _install(dest, functools.partial(unpack, source))
    except Paused:
        raise
    except BaseException:
        _forget(path)
        raise
    _forget(path)


def _partial(dest: str) -> str:
    return os.path.join(os.path.dirname(os.path.abspath(dest)), f".{os.path.basename(dest)}.download")


def _forget(path: str) -> None:
    _remove(path)
    _remove(path + ".json")


def _download(urls: Union[str, Sequence[str]], path: str, until: Optional[float], authorization: Optional[str]) -> None:
    """Download to *path*, after what an earlier call left there if the server still has that very file (its ETag or
    date, asked with If-Range). ``Paused`` once ``time.monotonic()`` passes *until*."""
    left = _read_note(path + ".json")
    known = [urls] if isinstance(urls, str) else list(urls)
    have = os.path.getsize(path) if left.get("url") in known and left.get("tag") and os.path.exists(path) else 0
    if have and have == left.get("size"):
        return  # it is all there: the call was stopped while unpacking it
    headers = {"Range": f"bytes={have}-", "If-Range": str(left["tag"])} if have else {}
    if have:
        url, answer = str(left["url"]), _open_url(str(left["url"]), authorization, headers)
    elif isinstance(urls, str):
        url, answer = urls, _open_url(urls, authorization)
    else:
        url, answer = _open_first_published(urls)
    with answer as response:
        whole = getattr(response, "whole", False)  # it is on this computer already: nothing to wait for (PHP's answers)
        mode = "ab"
        if response.status != 206 or not str(response.headers.get("Content-Range")).startswith(f"bytes {have}-"):
            have, mode = 0, "wb"
        length = str(response.headers.get("Content-Length") or "")
        size = have + int(length) if length.isdigit() else None
        tag = response.headers.get("ETag") or ""
        if not tag.startswith('"'):  # a weak one does not say that the bytes are the same
            tag = response.headers.get("Last-Modified") or ""
        with open(path + ".json", "w", encoding="utf-8") as fh:
            json.dump({"url": url, "tag": tag, "size": size}, fh)
        with open(path, mode) as out:
            while True:
                chunk = response.read(CHUNK_SIZE)
                if not chunk:
                    break
                have += len(chunk)
                if have > MAX_DATABASE_SIZE:
                    raise GeoUpdateError(f"the database is larger than {MAX_DATABASE_SIZE} bytes")
                out.write(chunk)
                if until is not None and not whole and time.monotonic() > until and have != size:
                    raise Paused(os.path.basename(path))
    if size is not None and have != size:
        raise GeoUpdateError("the download was cut short")


def _read_note(path: str) -> Dict[str, Any]:
    try:
        with open(path, encoding="utf-8") as fh:
            note = json.load(fh)
        return note if isinstance(note, dict) else {}
    except (OSError, ValueError):
        return {}


def clean(dest_dir: str, older_than: float = 3 * 86400) -> None:
    """Remove what calls that were stopped left behind: files half unpacked for more than an hour, and downloads that
    nothing went on with for *older_than* seconds."""
    now = time.time()
    for name in os.listdir(dest_dir):
        limit = 3600 if name.endswith(".part") else older_than if name.endswith((".download", ".download.json")) else None
        path = os.path.join(dest_dir, name)
        try:
            if name.startswith(".") and limit is not None and now - os.path.getmtime(path) > limit:
                os.remove(path)
        except OSError:
            pass


class _Hashing:
    """A file being written, with the SHA-256 of what went into it."""

    def __init__(self, out: IO[bytes]) -> None:
        self.out = out
        self.digest = hashlib.sha256()

    def write(self, chunk: bytes) -> None:
        self.digest.update(chunk)
        self.out.write(chunk)


def _copy_checked(sha256: str, source: IO[bytes], out: IO[bytes]) -> None:
    """Copy *source* to *out*; raise unless its SHA-256 is *sha256*."""
    hashing = _Hashing(out)
    _copy_stream(source, hashing)  # type: ignore[arg-type]
    if hashing.digest.hexdigest() != sha256:
        raise GeoUpdateError("the download does not match its published SHA-256 (try again later)")


def _open_url(url: str, authorization: Optional[str] = None, headers: Optional[Dict[str, str]] = None) -> Any:
    """GET *url*; HTTP errors raise urllib.error.HTTPError."""
    request = urllib.request.Request(url, headers={"User-Agent": USER_AGENT, **(headers or {})})
    if authorization:
        # Unredirected headers are not copied to the request a redirect makes.
        request.add_unredirected_header("Authorization", authorization)
    return urllib.request.urlopen(request, timeout=TIMEOUT_SECONDS)


def _open_first_published(urls: Sequence[str]) -> Tuple[str, Any]:
    """Open the first URL that is not a 404: (the URL, its answer)."""
    for url in urls:
        try:
            return url, _open_url(url)
        except urllib.error.HTTPError as exc:
            exc.close()
            if exc.code != 404:
                raise
    tried = ", ".join(posixpath.basename(urllib.parse.urlsplit(url).path) for url in urls)
    raise GeoUpdateError(f"not published (HTTP 404 for {tried})")


def _install(dest: str, write: Callable[[IO[bytes]], None]) -> None:
    """Write a new database with *write*, verify it, then move it over *dest*."""
    directory = os.path.dirname(os.path.abspath(dest))
    prefix = f".{os.path.basename(dest)}."
    handle, temp_path = tempfile.mkstemp(prefix=prefix, suffix=".part", dir=directory)
    try:
        with os.fdopen(handle, "wb") as out:
            write(out)
            out.flush()
            os.fsync(out.fileno())
        _verify(temp_path)
        os.chmod(temp_path, 0o600)  # like every file Tidesight writes: for this account only
        os.replace(temp_path, dest)
    except BaseException:
        _remove(temp_path)
        raise


def _verify(path: str) -> None:
    """Raise GeoUpdateError unless *path* opens and answers lookups."""
    try:
        with mmdb.Reader(path, use_mmap=True, cache_size=0) as reader:
            for address in _PROBE_ADDRESSES:
                if ":" in address and reader.metadata.ip_version == 4:
                    continue
                reader.get(address)
    except mmdb.InvalidDatabaseError as exc:
        raise GeoUpdateError(f"the download is not a valid MaxMind DB: {exc}") from exc


def _extract_mmdb(member_name: str, source: IO[bytes], out: IO[bytes]) -> None:
    """Copy *member_name* out of a streamed .tar.gz without touching other paths."""
    wanted = member_name.lower()
    with tarfile.open(fileobj=source, mode="r|gz") as archive:
        for member in archive:
            if member.isfile() and posixpath.basename(member.name).lower() == wanted:
                extracted = archive.extractfile(member)
                if extracted is not None:
                    _copy_stream(extracted, out)
                    return
    raise GeoUpdateError(f"the archive does not contain {member_name}")


def _gunzip(source: IO[bytes], out: IO[bytes]) -> None:
    with gzip.GzipFile(fileobj=source, mode="rb") as stream:
        _copy_stream(stream, out)


def _copy_stream(source: IO[bytes], out: IO[bytes]) -> None:
    total = 0
    while True:
        chunk = source.read(CHUNK_SIZE)
        if not chunk:
            return
        total += len(chunk)
        if total > MAX_DATABASE_SIZE:
            raise GeoUpdateError(f"the database is larger than {MAX_DATABASE_SIZE} bytes")
        out.write(chunk)


def _remove(path: str) -> None:
    try:
        os.remove(path)
    except FileNotFoundError:
        pass


def _describe(exc: BaseException, hints: Dict[int, str]) -> str:
    """A one-line, credential-free description of a download failure."""
    if isinstance(exc, urllib.error.HTTPError):
        hint = hints.get(exc.code)
        message = f"HTTP {exc.code} {exc.reason}"
        return f"{message} ({hint})" if hint else message
    if isinstance(exc, urllib.error.URLError):
        return f"cannot connect: {exc.reason}"
    return str(exc) or type(exc).__name__


def _raise_failures(source: str, failures: List[Tuple[str, BaseException]], updated: List[str]) -> None:
    if failures:
        details = "; ".join(message for message, _ in failures)
        raise GeoUpdateError(f"{source} update failed: {details}", updated) from failures[0][1]


def _check_names(values: Sequence[str], pattern: Optional["re.Pattern[str]"], what: str) -> List[str]:
    if isinstance(values, str):
        values = [values]
    names = [str(value).strip() for value in values]
    if not names:
        raise ValueError(f"no {what} to download")
    for name in names:
        if pattern is not None and not pattern.match(name):
            raise ValueError(f"invalid {what} {name!r}")
    return names


def _check_base_url(base_url: str) -> str:
    if urllib.parse.urlsplit(base_url).scheme not in ("http", "https"):
        raise ValueError(f"base_url must be an http(s) URL, not {base_url!r}")
    return base_url.rstrip("/")


def _utc_today() -> datetime.date:
    return datetime.datetime.now(datetime.timezone.utc).date()


def _recent_months(today: datetime.date) -> List[str]:
    """The current month and the one before, as "YYYY-MM"."""
    year, month = (today.year, today.month - 1) if today.month > 1 else (today.year - 1, 12)
    return [f"{today.year:04d}-{today.month:02d}", f"{year:04d}-{month:02d}"]
