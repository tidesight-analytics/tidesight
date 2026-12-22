"""Runs mmdb_writer.py's functions for the PHP tests: one JSON request per line, one JSON answer per line."""
import base64
import json
import sys

sys.path.insert(0, sys.argv[1])
import mmdb_writer  # noqa: E402


def value(x):
    if not isinstance(x, list):
        return x
    kind = x[0]
    if kind == "f":
        return float(x[1])
    if kind == "s":
        return base64.b64decode(x[1]).decode("utf-8")
    if kind == "b":
        return base64.b64decode(x[1])
    if kind == "i":
        return int(x[1], 16)
    if kind == "x":
        return getattr(mmdb_writer, x[1])(value(x[2]))
    if kind == "d":
        return {value(k): value(v) for k, v in x[1]}
    items = [value(v) for v in x[1]]
    return tuple(items) if kind == "t" else items


for line in sys.stdin:
    name, args, kw = json.loads(line)
    try:
        out = {"bytes": base64.b64encode(getattr(mmdb_writer, name)(*[value(a) for a in args], **value(kw))).decode("ascii")}
    except Exception as exc:
        out = {"error": str(exc)}
    print(json.dumps(out), flush=True)
