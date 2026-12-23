# py2php: Tidesight's Python, translated to PHP

Shared hosts all run PHP; few run Python web apps. So that they get the very same Tidesight, and nobody maintains a second one, the PHP edition (`tools/build_php.py`) and the WordPress plugin (`tools/build_wordpress.py`) are **made from `server/python`** at build time. The PHP is not committed, and never edited.

```
server/python/tidesight/*.py ── py2php.py ──▶ engine/core/*.php      one file per module, namespace Tidesight\<module>
tools/py2php/runtime/*.php ─────────────────▶ engine/runtime/*.php   Python's built-ins and standard library, namespace TsPy
```

## Changing the Python code

Write Python as usual. The build stops, with the file and line, at anything the translator does not know: it never guesses. Then, in this order:

1. Write it in a way it knows, if that is as clear.
2. A function of the standard library that is missing goes in `runtime/`, with Python's behaviour (its tests are the Python tests that use it).
3. A construct of the language goes in `py2php.py`.
4. A module for which PHP needs its own way goes in `native/` (`rs256.py`: OpenSSL; `updates.py`: installing new versions).

Then run the checks below. `tests/run.py --only test_api --filter name` runs one test.

## How the two are kept the same

| | |
|---|---|
| `tests/run.py --php PATH` | Translates `server/python/tests` as well, and runs that suite in PHP: what passes in Python must pass there. Several `--php` test several versions. |
| `tests/parity.py --php PATH --data DEMO` | Builds `derived.db` from the same raw data with both, and compares every row; then asks both the same API questions, and compares every answer. |
| `server/python/tests/test_conformance.py` | The PHP collector against the protocol, over HTTP. |
| `wordpress/tests/check.py` | The plugin in a real WordPress. |

## Choices worth knowing

- **PHP 8.2 or later** (tested up to 8.6), 64-bit. A new installation refuses an older one, and one that is there goes on, down to 7.4 (`server/php/requires.php`). SQLite through `sqlite3` or `pdo_sqlite`, 3.24 or later. No extension that hosts lack, and no `exec`.
- **Values:** `None`, `bool`, `int`, `float` and `str` are PHP's own; lists, tuples, dicts, sets and bytes are small classes, because PHP's arrays turn `"1"` into `1` as a key and are copied when passed. Comparisons, truth, `+`, `%`, slices and formatting go through the runtime wherever the types are not known from annotations.
- **Text** is UTF-8. Regular expressions are Python's, translated to PCRE; offsets are characters where Python's are.
- **Module variables** are static properties of the module's class `_G`. Tests can patch them, and the functions named `--patchable`.
- **Settings of PHP** that matter (precision, time zone, error handling, locale) are set by `P\enter()` and given back by `P\leave()`, so that the program it lives in, such as WordPress, notices nothing.
- **Time limits:** nothing runs for longer than a host allows. The jobs take `max_seconds`, stop at a safe place and go on at the next call.
