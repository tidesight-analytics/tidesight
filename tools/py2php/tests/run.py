#!/usr/bin/env python3
"""Translates the server and its pytest suite into PHP, and runs that suite in PHP: what passes in Python must pass there.

    python tools/py2php/tests/run.py --php PATH [--php PATH2 ...] [--only test_api ...] [--filter text] [--jobs 3]
"""
from __future__ import annotations

import argparse
import ast
import concurrent.futures
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
from typing import Any, Dict, List, Set

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.dirname(HERE))
import py2php  # noqa: E402

TESTS = os.path.join(py2php.REPO, "server", "python", "tests")
# Not translated: fcgi.py and updates.py have no PHP version, the conformance suite runs over HTTP (it takes PHP too),
# and the demo is made by tools/demo.py.
# Tests of what PHP does not have: the optional C and Python packages, integers past 64 bits.
NOT_FOR_PHP = {
    "test_mmdb": ("test_extension", "test_open_reader_environment_switch", "test_every_data_type_round_trips",
                  "test_open_reader_prefers_the_extension"),  # Python's C extension
    "test_toml": ("test_excessive_nesting",),  # PHP functions call each other until the memory is used up
    "test_ua": ("test_fake_uap", "test_pure_env"),
    "test_rebuild": ("kill",),  # a Python process that ends in the middle: tests/runtime/pytest.php has another
}
LEFT_OUT = {"test_fcgi", "test_updates", "test_conformance", "test_demo", "test_install", "test_serve", "mp_helpers", "mmdb_writer"}


class TestTranslator(py2php.Translator):
    """Translates test modules: fixtures, marks and assertions become calls of runtime/pytest.php."""

    def __init__(self, *args: Any, **kw: Any) -> None:
        super().__init__(*args, **kw)
        self.untranslated: List[str] = []

    def value_of(self, kind: str, detail: Any, node: ast.AST) -> py2php.Ex:
        if kind == "dunder" and detail == "__file__":  # what is looked for beside the Python file is there only
            return py2php.Ex(py2php.php_str(self.module.path), "str", True)
        return super().value_of(kind, detail, node)

    def in_tests(self) -> bool:
        return not self.module.name.startswith("tidesight")

    def s_FunctionDef(self, fn: ast.FunctionDef) -> None:
        if not self.in_tests() or self.scope.kind != "module":
            super().s_FunctionDef(fn)
            return
        errors, start = len(self.errors), len(self.out)
        if fn.name.startswith(NOT_FOR_PHP.get(self.module.name, ("-",))):
            self.emit("\\TsPy\\pytest\\_untranslated(%s, %s, 'not for PHP');" % (py2php.php_str(self.module.name), py2php.php_str(fn.name)))
            return
        marks = fn.decorator_list
        if "TsPy\\pytest\\helper_" + fn.name in self.rt.functions:  # written in PHP: runtime/more.php
            fn.body = ast.parse("import pytest\nreturn pytest.helper_%s(%s)" % (fn.name, ", ".join(a.arg for a in fn.args.args))).body
        fn.decorator_list = []
        register = "\\TsPy\\pytest\\_register(%s, %s, %s, [%s], [%s]);"
        name = py2php.php_str(self.module.name), py2php.php_str(fn.name)
        try:
            super().s_FunctionDef(fn)
            self.emit(register % (name + (py2php.php_str("\\" + self.module.ns + "\\" + py2php.fn_name(fn.name)),
                                          ", ".join(py2php.php_str(a.arg) for a in fn.args.args),
                                          ", ".join(self.mark(m) for m in marks))))
        except py2php.Unsupported as exc:
            self.errors.append(str(exc))
        if len(self.errors) > errors:
            why = "; ".join(e.split(".py:")[-1] for e in self.errors[errors:])
            del self.errors[errors:], self.out[start:]
            self.emit("\\TsPy\\pytest\\_untranslated(%s, %s, %s);" % (name + (py2php.php_str(why),)))
            self.untranslated.append("%s.%s: %s" % (self.module.name, fn.name, why))

    def mark(self, m: ast.expr) -> str:
        return str(self.ex(m if isinstance(m, ast.Call) else ast.copy_location(ast.Call(func=m, args=[], keywords=[]), m)
                           if ast.unparse(m) == "pytest.fixture" else m))

    def e_BinOp(self, node: ast.BinOp) -> py2php.Ex:
        if self.in_tests() and ast.unparse(node) == "10 ** 400":  # too large for PHP, even as a float: sent as it is
            return py2php.Ex("new \\TsPy\\pytest\\Digits('1' . \\str_repeat('0', 400))", "", True)
        return super().e_BinOp(node)

    def s_Assign(self, node: ast.Assign) -> None:
        t = node.targets[0]
        if self.in_tests() and isinstance(t, ast.Attribute) and t.attr in self.replaced_methods:
            self.emit("P\\Patch::set(%s, %s, %s);" % (self.ex(t.value), py2php.php_str(t.attr), self.ex(node.value)))
            return
        super().s_Assign(node)

    def e_Call(self, node: ast.Call) -> py2php.Ex:
        if isinstance(node.func, ast.Name) and node.func.id == "str" and self.in_tests() and isinstance(node.args[0], ast.BinOp):
            try:  # str(10 ** 30): PHP has no such integer, the server gets the text
                return py2php.Ex(py2php.php_str(str(eval(compile(ast.Expression(node.args[0]), "", "eval"), {"__builtins__": {}}))), "str", True)
            except NameError:
                pass
        return super().e_Call(node)

    def s_Import(self, node: ast.Import) -> None:
        errors = len(self.errors)
        try:
            super().s_Import(node)
        except py2php.Unsupported:
            if not self.in_tests():
                raise
            del self.errors[errors:]  # the tests that use it are left out

    def s_ImportFrom(self, node: ast.ImportFrom) -> None:
        super().s_ImportFrom(node)
        if self.in_tests() and self.scope.kind == "module" and node.module in self.modules and not node.module.startswith("tidesight"):
            for a in node.names:
                self.emit("\\TsPy\\pytest\\_import(%s);" % ", ".join(
                    py2php.php_str(x) for x in (self.module.name, a.asname or a.name, node.module, a.name)))

    def s_Assert(self, node: ast.Assert) -> None:
        if not self.in_tests():
            super().s_Assert(node)
            return
        source = " ".join(ast.unparse(node.test).split())
        sides = ""
        if isinstance(node.test, ast.Compare) and len(node.test.ops) == 1 and not any(
                isinstance(n, (ast.NamedExpr, ast.Yield)) for n in ast.walk(node.test)):
            left, right = self.temp(), self.temp()
            self.emit("%s = %s;" % (left, self.ex(node.test.left)))
            self.emit("%s = %s;" % (right, self.ex(node.test.comparators[0])))
            self.scope.locals |= {left[1:], right[1:]}
            test: ast.expr = ast.copy_location(ast.Compare(left=ast.Name(id=left[1:], ctx=ast.Load()), ops=node.test.ops,
                                                           comparators=[ast.Name(id=right[1:], ctx=ast.Load())]), node)
            ast.fix_missing_locations(test)
            if self.scope.kind == "module":
                raise self.fail(node, "assert in a module")
            sides = ", %s, %s" % (left, right)
            limit = node.test.comparators[0]
            if isinstance(limit, ast.Constant) and re.search(r"perf_counter\(\)|monotonic\(\)", source):
                self.emit("%s = %s * 8;" % (right, right))  # a time limit made for Python
        else:
            test = node.test
        self.emit("\\TsPy\\pytest\\_assert(%s, %s%s);" % (self.cond(test), py2php.php_str(source[:400]), sides))


def replaced(modules: Dict[str, py2php.Module]) -> Set[str]:
    """What the tests replace with monkeypatch.setattr(), as module.name."""
    out: Set[str] = set()
    for m in modules.values():
        names = {}
        for node in ast.walk(m.tree):
            if isinstance(node, (ast.Import, ast.ImportFrom)):
                for k, v in py2php.import_names(node, m).items():
                    names[k] = v[1] if v[0] == "module" else v[1] + "." + v[2]
        for node in ast.walk(m.tree):
            if isinstance(node, ast.Call) and ast.unparse(node.func) in ("monkeypatch.setattr", "m.setattr"):  # with monkeypatch.context() as m
                a = node.args
                if len(a) == 2 and isinstance(a[0], ast.Constant):
                    out.add(a[0].value)
                elif isinstance(a[1], ast.Constant):
                    parts = ast.unparse(a[0]).split(".")
                    out.add(".".join([names.get(parts[0], parts[0])] + parts[1:] + [a[1].value]))
                else:  # a loop over names
                    for n in ast.walk(m.tree):
                        if isinstance(n, ast.Constant) and isinstance(n.value, str) and n.value.startswith("download_"):
                            out.add("tidesight.enrich.geo_update." + n.value)
    return {x for x in out if x.startswith("tidesight.")}


def methods_replaced(modules: Dict[str, py2php.Module]) -> Set[str]:
    """The methods that tests replace on one object: store.write_request = busy."""
    out: Set[str] = set()
    for m in modules.values():
        for node in ast.walk(m.tree):
            if isinstance(node, ast.Assign) and isinstance(node.targets[0], ast.Attribute) and ast.unparse(node.targets[0]).count(".") > 1:
                functions = {n.name for n in ast.walk(m.tree) if isinstance(n, ast.FunctionDef)}
                if isinstance(node.value, ast.Lambda) or isinstance(node.value, ast.Name) and node.value.id in functions:
                    out.add(node.targets[0].attr)
    return out


def build(out: str) -> List[str]:
    tests = [(n[:-3], os.path.join(TESTS, n)) for n in sorted(os.listdir(TESTS)) if n.endswith(".py") and n[:-3] not in LEFT_OUT]
    modules = {name: py2php.Module(name, path) for name, path in tests}
    if os.path.isdir(out):
        shutil.rmtree(out)
    made: List[TestTranslator] = []

    def translator(*args: Any, **kw: Any) -> TestTranslator:
        made.append(TestTranslator(*args, **kw))
        made[-1].replaced_methods = methods_replaced(modules)
        return made[-1]

    py2php.build(out, replaced(modules), tests, translator, [os.path.join(HERE, "runtime")])
    shutil.copytree(HERE, os.path.join(out, "tests"))
    for line in made[0].untranslated:
        print("not translated: " + line)
    return [name for name, _ in tests if name.startswith("test_")]


def run(php: str, out: str, module: str, text: str, tmp: str) -> List[List[Any]]:
    env = dict(os.environ, PYTHON=sys.executable, TIDESIGHT_TESTS=TESTS)
    folder = os.path.join(tmp, module)
    os.makedirs(folder)
    p = subprocess.run([php, os.path.join(out, "tests", "run.php"), out, module, folder.replace("\\", "/"), text], env=env, stdout=subprocess.PIPE,
                       stderr=subprocess.STDOUT, cwd=tmp)
    rows, noise = [], []
    for line in p.stdout.decode("utf-8", "replace").splitlines():
        try:
            row = json.loads(line)
            rows.append(row) if isinstance(row, list) else noise.append(line)
        except ValueError:
            noise.append(line)
    if not rows or rows[-1][2] != "end":
        rows.append([module, "(process)", "failed", "ended early, exit code %s: %s" % (p.returncode, "\n".join(noise)[-2000:]), 0])
    return rows


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--php", action="append", required=True, help="a PHP to run the tests with")
    ap.add_argument("--out", default=os.path.join(py2php.REPO, "build", "php-tests"))
    ap.add_argument("--only", nargs="*", help="test modules")
    ap.add_argument("--filter", default="", help="tests whose name contains this")
    ap.add_argument("--jobs", type=int, default=3)
    ap.add_argument("--no-build", action="store_true", help="run what is already translated")
    ap.add_argument("--show", type=int, default=20, help="failures shown in full")
    args = ap.parse_args()
    args.out = os.path.abspath(args.out)
    began = time.time()
    if args.no_build:
        names = sorted(n[:-4] for n in os.listdir(os.path.join(args.out, "core", "tests")) if n.startswith("test_"))
    else:
        names = build(args.out)
        print("translated in %.0f s" % (time.time() - began))
    names = [n for n in names if not args.only or n in args.only]
    failed = 0
    for php in args.php:
        began = time.time()
        tmp = tempfile.mkdtemp(prefix="ts-php-")
        try:
            with concurrent.futures.ThreadPoolExecutor(args.jobs) as pool:
                rows = [r for part in pool.map(lambda n: run(php, args.out, n, args.filter, tmp), names) for r in part]
        finally:
            shutil.rmtree(tmp, ignore_errors=True)
        count: Dict[str, int] = {}
        per: Dict[str, Dict[str, int]] = {}
        for m, _id, outcome, _why, _s in rows:
            if outcome != "end":
                count[outcome] = count.get(outcome, 0) + 1
                per.setdefault(m, {}).setdefault(outcome, 0)
                per[m][outcome] += 1
        bad = [r for r in rows if r[2] == "failed"]
        bad += [r for r in rows if r[2] == "hidden"]
        groups: Dict[str, List[List[Any]]] = {}
        for r in bad:
            groups.setdefault(r[3].split("\n")[0][:70], []).append(r)
        for same in sorted(groups.values(), key=len, reverse=True)[:args.show]:
            print("FAILED %d: %s\n    %s" % (len(same), ", ".join("%s::%s" % (r[0], r[1]) for r in same[:4]), same[0][3]))
        if len(groups) > args.show:
            print("... and %d other kinds of failure" % (len(groups) - args.show))
        for m, c in sorted(per.items()):
            print("%-22s %s" % (m, ", ".join("%d %s" % (n, o) for o, n in sorted(c.items()))))
        slow = sorted((r for r in rows if r[4] > 2), key=lambda r: -r[4])[:5]
        print("%s: %s in %.0f s%s" % (php, ", ".join("%d %s" % (n, o) for o, n in sorted(count.items())), time.time() - began,
                                      "".join("\n  slow: %s::%s %.1f s" % (r[0], r[1], r[4]) for r in slow)))
        failed += len(bad)
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
