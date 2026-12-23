"""Translates Tidesight's Python into PHP, so that hosts with PHP only run the very same program.

    python tools/py2php/py2php.py --out build/php-core [--patchable module.function ...]

The Python code stays the only source: nothing is ported by hand, nothing generated is committed, and the same input
always gives the same output. Each module becomes one PHP file (namespace Tidesight\\<module>): functions stay
functions, classes stay classes, the module's variables are static properties of its class `_G`. What Python does and
PHP does not (its lists and dicts, truth, comparisons, text, regular expressions, sqlite3, datetime...) is in the
runtime (runtime/, namespace TsPy), whose PHP signatures this translator reads to place keyword arguments.

A construct it does not know stops the build with the file and line: it never guesses. The output runs on PHP 8.2 or later.
"""

from __future__ import annotations

import argparse
import ast
import os
import re
import shutil
import sys
from typing import Any, Dict, List, Optional, Sequence, Set, Tuple

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, "..", ".."))
RUNTIME = os.path.join(HERE, "runtime")
PACKAGE = os.path.join(REPO, "server", "python", "tidesight")

# Modules the PHP build does without (fcgi: PHP has its own way in) or gets from native code (rs256: OpenSSL).
EXCLUDED = {"tidesight.fcgi"}
# Optional packages and later standard modules the Python code tries to import: never there in PHP.
ABSENT = {"tomllib", "tomli", "ua_parser", "maxminddb", "geoip2"}
NATIVE = {"tidesight.rs256": os.path.join(HERE, "native", "rs256.php")}
# Modules translated except for these functions, which native/<module>.php has (it is loaded after the module's own code).
NATIVE_PARTS = {"tidesight.updates": {"_archive_url", "_head", "_unpack", "_announced_version", "_runs_here", "_compile_all", "_starts", "_trial",
                                      "start_requested", "_follow_web_copies"},
                "tidesight.runtime": {"now", "warning"}}

RESERVED = set("""abstract and array as break callable case catch class clone const continue declare default die do echo else
elseif empty enddeclare endfor endforeach endif endswitch endwhile eval exit extends final finally fn for foreach function
global goto if implements include include_once instanceof insteadof interface isset list match namespace new or print private
protected public readonly require require_once return static switch throw trait try unset use var while xor yield self parent
int float bool string true false null void iterable object mixed never enum resource numeric""".split())

# Methods only strings (and bytes) have: called through the runtime, since a PHP string has no methods.
STR_METHODS = set("""strip lstrip rstrip split rsplit splitlines lower upper title capitalize startswith endswith join replace
find rfind index rindex count encode decode format isdigit isalnum isascii isdecimal isalpha isspace islower isupper partition
rpartition zfill ljust rjust center casefold hex translate removeprefix removesuffix expandtabs swapcase isprintable isidentifier isnumeric istitle""".split())

BUILTIN_TYPES = {"int", "str", "float", "bool", "dict", "list", "tuple", "set", "frozenset", "bytes", "bytearray", "object", "type",
                 "memoryview", "range"}
EXCEPTIONS = {"BaseException", "Exception", "ValueError", "TypeError", "KeyError", "IndexError", "LookupError", "AttributeError",
              "RuntimeError", "NotImplementedError", "OSError", "IOError", "FileNotFoundError", "FileExistsError", "PermissionError",
              "IsADirectoryError", "NotADirectoryError", "TimeoutError", "ConnectionError", "BrokenPipeError", "ConnectionResetError",
              "InterruptedError", "BlockingIOError",
              "OverflowError", "ZeroDivisionError", "ArithmeticError", "ImportError", "ModuleNotFoundError", "StopIteration",
              "SystemExit", "KeyboardInterrupt", "GeneratorExit", "AssertionError", "UnicodeError", "UnicodeDecodeError", "UnicodeEncodeError",
              "RecursionError", "MemoryError", "EOFError", "SyntaxError", "Warning", "UserWarning", "DeprecationWarning"}
# PHP's own errors that stand for a Python one when they are caught.
CATCH_ALSO = {"TypeError": ["\\TypeError"], "ValueError": ["\\ValueError"], "AttributeError": ["\\Error"],
              "ZeroDivisionError": ["\\DivisionByZeroError"], "ArithmeticError": ["\\ArithmeticError"]}


class Unsupported(Exception):
    pass


class Ex:
    """A PHP expression and what is known of its value's type (None: nothing)."""

    __slots__ = ("code", "typ", "atom")

    def __init__(self, code: str, typ: Optional[str] = None, atom: bool = False) -> None:
        self.code, self.typ, self.atom = code, typ, atom

    def __str__(self) -> str:
        return self.code


def php_str(s: str) -> str:
    """A PHP string literal holding the UTF-8 bytes of `s` (lone surrogates as their three bytes)."""
    raw = s.encode("utf-8", "surrogatepass")
    if all(32 <= b < 127 for b in raw):
        return "'" + s.replace("\\", "\\\\").replace("'", "\\'") + "'"
    return php_bytes(raw, keep_utf8=not any(0xD800 <= ord(c) <= 0xDFFF for c in s))


def php_bytes(raw: bytes, keep_utf8: bool = False) -> str:
    out = []
    for i, b in enumerate(raw):
        c = chr(b)
        if c in "\\\"$":
            out.append("\\" + c)
        elif 32 <= b < 127:
            out.append(c)
        elif c == "\n":
            out.append("\\n")
        elif b >= 128 and keep_utf8:
            out.append(c)
        else:
            out.append("\\x%02x" % b)
    text = "".join(out)
    if keep_utf8:
        text = text.encode("latin-1").decode("utf-8")
    return '"' + text + '"'


def fn_name(name: str) -> str:
    return name + "_" if name.lower() in RESERVED else name


def var(name: str) -> str:
    return "$this_" if name == "this" else "$" + name


# ---- signatures ---------------------------------------------------------------------------------------

class Param:
    __slots__ = ("name", "default", "kind")

    def __init__(self, name: str, default: Any = None, kind: str = "pos") -> None:
        self.name, self.default, self.kind = name, default, kind  # kind: pos, kwonly, star, kw; default: AST node or PHP text


class Sig:
    """The parameters of a function in PHP's order: positional, keyword-only, **kwargs, *args."""

    def __init__(self, params: List[Param], module: Optional["Module"] = None) -> None:
        self.params, self.module = params, module

    def names(self) -> Set[str]:
        return {p.name for p in self.params if p.kind in ("pos", "kwonly")}

    def has(self, kind: str) -> bool:
        return any(p.kind == kind for p in self.params)


def sig_of(fn: Any, module: "Module", skip_first: bool = False) -> Sig:
    a = fn.args
    pos = list(a.posonlyargs) + list(a.args)
    defaults: List[Any] = [None] * (len(pos) - len(a.defaults)) + list(a.defaults)
    params = [Param(p.arg, d) for p, d in zip(pos, defaults)]
    if skip_first:
        params = params[1:]
    params += [Param(p.arg, d, "kwonly") for p, d in zip(a.kwonlyargs, a.kw_defaults)]
    if a.kwarg:
        params.append(Param(a.kwarg.arg, None, "kw"))
    if a.vararg:
        params.append(Param(a.vararg.arg, None, "star"))
    return Sig(params, module)


_PHP_FN = re.compile(r"^(?P<indent>[ \t]*)(?:(?:public|static|final)\s+)*function\s+&?(?P<name>\w+)\s*\((?P<params>.*?)\)\s*(?::\s*\??[\\\w]+\s*)?\{",
                     re.M | re.S)
_PHP_CLASS = re.compile(r"^(?:final |abstract )*class\s+(\w+)(?:\s+extends\s+([\\\w]+))?", re.M)
_PHP_NS = re.compile(r"^namespace\s+([\\\w]+)\s*;", re.M)


def _split_params(text: str) -> List[str]:
    out, depth, cur, quote = [], 0, "", ""
    for c in text:
        if quote:
            quote = "" if c == quote else quote
        elif c in "'\"":
            quote = c
        elif c in "([{":
            depth += 1
        elif c in ")]}":
            depth -= 1
        elif c == "," and depth == 0:
            out.append(cur)
            cur = ""
            continue
        cur += c
    return out + [cur] if cur.strip() else out


class RuntimeIndex:
    """What the PHP runtime offers: functions per namespace, classes with their methods."""

    def __init__(self, folders: Sequence[str]) -> None:
        self.functions: Dict[str, Sig] = {}               # "TsPy\\json\\dumps" -> Sig
        self.classes: Dict[str, Dict[str, Sig]] = {}      # "TsPy\\PyDict" -> {method: Sig}
        self.namespaces: Set[str] = set()
        self.parents: Dict[str, str] = {}
        self.statics: Set[str] = set()                    # "TsPy\\os\\_G::$environ"
        for folder in folders:
            for root, _dirs, files in os.walk(folder):
                for name in sorted(files):
                    if name.endswith(".php"):
                        with open(os.path.join(root, name), encoding="utf-8") as fh:
                            self._read(fh.read())

    def _read(self, text: str) -> None:
        spaces = [(m.start(), m.group(1)) for m in _PHP_NS.finditer(text)]
        classes = [(m.start(), m.group(1)) for m in _PHP_CLASS.finditer(text)]
        parents = {m.start(): m.group(2) for m in _PHP_CLASS.finditer(text)}
        for i, (at, ns) in enumerate(spaces):
            end = spaces[i + 1][0] if i + 1 < len(spaces) else len(text)
            self.namespaces.add(ns)
            for c_at, c in classes:
                if at <= c_at < end:
                    self.classes.setdefault(ns + "\\" + c, {})
                    base = parents[c_at]
                    if base:
                        self.parents[ns + "\\" + c] = (base[1:] if base[0] == "\\" else "TsPy" + base[1:] if base.startswith("P\\")
                                                     else ns + "\\" + base)
            for m in re.finditer(r"public static \$(\w+)", text[at:end]):
                self.statics.add(ns + "\\" + m.group(1))
            for m in _PHP_FN.finditer(text, at, end):
                params = []
                for p in _split_params(m.group("params")):
                    pm = re.match(r"\s*(?:\??[\\\w]+\s+)?&?(\.\.\.)?\$(\w+)\s*(?:=\s*(.*))?$", p, re.S)
                    if not pm:
                        raise Unsupported("runtime signature not understood: %s(%s)" % (m.group("name"), m.group("params")))
                    name = pm.group(2)
                    params.append(Param(name, (pm.group(3) or "").strip() or None, "star" if pm.group(1) else "kw" if name == "_kw" else "pos"))
                if params and params[-1].kind == "star":  # f($key = null, ...$items): Python's f(*items, key=None)
                    for q in params[:-1]:
                        q.kind = "kwonly" if q.default else "pos"
                if m.group("indent"):
                    owner = [c for c_at, c in classes if at <= c_at < m.start()]
                    if owner:
                        self.classes[ns + "\\" + owner[-1]][m.group("name")] = Sig(params)
                else:
                    self.functions[ns + "\\" + m.group("name")] = Sig(params)


    def method(self, cls: str, name: str) -> Optional[Sig]:
        """A method's signature, inherited or not."""
        while cls:
            if name in self.classes.get(cls, {}):
                return self.classes[cls][name]
            cls = self.parents.get(cls, "")
        return None


# ---- modules --------------------------------------------------------------------------------------------

class ClassInfo:
    def __init__(self, node: ast.ClassDef, module: "Module") -> None:
        self.node, self.module, self.name = node, module, node.name
        self.methods: Dict[str, ast.FunctionDef] = {}
        self.properties: Set[str] = set()
        self.static: Set[str] = set()
        self.classm: Set[str] = set()
        self.attrs: Dict[str, Any] = {}       # class attributes with a value
        self.fields: List[Tuple[str, Any]] = []   # NamedTuple fields
        self.instance: Set[str] = set()       # attributes assigned through self
        self.namedtuple = any(isinstance(b, ast.Name) and b.id == "NamedTuple" for b in node.bases)
        for item in node.body:
            if isinstance(item, ast.FunctionDef):
                self.methods[item.name] = item
                for d in item.decorator_list:
                    if isinstance(d, ast.Name) and d.id == "property":
                        self.properties.add(item.name)
                    elif isinstance(d, ast.Name) and d.id == "staticmethod":
                        self.static.add(item.name)
                    elif isinstance(d, ast.Name) and d.id == "classmethod":
                        self.classm.add(item.name)
                first = item.args.args[0].arg if item.args.args else None
                for n in ast.walk(item):
                    if isinstance(n, ast.Attribute) and isinstance(n.ctx, ast.Store) and isinstance(n.value, ast.Name) and n.value.id == first:
                        self.instance.add(n.attr)
            elif isinstance(item, ast.AnnAssign) and isinstance(item.target, ast.Name):
                if self.namedtuple:
                    self.fields.append((item.target.id, item.value))
                elif item.value is not None:
                    self.attrs[item.target.id] = item.value
            elif isinstance(item, ast.Assign):
                for t in item.targets:
                    if isinstance(t, ast.Name):
                        self.attrs[t.id] = item.value


class Module:
    def __init__(self, name: str, path: str, is_package: bool = False) -> None:
        self.name, self.path, self.is_package = name, path, is_package
        with open(path, encoding="utf-8") as fh:
            self.source = fh.read()
        self.tree = ast.parse(self.source, path)
        self.functions: Dict[str, ast.FunctionDef] = {}
        self.classes: Dict[str, ClassInfo] = {}
        self.vars: Set[str] = set()
        self.constants: Dict[str, ast.expr] = {}
        self.imports: Dict[str, Tuple[str, ...]] = {}   # name -> ("module", dotted) or ("symbol", dotted, name)
        self._index(self.tree.body)
        for name in list(self.imports):                 # imported, or something else when the import fails: a variable
            if name in self.vars:
                self.vars.add(name)
                self.imports[name] = ("var",) + self.imports[name]

    @property
    def ns(self) -> str:
        if not self.name.startswith("tidesight"):  # a test
            return "Tidesight\\tests\\" + self.name
        return "\\".join(["Tidesight"] + self.name.split(".")[1:]) if self.name != "tidesight" else "Tidesight\\init"

    def resolve_from(self, node: ast.ImportFrom) -> str:
        if not node.level:
            return node.module or ""
        base = self.name.split(".")
        base = base[:len(base) - node.level + (1 if self.is_package else 0)]
        return ".".join(base + ([node.module] if node.module else []))

    def _index(self, body: List[ast.stmt]) -> None:
        for node in body:
            if isinstance(node, ast.FunctionDef):
                self.functions[node.name] = node
            elif isinstance(node, ast.ClassDef):
                self.classes[node.name] = ClassInfo(node, self)
            elif isinstance(node, (ast.Import, ast.ImportFrom)):
                self.imports.update(import_names(node, self))
            elif isinstance(node, (ast.If, ast.Try, ast.With, ast.For, ast.While)):
                for t in ("target",):
                    if getattr(node, t, None) is not None:
                        self.vars |= target_names(getattr(node, t))
                for part in ("body", "orelse", "finalbody"):
                    self._index(getattr(node, part, []) or [])
                for h in getattr(node, "handlers", []):
                    if h.name:
                        self.vars.add(h.name)
                    self._index(h.body)
                for item in getattr(node, "items", []):
                    if item.optional_vars is not None:
                        self.vars |= target_names(item.optional_vars)
            elif isinstance(node, ast.Assign):
                for t in node.targets:
                    self.vars |= target_names(t)
                    if isinstance(t, ast.Name):
                        self.constants[t.id] = node.value
            elif isinstance(node, (ast.AnnAssign, ast.AugAssign)) and isinstance(node.target, ast.Name):
                if not (isinstance(node, ast.AnnAssign) and node.value is None):
                    self.vars.add(node.target.id)
        for name in list(self.vars):
            if name in self.functions and name not in self.classes:
                pass  # a function given another value: see `patchable`


def absent(node: ast.AST) -> Optional[str]:
    """The package of ABSENT this statement imports."""
    names = [a.name for a in node.names] if isinstance(node, ast.Import) else [node.module or ""] if isinstance(node, ast.ImportFrom) else []
    return next((n for n in names if n.split(".")[0] in ABSENT), None)


def import_names(node: Any, module: Module) -> Dict[str, Tuple[str, ...]]:
    out: Dict[str, Tuple[str, ...]] = {}
    if absent(node):
        return out
    if isinstance(node, ast.Import):
        for a in node.names:
            out[a.asname or a.name.split(".")[0]] = ("module", a.name if a.asname else a.name.split(".")[0])
    else:
        base = module.resolve_from(node)
        for a in node.names:
            out[a.asname or a.name] = ("symbol", base, a.name)
    return out


def target_names(t: ast.AST) -> Set[str]:
    if isinstance(t, ast.Name):
        return {t.id}
    if isinstance(t, (ast.Tuple, ast.List)):
        return set().union(*[target_names(e) for e in t.elts]) if t.elts else set()
    if isinstance(t, ast.Starred):
        return target_names(t.value)
    return set()


# ---- scopes -----------------------------------------------------------------------------------------------

class Scope:
    def __init__(self, kind: str, parent: Optional["Scope"] = None, module: Optional[Module] = None, cls: Optional[ClassInfo] = None) -> None:
        self.kind, self.parent = kind, parent       # kind: module, function, nested, lambda, comp
        self.module = module or (parent.module if parent else None)
        self.cls = cls or (parent.cls if parent else None)
        self.locals: Set[str] = set()
        self.globals: Set[str] = set()
        self.symbols: Dict[str, Tuple[str, ...]] = {}
        self.captures: Set[str] = set()
        self.self_name: Optional[str] = None
        self.cls_name: Optional[str] = None
        self.defs: Dict[str, ast.FunctionDef] = {}  # nested functions, for their signatures
        self.tmp = 0
        self.generator = False
        self.node: Any = None                       # the function's own syntax tree

    def function(self) -> "Scope":
        s = self
        while s.kind in ("comp", "lambda"):
            s = s.parent  # type: ignore
        return s


def collect_locals(fn_body: List[ast.stmt], scope: Scope, module: Module) -> None:
    """The names a function assigns, and the names it imports (aliases rather than variables, unless also assigned)."""
    assigned: Set[str] = set()
    imported: Dict[str, Tuple[str, ...]] = {}

    def walk(node: ast.AST) -> None:
        if isinstance(node, (ast.FunctionDef, ast.ClassDef)):
            assigned.add(node.name)
            if isinstance(node, ast.FunctionDef):
                scope.defs[node.name] = node
            return
        if isinstance(node, (ast.Lambda, ast.ListComp, ast.SetComp, ast.DictComp, ast.GeneratorExp)):
            return
        if isinstance(node, ast.Global):
            scope.globals |= set(node.names)
        elif isinstance(node, ast.Nonlocal):
            raise Unsupported("nonlocal, line %d" % node.lineno)
        elif isinstance(node, (ast.Import, ast.ImportFrom)):
            imported.update(import_names(node, module))
        elif isinstance(node, ast.Name) and isinstance(node.ctx, (ast.Store, ast.Del)):
            assigned.add(node.id)
        elif isinstance(node, ast.ExceptHandler) and node.name:
            assigned.add(node.name)
        if isinstance(node, (ast.Yield, ast.YieldFrom)):
            scope.generator = True
        for child in ast.iter_child_nodes(node):
            walk(child)

    for stmt in fn_body:
        walk(stmt)
    for name, what in imported.items():
        if name in assigned:
            scope.symbols[name] = ("var",) + what
        else:
            scope.symbols[name] = what
    scope.locals |= (assigned - scope.globals - {n for n in imported if n not in assigned})


# ---- the translator ------------------------------------------------------------------------------------------

BINOPS = {ast.Add: "add", ast.Sub: "sub", ast.Mult: "mul", ast.Div: "div", ast.FloorDiv: "floordiv", ast.Mod: "mod", ast.Pow: "pow_",
          ast.BitOr: "bor", ast.BitAnd: "band", ast.BitXor: "bxor", ast.LShift: "shl", ast.RShift: "shr"}
CMPOPS = {ast.Lt: "lt", ast.LtE: "le", ast.Gt: "gt", ast.GtE: "ge"}
NATIVE_CMP = {ast.Lt: "<", ast.LtE: "<=", ast.Gt: ">", ast.GtE: ">="}
NUMERIC = {"int", "float", "num"}
STR_RESULT = {"strip", "lstrip", "rstrip", "lower", "upper", "title", "capitalize", "join", "replace", "zfill", "casefold", "ljust", "rjust",
              "hexdigest", "isoformat", "strftime"}
INT_METHODS = {"bit_length", "to_bytes", "is_integer"}
BOOL_RESULT = {"startswith", "endswith", "isdigit", "isalnum", "isascii", "isdecimal", "isalpha", "isspace"}


class Translator:
    def __init__(self, modules: Dict[str, Module], runtime: RuntimeIndex, patchable: Set[str] = frozenset(),
                 native: Optional[Set[str]] = None) -> None:
        self.modules, self.rt, self.patchable = modules, runtime, set(patchable)
        self.replaced_methods: Set[str] = set()  # methods that a test replaces on one object
        self.native = native or set()
        self.methods: Dict[str, List[Tuple[ClassInfo, ast.FunctionDef]]] = {}
        self.attr_names: Set[str] = set()
        self.class_attrs: Set[str] = {a for m in modules.values() for c in m.classes.values() for a in c.attrs if a not in c.instance}
        for m in modules.values():
            for c in m.classes.values():
                for name, fn in c.methods.items():
                    self.methods.setdefault(name, []).append((c, fn))
                self.attr_names |= c.instance | {f for f, _ in c.fields} | c.properties
        self.rt_methods: Dict[str, List[Sig]] = {}
        for cname, ms in runtime.classes.items():
            for name, sig in ms.items():
                self.rt_methods.setdefault(name, []).append(sig)
        self.module: Module = None  # type: ignore
        self.scope: Scope = None  # type: ignore
        self.out: List[str] = []
        self.ind = 0
        self.exc_stack: List[str] = []
        self.uid = 0
        self.errors: List[str] = []

    # -- helpers ---------------------------------------------------------------------------------

    def fail(self, node: ast.AST, why: str) -> Unsupported:
        return Unsupported("%s:%s: %s" % (self.module.path if self.module else "?", getattr(node, "lineno", "?"), why))

    def emit(self, line: str) -> None:
        self.out.append("    " * self.ind + line)

    def temp(self) -> str:
        self.uid += 1
        return "$_t%d" % self.uid

    def g(self, module: Module, name: str) -> str:
        return ("_G::" if module is self.module else "\\" + module.ns + "\\_G::") + "$" + name

    def resolve(self, name: str) -> Tuple[str, Any]:
        """("self"|"cls"|"local"|"symbol"|"function"|"class"|"global"|"builtin", detail)"""
        s: Optional[Scope] = self.scope
        crossed: List[Scope] = []
        while s is not None:
            if name in s.globals:
                return self.module_name(self.module, name)
            if name == s.self_name:
                return "self", None
            if name == s.cls_name:
                return "cls", None
            if name in s.locals:
                for c in crossed:
                    c.captures.add(name)
                return "local", s
            if name in s.symbols:
                what = s.symbols[name]
                return ("local", s) if what[0] == "var" else self.symbol(what)
            if s.kind in ("nested", "comp", "lambda"):
                crossed.append(s)
            s = s.parent
        return self.module_name(self.module, name)

    def module_name(self, module: Module, name: str) -> Tuple[str, Any]:
        if name in module.imports:
            what = module.imports[name]
            if module.name + "." + name in self.patchable and self.symbol(what)[0] == "function":
                return "patched", (module.name + "." + name, self.symbol(what)[1])
            return ("global", (module, name)) if what[0] == "var" else self.symbol(what)
        if name in module.functions and name not in module.vars:
            return "function", (module, name)
        if name in module.classes:
            return "class", module.classes[name]
        if name in module.vars:
            return "global", (module, name)
        if name in ("__name__", "__file__", "__doc__", "__version__") and name != "__version__":
            return "dunder", name
        return "builtin", name

    def symbol(self, what: Tuple[str, ...]) -> Tuple[str, Any]:
        if what[0] == "module":
            return "module", what[1]
        _, base, name = what
        full = base + "." + name
        if full in self.modules or full in self.native:
            return "module", full
        if base in self.modules:
            return self.module_name(self.modules[base], name)
        if base in self.native:
            return "native", (base, name)
        if base in ("typing", "__future__"):
            return "typing", name
        if self.std_ns(full) in self.rt.namespaces:  # from urllib import parse
            return "module", full
        return "std", (base, name)

    @staticmethod
    def std_ns(module: str) -> str:
        return "TsPy\\" + module.replace(".", "\\")

    # -- modules ------------------------------------------------------------------------------------------

    def translate(self, module: Module) -> str:
        self.module, self.out, self.ind, self.uid = module, [], 0, 0
        self.scope = Scope("module", None, module)
        rel = os.path.relpath(module.path, REPO).replace(os.sep, "/")
        names = sorted(module.vars)
        self.emit("<?php")
        self.emit("// Generated from %s by tools/py2php: change the Python, never this file." % rel)
        self.emit("namespace %s;" % module.ns)
        self.emit("")
        self.emit("use TsPy as P;")
        self.emit("")
        self.emit("final class _G")
        self.emit("{")
        for n in names:
            self.emit("    public static $%s;" % n)
        self.emit("}")
        self.emit("")
        self.block(module.tree.body)
        if module.name in NATIVE_PARTS:
            self.emit("require __DIR__ . '/%s.native.php';" % module.name.split(".")[-1])
        return "\n".join(self.out) + "\n"

    def block(self, body: List[ast.stmt]) -> None:
        for stmt in body:
            if absent(stmt):
                self.emit("throw new P\\ImportError_(%s);" % php_str("No module named '%s'" % absent(stmt)))
                return  # what follows never runs
            self.stmt(stmt)

    # -- statements ------------------------------------------------------------------------------------------

    def stmt(self, node: ast.stmt) -> None:
        method = getattr(self, "s_" + type(node).__name__, None)
        if method is None:
            raise self.fail(node, "statement %s" % type(node).__name__)
        try:
            method(node)
        except Unsupported as exc:  # noted, so that one run lists everything that is missing
            self.errors.append(str(exc))

    def s_Expr(self, node: ast.Expr) -> None:
        if isinstance(node.value, ast.Constant):
            return  # a docstring
        if isinstance(node.value, ast.Yield):
            self.emit("yield %s;" % (self.ex(node.value.value) if node.value.value else "null"))
            return
        self.emit("%s;" % self.ex(node.value))

    def s_Pass(self, node: ast.Pass) -> None:
        pass

    def s_Global(self, node: ast.Global) -> None:
        pass

    def s_Break(self, node: ast.Break) -> None:
        self.emit("break;")

    def s_Continue(self, node: ast.Continue) -> None:
        self.emit("continue;")

    def s_Import(self, node: Any) -> None:
        scope = self.scope
        table = self.module.imports if scope.kind == "module" else scope.symbols
        for name, what in import_names(node, self.module).items():
            entry = table.get(name, what)
            if entry[0] == "var":
                target = self.g(self.module, name) if scope.kind == "module" else var(name)
                if what[0] == "module":
                    self.emit("%s = P\\import_module(%s);" % (target, php_str(what[1])))
                else:
                    self.emit("%s = P\\import_symbol(%s, %s);" % (target, php_str(what[1]), php_str(what[2])))
                continue
            mod = what[1]
            if what[0] == "symbol" and mod + "." + what[2] in (set(self.modules) | self.native):
                mod = mod + "." + what[2]
            if mod in self.modules or mod in self.native:
                self.emit("P\\need(%s);" % php_str(mod))
            elif mod.split(".")[0] in ("typing", "__future__"):
                continue
            else:
                if what[0] == "symbol" and self.std_ns(mod + "." + what[2]) in self.rt.namespaces:
                    mod = mod + "." + what[2]
                if self.std_ns(mod) not in self.rt.namespaces:
                    raise self.fail(node, "module %s is not in the runtime" % mod)
                self.emit("P\\std(%s);" % php_str(mod))

    s_ImportFrom = s_Import

    def s_Return(self, node: ast.Return) -> None:
        fn = self.scope.function()
        if node.value is None:  # a constructor returns nothing (deprecated since PHP 8.6)
            self.emit("return;" if fn.generator or getattr(fn.node, "name", "") == "__init__" else "return null;")
        else:
            self.emit("return %s;" % self.ex(node.value))

    def s_Raise(self, node: ast.Raise) -> None:
        if node.exc is None:
            if not self.exc_stack:
                raise self.fail(node, "raise outside an except block")
            self.emit("throw %s;" % self.exc_stack[-1])
            return
        exc = node.exc
        if isinstance(exc, (ast.Name, ast.Attribute)):
            kind, detail = self.resolve(exc.id) if isinstance(exc, ast.Name) else self.dotted(exc)
            if kind in ("class", "builtin", "std"):
                exc = ast.copy_location(ast.Call(func=exc, args=[], keywords=[]), exc)
        self.emit("throw P\\raising(%s);" % self.ex(exc))

    def s_Assert(self, node: ast.Assert) -> None:
        self.emit("if (!%s) {" % self.cond(node.test))
        self.emit("    throw new P\\AssertionError_(%s);" % (self.ex(node.msg) if node.msg else ""))
        self.emit("}")

    def s_Delete(self, node: ast.Delete) -> None:
        for t in node.targets:
            if isinstance(t, ast.Subscript) and not isinstance(t.slice, ast.Slice):
                self.emit("P\\delidx(%s, %s);" % (self.ex(t.value), self.ex(t.slice)))
            elif isinstance(t, ast.Subscript):
                self.emit("P\\delslice(%s, %s);" % (self.ex(t.value), self.slice_args(t.slice)))
            elif isinstance(t, ast.Name):
                self.emit("unset(%s);" % self.target(t))
            elif isinstance(t, ast.Attribute):
                self.emit("unset(%s->%s);" % (self.ex(t.value), t.attr))
            else:
                raise self.fail(node, "del")

    def s_Assign(self, node: ast.Assign) -> None:
        if self.scope.kind == "class":
            return
        value = node.value
        if len(node.targets) == 1 and isinstance(node.targets[0], (ast.Tuple, ast.List)):
            t = node.targets[0]
            if (isinstance(value, (ast.Tuple, ast.List)) and len(value.elts) == len(t.elts)
                    and not any(isinstance(e, ast.Starred) for e in value.elts + t.elts)
                    and all(isinstance(e, ast.Name) for e in t.elts)):
                self.emit("[%s] = [%s];" % (", ".join(self.target(e) for e in t.elts), ", ".join(str(self.ex(e)) for e in value.elts)))
                return
            self.unpack(t, str(self.ex(value)))
            return
        if len(node.targets) == 1:
            self.store(node.targets[0], str(self.ex(value)))
            return
        tmp = self.temp()
        self.emit("%s = %s;" % (tmp, self.ex(value)))
        for t in node.targets:
            self.store(t, tmp)

    def s_AnnAssign(self, node: ast.AnnAssign) -> None:
        if node.value is not None:
            self.store(node.target, str(self.ex(node.value)))

    def store(self, target: ast.expr, code: str) -> None:
        if isinstance(target, (ast.Tuple, ast.List)):
            self.unpack(target, code)
        elif isinstance(target, ast.Subscript):
            if isinstance(target.slice, ast.Slice):
                self.emit("P\\setslice(%s, %s, %s);" % (self.ex(target.value), self.slice_args(target.slice), code))
            else:
                self.emit("P\\setidx(%s, %s, %s);" % (self.ex(target.value), self.ex(target.slice), code))
        elif isinstance(target, ast.Attribute) and target.attr in self.class_attrs and self.dotted(target.value)[0] in ("expr", "local", "global"):
            self.emit("P\\setattr_(%s, %s, %s);" % (self.ex(target.value), php_str(target.attr), code))
        else:
            self.emit("%s = %s;" % (self.target(target), code))

    def target(self, t: ast.expr) -> str:
        """An assignable PHP expression for a name or attribute."""
        if isinstance(t, ast.Name):
            kind, detail = self.resolve(t.id)
            if kind == "local":
                return var(t.id)
            if kind == "global":
                return self.g(detail[0], detail[1])
            raise self.fail(t, "assignment to %s (%s)" % (t.id, kind))
        if isinstance(t, ast.Attribute):
            kind, detail = self.dotted(t.value)
            if kind == "module" and detail in self.modules:
                m = self.modules[detail]
                if t.attr in m.functions:
                    self.patchable.add(detail + "." + t.attr)
                    return "P\\Patch::$fn[%s]" % php_str(detail + "." + t.attr)
                return self.g(m, t.attr)
            if kind in ("class", "cls"):
                return ("static" if kind == "cls" else self.class_ref(detail)) + "::$" + t.attr
            return "%s->%s" % (self.obj(t.value), t.attr)
        raise self.fail(t, "assignment to %s" % type(t).__name__)

    def unpack(self, target: Any, code: str) -> None:
        star = next((i for i, e in enumerate(target.elts) if isinstance(e, ast.Starred)), None)
        n = len(target.elts)
        call = "P\\unpack(%s, %d%s)" % (code, n, "" if star is None else ", %d" % star)
        if all(isinstance(e, (ast.Name, ast.Attribute)) or isinstance(e, ast.Starred) for e in target.elts):
            self.emit("[%s] = %s;" % (", ".join(self.target(e.value if isinstance(e, ast.Starred) else e) for e in target.elts), call))
            return
        tmp = self.temp()
        self.emit("%s = %s;" % (tmp, call))
        for i, e in enumerate(target.elts):
            self.store(e.value if isinstance(e, ast.Starred) else e, "%s[%d]" % (tmp, i))

    def s_AugAssign(self, node: ast.AugAssign) -> None:
        op = type(node.op)
        inplace = {ast.Add: "iadd", ast.BitOr: "ior", ast.Sub: "isub", ast.BitAnd: "iand"}.get(op, BINOPS.get(op))
        value = self.ex(node.value)

        def combine(cur: str) -> str:
            if op in (ast.Add, ast.Sub, ast.Mult) and value.typ in NUMERIC and isinstance(node.value, ast.Constant):
                return "P\\n(%s) %s %s" % (cur, {ast.Add: "+", ast.Sub: "-", ast.Mult: "*"}[op], value)
            if op is ast.Add and value.typ == "str":
                return "%s . %s" % (cur, value)
            return "P\\%s(%s, %s)" % (inplace, cur, value)

        t = node.target
        if isinstance(t, ast.Subscript):
            o, k = self.temp(), self.temp()
            self.emit("%s = %s;" % (o, self.ex(t.value)))
            self.emit("%s = %s;" % (k, self.ex(t.slice)))
            self.emit("P\\setidx(%s, %s, %s);" % (o, k, combine("P\\idx(%s, %s)" % (o, k))))
        else:
            place = self.target(t)
            self.emit("%s = %s;" % (place, combine(place)))

    def s_If(self, node: ast.If) -> None:
        t = node.test
        if (self.scope.kind == "module" and isinstance(t, ast.Compare) and isinstance(t.left, ast.Name) and t.left.id == "__name__"):
            return
        if isinstance(t, ast.Name) and t.id == "TYPE_CHECKING":
            self.block(node.orelse)
            return
        self.emit("if (%s) {" % self.cond(node.test))
        self.inner(node.body)
        orelse = node.orelse
        while len(orelse) == 1 and isinstance(orelse[0], ast.If):
            self.emit("} elseif (%s) {" % self.cond(orelse[0].test))
            self.inner(orelse[0].body)
            orelse = orelse[0].orelse
        if orelse:
            self.emit("} else {")
            self.inner(orelse)
        self.emit("}")

    def inner(self, body: List[ast.stmt]) -> None:
        self.ind += 1
        self.block(body)
        self.ind -= 1

    def s_While(self, node: ast.While) -> None:
        if node.orelse:
            raise self.fail(node, "while-else")
        self.emit("while (%s) {" % self.cond(node.test))
        self.inner(node.body)
        self.emit("}")

    def loop_head(self, target: ast.expr, it: ast.expr) -> Tuple[str, Optional[Tuple[ast.expr, str]]]:
        """The `foreach (...)` text, and (target, temporary) when the target must be unpacked in the body."""
        if (isinstance(it, ast.Call) and isinstance(it.func, ast.Attribute) and it.func.attr == "items" and not it.args and not it.keywords
                and isinstance(target, ast.Tuple) and len(target.elts) == 2 and all(isinstance(e, ast.Name) for e in target.elts)):
            k, v = (self.target(e) for e in target.elts)
            return "foreach (P\\kv(%s) as %s => %s)" % (self.ex(it.func.value), k, v), None
        src = self.iter(it)
        if isinstance(target, ast.Name):
            return "foreach (%s as %s)" % (src, self.target(target)), None
        tmp = self.temp()
        return "foreach (%s as %s)" % (src, tmp), (target, tmp)

    def iter(self, node: ast.expr) -> str:
        e = self.ex(node)
        if e.typ == "gen":
            return str(e)
        return "P\\iter(%s)" % e

    def s_For(self, node: ast.For) -> None:
        if node.orelse:
            raise self.fail(node, "for-else")
        if isinstance(node.iter, ast.Name):  # a list growing while it is walked: PHP would walk a copy
            for n in ast.walk(ast.Module(body=node.body, type_ignores=[])):
                if (isinstance(n, ast.Call) and isinstance(n.func, ast.Attribute) and isinstance(n.func.value, ast.Name)
                        and n.func.value.id == node.iter.id and n.func.attr in ("append", "extend", "insert")):
                    raise self.fail(n, "a list extended while it is iterated")
        head, unpack = self.loop_head(node.target, node.iter)
        self.emit(head + " {")
        self.ind += 1
        if unpack:
            self.unpack(unpack[0], unpack[1])
        self.block(node.body)
        self.ind -= 1
        self.emit("}")

    def s_With(self, node: ast.With) -> None:
        self.with_items(node, list(node.items))

    def with_items(self, node: ast.With, items: List[ast.withitem]) -> None:
        if not items:
            self.block(node.body)
            return
        item = items.pop(0)
        self.uid += 1
        cm, err = "$_cm%d" % self.uid, "$_e%d" % self.uid
        self.emit("%s = %s;" % (cm, self.ex(item.context_expr)))
        enter = "%s->__enter__()" % cm
        if item.optional_vars is not None:
            self.store(item.optional_vars, enter)
        else:
            self.emit(enter + ";")
        self.emit("%s = null;" % err)
        self.emit("try {")
        self.ind += 1
        self.with_items(node, items)
        self.ind -= 1
        self.emit("} catch (\\Throwable %s) {" % err)
        self.emit("    P\\with_error(%s, %s);" % (cm, err))
        self.emit("} finally {")
        self.emit("    if (%s === null) {" % err)
        self.emit("        %s->__exit__(null, null, null);" % cm)
        self.emit("    }")
        self.emit("}")

    def s_Try(self, node: ast.Try) -> None:
        nested = bool(node.finalbody and node.orelse)
        ok = None
        if nested:
            self.emit("try {")
            self.ind += 1
        if node.orelse:
            ok = self.temp()
            self.emit("%s = false;" % ok)
        if node.handlers or not nested:
            self.emit("try {")
            self.inner(node.body)
            if ok:
                self.emit("    %s = true;" % ok)
            catch_all = False
            if any(self.catch_types(h.type)[0] == [] for h in node.handlers):
                self.dynamic_handlers(node.handlers)
                node = ast.copy_location(ast.Try(body=node.body, handlers=[], orelse=node.orelse, finalbody=node.finalbody), node)
            for h in node.handlers:
                self.uid += 1
                name = var(h.name) if h.name and self.scope.kind != "module" else "$_x%d" % self.uid
                types, broad = self.catch_types(h.type)
                self.emit("} catch (%s %s) {" % (" | ".join(types), name))
                self.ind += 1
                if broad:  # `except Exception` lets SystemExit and the like through, unless they are named next to it
                    too = [t for n in (h.type.elts if isinstance(h.type, ast.Tuple) else []) for t in self.catch_types(n)[0] if t != "\\Throwable"]
                    self.emit("P\\not_exit(%s);" % ", ".join([name] + [t + "::class" for t in dict.fromkeys(too)]))
                self.emit("P\\Exc::$cur = %s;" % name)
                if h.name and self.scope.kind == "module":
                    self.emit("%s = %s;" % (self.g(self.module, h.name), name))
                self.exc_stack.append(name)
                self.block(h.body)
                self.exc_stack.pop()
                self.ind -= 1
                catch_all = catch_all or types == ["\\Throwable"]
        if node.finalbody and not nested:
            self.emit("} finally {")
            self.inner(node.finalbody)
        self.emit("}")
        if ok:
            self.emit("if (%s) {" % ok)
            self.inner(node.orelse)
            self.emit("}")
        if nested:
            self.ind -= 1
            self.emit("} finally {")
            self.inner(node.finalbody)
            self.emit("}")

    def dynamic_handlers(self, handlers: List[ast.ExceptHandler]) -> None:
        """Handlers of which one names its types in a variable: tested one after the other."""
        exc = self.temp()
        self.emit("} catch (\\Throwable %s) {" % exc)
        self.ind += 1
        self.emit("P\\Exc::$cur = %s;" % exc)
        for i, h in enumerate(handlers):
            test = "P\\isinstance_(%s, %s)" % (exc, self.ex(h.type)) if h.type else "true"
            self.emit("%s (%s) {" % ("} elseif" if i else "if", test))
            self.ind += 1
            if h.name:
                self.emit("%s = %s;" % (var(h.name) if self.scope.kind != "module" else self.g(self.module, h.name), exc))
            self.exc_stack.append(exc)
            self.block(h.body)
            self.exc_stack.pop()
            self.ind -= 1
        self.emit("} else {")
        self.emit("    throw %s;" % exc)
        self.emit("}")
        self.ind -= 1

    def catch_types(self, node: Optional[ast.expr]) -> Tuple[List[str], bool]:
        if node is None:
            return ["\\Throwable"], False
        nodes = node.elts if isinstance(node, ast.Tuple) else [node]
        out: List[str] = []
        for n in nodes:
            kind, detail = self.resolve(n.id) if isinstance(n, ast.Name) else self.dotted(n)
            if kind == "builtin" and detail == "BaseException":
                return ["\\Throwable"], False
            if kind == "builtin" and detail == "Exception":
                return ["\\Throwable"], True
            if kind == "builtin" and detail in EXCEPTIONS:
                out += [self.exc_class(detail)] + CATCH_ALSO.get(detail, [])
            elif kind == "class":
                out.append(self.class_ref(detail))
            elif kind == "std":
                out.append(self.std_class(detail[0], detail[1], n))
            elif kind == "native":
                out.append("\\" + self.native_ns(detail[0]) + "\\" + detail[1])
            elif kind == "global" and isinstance(detail[0].constants.get(detail[1]), ast.Tuple):  # a module's own list of errors
                here, self.module = self.module, detail[0]
                scope, self.scope = self.scope, Scope("module", None, detail[0])
                try:
                    types, broad = self.catch_types(detail[0].constants[detail[1]])
                finally:
                    self.module, self.scope = here, scope
                if types == ["\\Throwable"]:
                    return types, broad
                out += types
            else:
                return [], False  # only known at run time
        return list(dict.fromkeys(out)), False

    @staticmethod
    def exc_class(name: str) -> str:
        return "P\\" + {"IOError": "OSError", "ModuleNotFoundError": "ImportError"}.get(name, name) + "_"

    @staticmethod
    def native_ns(module: str) -> str:
        return "Tidesight\\" + "\\".join(module.split(".")[1:])

    def std_class(self, module: str, name: str, node: ast.AST) -> str:
        full = self.std_ns(module) + "\\" + name
        for candidate in (full, full + "_"):
            if candidate in self.rt.classes:
                return "\\" + candidate
        raise self.fail(node, "no class %s.%s in the runtime" % (module, name))

    # -- functions and classes ---------------------------------------------------------------------------------

    def params(self, fn: Any, skip_first: bool, prologue: List[str]) -> str:
        sig = sig_of(fn, self.module, skip_first)
        out = []
        optional = False
        for p in sig.params:
            name = var(p.name)
            if p.kind == "star":
                out.append("..." + name)
                prologue.append("%s = new P\\PyTuple(%s);" % (name, name))
            elif p.kind == "kw":
                out.append("$_kw = null")  # the name callkw() looks for
                prologue.append("%s = $_kw ?? new P\\PyDict();" % name)
                optional = True
            elif p.kind == "kwonly" and sig.has("star"):  # f(*args, key=None): $_k_ keeps values without a name out of it
                const = self.const_default(p.default) if p.default is not None else None
                out.append("$_k_%s = %s" % (p.name, const or "P\\DEF"))
                prologue.append("%s = $_k_%s;" % (name, p.name) if const or p.default is None else
                                "%s = $_k_%s === P\\DEF ? %s : $_k_%s;" % (name, p.name, self.outer(p.default), p.name))
                optional = True
            elif p.default is None and p.kind == "pos" and not optional:
                out.append(name)
            elif p.default is None:
                out.append("%s = P\\DEF" % name)  # keyword-only and required: given at every call
            else:
                const = self.const_default(p.default)
                if const is None and isinstance(p.default, ast.Name) and self.resolve(p.default.id)[0] == "local":
                    out.append("%s = P\\DEF" % name)  # see frozen_defaults()
                elif const is None:
                    out.append("%s = P\\DEF" % name)
                    prologue.append("if (%s === P\\DEF) {" % name)
                    prologue.append("    %s = %s;" % (name, self.outer(p.default)))
                    prologue.append("}")
                else:
                    out.append("%s = %s" % (name, const))
                optional = True
        return ", ".join(out)

    def outer(self, node: ast.expr) -> str:
        """A default value, evaluated where the function is defined (the module, for functions and methods)."""
        scope, self.scope = self.scope, Scope("module", None, self.module)
        try:
            return str(self.ex(node))
        finally:
            self.scope = scope

    def const_default(self, node: Any) -> Optional[str]:
        if isinstance(node, str):
            return node
        if isinstance(node, ast.Constant) and not isinstance(node.value, bytes):
            return str(self.ex(node))
        if isinstance(node, ast.UnaryOp) and isinstance(node.op, ast.USub) and isinstance(node.operand, ast.Constant):
            return "-" + str(self.ex(node.operand))
        return None

    def body_of(self, fn: Any, scope: Scope, prologue: List[str]) -> List[str]:
        """The lines of a function's body, translated in `scope`."""
        saved, ind, exc = self.out, self.ind, self.exc_stack
        self.out, self.exc_stack = [], []
        prev, self.scope = self.scope, scope
        self.ind = ind + 1
        try:
            for line in prologue:
                self.emit(line)
            self.block(fn.body)
            if scope.generator and not self.out:
                self.emit("yield from [];")
            return self.out
        finally:
            self.out, self.ind, self.exc_stack, self.scope = saved, ind, exc, prev

    def new_scope(self, fn: Any, kind: str, parent: Scope, cls: Optional[ClassInfo] = None) -> Scope:
        scope = Scope(kind, parent, self.module, cls)
        for a in list(fn.args.posonlyargs) + list(fn.args.args) + list(fn.args.kwonlyargs) + [x for x in (fn.args.vararg, fn.args.kwarg) if x]:
            scope.locals.add(a.arg)
        scope.node = fn
        collect_locals(fn.body, scope, self.module)
        return scope

    def decorators(self, fn: ast.FunctionDef) -> List[Tuple[str, Any]]:
        out = []
        for d in fn.decorator_list:
            text = ast.unparse(d)
            if text in ("staticmethod", "classmethod", "property"):
                out.append((text, None))
            elif text in ("contextlib.contextmanager", "contextmanager"):
                out.append(("contextmanager", None))
            elif isinstance(d, ast.Call) and ast.unparse(d.func) in ("lru_cache", "functools.lru_cache"):
                size = d.keywords[0].value if d.keywords else (d.args[0] if d.args else ast.Constant(value=128))
                out.append(("lru_cache", size))
            else:
                raise self.fail(fn, "decorator @%s" % text)
        return out

    def s_FunctionDef(self, fn: ast.FunctionDef) -> None:
        if self.scope.kind != "module":
            self.nested_function(fn)
            return
        if fn.name in NATIVE_PARTS.get(self.module.name, ()):
            return
        decorators = self.decorators(fn)
        name = fn_name(fn.name)
        full = self.module.name + "." + fn.name
        scope = self.new_scope(fn, "function", self.scope)
        prologue: List[str] = []
        params = self.params(fn, False, prologue)
        body = self.body_of(fn, scope, prologue)
        self.emit("// line %d" % fn.lineno)
        self.wrap_function("function %s" % name, name, params, body, decorators, "\\%s\\" % self.module.ns, patch=full if full in self.patchable else None)

    def wrap_function(self, head: str, name: str, params: str, body: List[str], decorators: List[Tuple[str, Any]], prefix: str,
                      patch: Optional[str] = None) -> None:
        kinds = dict(decorators)
        inner = name
        if patch and head.startswith("function"):  # a test replaces it: the real one gets a name of its own
            self.emit("%s(%s)" % (head, params))
            self.emit("{")
            self.patch_lines(patch)
            self.emit("    return _real_%s(...\\func_get_args());" % patch.split(".")[-1])
            self.emit("}")
            self.emit("")
            name = inner = "_real_" + patch.split(".")[-1]
            head, patch = "function " + name, None
        if "contextmanager" in kinds or "lru_cache" in kinds:
            inner = "_raw_" + name
            forward = "...\\func_get_args()"
            self.emit("%s(%s)" % (head, params))
            self.emit("{")
            if patch:
                self.patch_lines(patch)
            if "contextmanager" in kinds:
                self.emit("    return new P\\GeneratorContext(%s%s(%s));" % (prefix, inner, forward))
            else:
                self.emit("    static $cache;")
                self.emit("    $cache = $cache ?? P\\lru(%s, %s);" % (php_str(prefix + inner), self.outer(kinds["lru_cache"])))
                self.emit("    return $cache->call(\\func_get_args());")
            self.emit("}")
            self.emit("")
            head = head.replace(name, inner, 1) if head.endswith(name) else head
            patch = None
        self.emit("%s(%s)" % (head, params))
        self.emit("{")
        if patch:
            self.patch_lines(patch, "$this, ")
        if name in self.replaced_methods and prefix == "$this->":
            self.emit("    if (($_p = P\\Patch::of($this, %s)) !== null) {" % php_str(name))
            self.emit("        return $_p(...\\func_get_args());")
            self.emit("    }")
        self.out += body
        self.emit("}")
        self.emit("")

    def patch_lines(self, full: str, first: str = "") -> None:
        self.emit("    if (isset(P\\Patch::$fn[%s])) {" % php_str(full))
        self.emit("        return (P\\Patch::$fn[%s])(%s...\\func_get_args());" % (php_str(full), first))
        self.emit("    }")

    def nested_function(self, fn: ast.FunctionDef) -> None:
        if fn.decorator_list:
            raise self.fail(fn, "decorated nested function")
        scope = self.new_scope(fn, "nested", self.scope)
        prologue: List[str] = []
        params = self.params_nested(fn, prologue)
        prologue += self.frozen_defaults(fn.args, scope)
        body = self.body_of(fn, scope, prologue)
        captured = sorted(scope.captures)
        use = " use (%s)" % ", ".join("&" + var(c) for c in captured) if captured else ""
        self.emit("%s = function (%s)%s {" % (var(fn.name), params, use))
        self.out += body
        self.emit("};")

    def params_nested(self, fn: ast.FunctionDef, prologue: List[str]) -> str:
        for d in fn.args.defaults + [x for x in fn.args.kw_defaults if x]:
            if self.const_default(d) is None and not isinstance(d, (ast.Tuple, ast.Name)):
                raise self.fail(fn, "a nested function's default value")
        return self.params(fn, False, prologue)

    def frozen_defaults(self, args: ast.arguments, scope: Scope) -> List[str]:
        """Defaults such as `x=x` freeze a value when the function is made: kept in a variable of their own.
        Returns the lines that put it in the parameter; the variable counts as captured by `scope`."""
        lines = []
        pairs = list(zip(args.args[len(args.args) - len(args.defaults):], args.defaults)) + list(zip(args.kwonlyargs, args.kw_defaults))
        for a, d in pairs:
            if isinstance(d, ast.Name) and self.resolve(d.id)[0] == "local":
                kept = self.temp()
                self.emit("%s = %s;" % (kept, var(d.id)))
                scope.captures.add(kept[1:])
                lines.append("if (%s === P\\DEF) { %s = %s; }" % (var(a.arg), var(a.arg), kept))
        return lines

    def s_ClassDef(self, node: ast.ClassDef) -> None:
        if self.scope.kind != "module":
            raise self.fail(node, "a class inside a function (move it to the module)")
        info = self.module.classes[node.name]
        if any(isinstance(b, ast.Name) and b.id == "Protocol" for b in node.bases):
            return
        base = self.base_class(info)
        self.emit("#[\\AllowDynamicProperties]")
        self.emit("class %s%s" % (node.name, " extends " + base if base else ""))
        self.emit("{")
        self.ind += 1
        declared: Set[str] = set()
        for name in sorted(info.instance - set(info.attrs) - info.properties - {f for f, _ in info.fields}):
            if not self.inherits_attr(info, name):
                self.emit("public $%s;" % name)
        for name in sorted(info.attrs):
            if name in info.instance:
                self.emit("public $%s;" % name)
            else:
                self.emit("public static $%s;" % name)
                declared.add(name)
        if info.namedtuple:
            self.namedtuple(info)
        mixed = [n for n in info.attrs if n in info.instance]
        for name, fn in info.methods.items():
            self.method(info, name, fn, mixed)
        if mixed and "__init__" not in info.methods:
            raise self.fail(node, "class attributes %s also set on instances, without __init__" % mixed)
        if info.properties or info.methods or info.attrs:
            props = ", ".join("%s => true" % php_str(p) for p in sorted(info.properties))
            self.emit("public function __get($name)")
            self.emit("{")
            if props:
                self.emit("    static $props = [%s];" % props)
                self.emit("    if (isset($props[$name])) {")
                self.emit("        return $this->{'_get_' . $name}();")
                self.emit("    }")
            if declared:  # a class attribute read through an instance
                self.emit("    static $shared = [%s];" % ", ".join("%s => true" % php_str(n) for n in sorted(declared)))
                self.emit("    if (isset($shared[$name])) {")
                self.emit("        return static::$$name;")
                self.emit("    }")
            if "__getattr__" in info.methods:
                self.emit("    return $this->__getattr__($name);")
                self.emit("}")
                self.emit("public function __call($name, $args)")
                self.emit("{")
                self.emit("    return ($this->__getattr__($name))(...$args);")
                self.emit("}")
            else:
                self.emit("    return %s;" % ("parent::__get($name)" if self.has_get(info) else "P\\missing_attr($this, $name)"))
                self.emit("}")
        self.ind -= 1
        self.emit("}")
        for name in sorted(declared):
            self.emit("%s::$%s = %s;" % (node.name, name, self.class_value(info, name)))
        self.emit("")

    def class_value(self, info: ClassInfo, name: str) -> str:
        """A class attribute's value, where names may be the class's earlier attributes."""
        scope = Scope("classbody", self.scope, self.module)
        value = info.attrs[name]
        renamed = _ClassNames(info).visit(ast.parse(ast.unparse(value), mode="eval").body)
        ast.fix_missing_locations(renamed)
        prev, self.scope = self.scope, scope
        try:
            return str(self.ex(renamed))
        finally:
            self.scope = prev

    def has_get(self, info: ClassInfo) -> bool:
        for b in info.node.bases:
            kind, detail = self.resolve(b.id) if isinstance(b, ast.Name) else self.dotted(b)
            if kind == "class":
                return True
            if kind == "builtin" and (detail in EXCEPTIONS or detail == "NamedTuple"):
                return True
            if kind == "typing" and detail == "NamedTuple":
                return True
        return False

    def inherits_attr(self, info: ClassInfo, name: str) -> bool:
        for b in info.node.bases:
            kind, detail = self.resolve(b.id) if isinstance(b, ast.Name) else self.dotted(b)
            if kind == "class" and (name in detail.instance or name in detail.attrs or self.inherits_attr(detail, name)):
                return True
        return False

    def base_class(self, info: ClassInfo) -> Optional[str]:
        bases = [b for b in info.node.bases if ast.unparse(b) not in ("object", "Generic")]
        if not bases:
            return None
        if len(bases) > 1:
            raise self.fail(info.node, "several base classes")
        b = bases[0]
        kind, detail = self.resolve(b.id) if isinstance(b, ast.Name) else self.dotted(b)
        if kind == "typing" and detail == "NamedTuple":
            return "P\\NamedTuple"
        if kind == "class":
            return self.class_ref(detail)
        if kind == "builtin" and detail in EXCEPTIONS:
            return self.exc_class(detail)
        if kind == "builtin" and detail in ("list", "dict", "tuple", "set"):
            return "P\\" + {"list": "PyList", "dict": "PyDict", "tuple": "PyTuple", "set": "PySet"}[detail]
        if kind == "std":
            return self.std_class(detail[0], detail[1], b)
        raise self.fail(info.node, "base class %s" % ast.unparse(b))

    def namedtuple(self, info: ClassInfo) -> None:
        for f, _ in info.fields:
            self.emit("public $%s;" % f)
        self.emit("const FIELDS = [%s];" % ", ".join(php_str(f) for f, _ in info.fields))
        self.emit("public function __construct(%s)" % ", ".join(
            "$" + f + ("" if d is None else " = " + (self.const_default(d) or "P\\DEF")) for f, d in info.fields))
        self.emit("{")
        for f, d in info.fields:
            if d is not None and self.const_default(d) is None:
                self.emit("    if ($%s === P\\DEF) {" % f)
                self.emit("        $%s = %s;" % (f, self.outer(d)))
                self.emit("    }")
        for f, _ in info.fields:
            self.emit("    $this->%s = $%s;" % (f, f))
        self.emit("    $this->a = [%s];" % ", ".join("$" + f for f, _ in info.fields))
        self.emit("}")

    def method(self, info: ClassInfo, name: str, fn: ast.FunctionDef, mixed: List[str]) -> None:
        kinds = dict(self.decorators(fn))
        static = "staticmethod" in kinds
        scope = self.new_scope(fn, "function", self.scope, info)
        prologue: List[str] = []
        first = None if static else fn.args.args[0].arg
        if first:
            scope.locals.discard(first)
            if "classmethod" in kinds:
                scope.cls_name = first
            else:
                scope.self_name = first
        params = self.params(fn, not static, prologue)
        if name == "__init__":
            prologue += ["$this->%s = %s;" % (a, self.outer(info.attrs[a])) for a in mixed]
        body = self.body_of(fn, scope, prologue)
        php = {"__init__": "__construct", "__call__": "__invoke"}.get(name, "_get_" + name if "property" in kinds else name)
        head = "public %sfunction %s" % ("static " if static or "classmethod" in kinds else "", php)
        self.emit("// line %d" % fn.lineno)
        rest = [(k, v) for k, v in kinds.items() if k in ("contextmanager", "lru_cache")]
        if any(k == "lru_cache" for k, _ in rest):
            raise self.fail(fn, "a cached method")
        prefix = "static::" if static or "classmethod" in kinds else "$this->"
        full = "%s.%s.%s" % (self.module.name, info.name, name)
        self.wrap_function(head, php, params, body, rest, prefix, full if full in self.patchable else None)

    # -- expressions ------------------------------------------------------------------------------------------------

    def ex(self, node: Optional[ast.expr]) -> Ex:
        if node is None:
            return Ex("null", "none", True)
        method = getattr(self, "e_" + type(node).__name__, None)
        if method is None:
            raise self.fail(node, "expression %s" % type(node).__name__)
        return method(node)

    def cond(self, node: ast.expr) -> str:
        """`node` as a PHP condition with Python's idea of truth."""
        if isinstance(node, ast.BoolOp):
            return "(" + (" && " if isinstance(node.op, ast.And) else " || ").join(self.cond(v) for v in node.values) + ")"
        if isinstance(node, ast.UnaryOp) and isinstance(node.op, ast.Not):
            return "!" + self.cond(node.operand)
        e = self.ex(node)
        if e.typ == "bool":
            return str(e) if e.atom else "(%s)" % e
        return "P\\t(%s)" % e

    def obj(self, node: ast.expr) -> str:
        """`node` ready to be followed by `->`."""
        e = self.ex(node)
        return str(e) if e.atom or re.fullmatch(r"\$?[\w\\:$>-]+(\(.*\))?", str(e)) and not str(e).startswith("new ") else "(%s)" % e

    def e_Constant(self, node: ast.Constant) -> Ex:
        v = node.value
        if v is None:
            return Ex("null", "none", True)
        if v is True or v is False:
            return Ex("true" if v else "false", "bool", True)
        if isinstance(v, int):
            if abs(v) >= 2 ** 63:
                return Ex(repr(float(v)), "float", True)
            return Ex(str(v), "int", True)
        if isinstance(v, float):
            if v in (float("inf"), float("-inf")):
                return Ex("INF" if v > 0 else "-INF", "float", True)
            return Ex(repr(v), "float", True)
        if isinstance(v, str):
            return Ex(php_str(v), "str", True)
        if isinstance(v, bytes):
            return Ex("P\\b(%s)" % php_bytes(v), "bytes", True)
        if v is Ellipsis:
            return Ex("null", "none", True)
        raise self.fail(node, "constant %r" % (v,))

    def e_Name(self, node: ast.Name) -> Ex:
        kind, detail = self.resolve(node.id)
        if kind == "self":
            return Ex("$this", None, True)
        if kind == "cls":
            return Ex("P\\cls(static::class)", None, True)
        if kind == "local":
            return Ex(var(node.id), None, True)
        return self.value_of(kind, detail, node)

    def value_of(self, kind: str, detail: Any, node: ast.AST) -> Ex:
        """A module-level thing used as a value."""
        if kind == "global":
            return Ex(self.g(*detail), None, True)
        if kind == "function":
            m, name = detail
            if m.name + "." + name in self.patchable:  # what it is now, not what it will be replaced with
                return Ex("P\\Patch::now(%s, %s)" % (php_str(m.name + "." + name), php_str("\\" + m.ns + "\\_real_" + name)), "callable", True)
            return Ex(php_str("\\" + m.ns + "\\" + fn_name(name)), "callable", True)
        if kind == "patched":
            return Ex("P\\Patch::now(%s, %s)" % (php_str(detail[0]), php_str("\\" + detail[1][0].ns + "\\" + fn_name(detail[1][1]))), "callable", True)
        if kind == "class":
            return Ex("P\\cls(%s)" % php_str("\\" + detail.module.ns + "\\" + detail.name), None, True)
        if kind == "builtin":
            if detail in BUILTIN_TYPES:
                return Ex("P\\typ(%s)" % php_str(detail), None, True)
            if detail in EXCEPTIONS:
                return Ex("P\\cls(%s)" % php_str("\\TsPy" + self.exc_class(detail)[1:]), None, True)
            for candidate in (detail + "_", detail):
                if "TsPy\\" + candidate in self.rt.functions:
                    return Ex(php_str("\\TsPy\\" + candidate), "callable", True)
            raise self.fail(node, "unknown name %s" % detail)
        if kind == "dunder":
            return Ex(php_str(self.module.name) if detail == "__name__" else "__FILE__" if detail == "__file__" else "null", "str", True)
        if kind == "std":
            return self.std_value(detail[0], detail[1], node)
        if kind == "native":
            ns = self.native_ns(detail[0])
            if ns + "\\" + detail[1] in self.rt.functions:
                return Ex(php_str("\\" + ns + "\\" + detail[1]), "callable", True)
            if ns + "\\" + detail[1] in self.rt.classes:
                return Ex("P\\cls(%s)" % php_str("\\" + ns + "\\" + detail[1]), None, True)
            return Ex("\\%s\\_G::$%s" % (ns, detail[1]), None, True)
        if kind == "module":
            return Ex("P\\module(%s)" % php_str(detail), None, True)
        if kind == "typing":
            real = {"Mapping": "dict", "Dict": "dict", "MutableMapping": "dict", "List": "list", "Tuple": "tuple", "Set": "set"}.get(detail)
            return Ex("P\\typ(%s)" % php_str(real), None, True) if real else Ex("null", "none", True)
        raise self.fail(node, "value of %s %s" % (kind, detail))

    def std_value(self, module: str, name: str, node: ast.AST) -> Ex:
        ns = self.std_ns(module)
        for candidate in (name, name + "_"):
            if ns + "\\" + candidate in self.rt.functions:
                return Ex(php_str("\\" + ns + "\\" + candidate), "callable", True)
            if ns + "\\" + candidate in self.rt.classes:
                return Ex("P\\cls(%s)" % php_str("\\" + ns + "\\" + candidate), None, True)
        if ns + "\\" + name in self.rt.statics:
            return Ex("\\%s\\_G::$%s" % (ns, name), None, True)
        raise self.fail(node, "%s.%s is not in the runtime" % (module, name))

    def dotted(self, node: ast.expr) -> Tuple[str, Any]:
        """What `a.b.c` names when it is a module, or something of a module or class; ("expr", None) otherwise."""
        if isinstance(node, ast.Name):
            return self.resolve(node.id)
        if isinstance(node, ast.Attribute):
            kind, detail = self.dotted(node.value)
            if kind == "module":
                full = detail + "." + node.attr
                if full in self.modules or full in self.native:
                    return "module", full
                if detail in self.modules:
                    return self.module_name(self.modules[detail], node.attr)
                if detail in self.native:
                    return "native", (detail, node.attr)
                if self.std_ns(full) in self.rt.namespaces and not self.std_ns(detail) + "\\" + node.attr in self.rt.functions:
                    return "module", full
                return "std", (detail, node.attr)
        return "expr", None

    def e_Attribute(self, node: ast.Attribute) -> Ex:
        kind, detail = self.dotted(node)
        if kind != "expr":
            return self.value_of(kind, detail, node)
        owner, info = self.dotted(node.value)
        name = node.attr
        if owner == "class" or owner == "cls":
            target = info if owner == "class" else self.scope.cls
            if name == "__name__":
                return Ex(php_str(target.name), "str", True)
            if name in self.all_methods(target):
                if owner == "class" and not any(name in c.static | c.classm for c in self.hierarchy(target)):  # called with the object first
                    return Ex("P\\unbound(%s, %s)" % (php_str("\\" + target.module.ns + "\\" + target.name), php_str(name)), "callable", True)
                return Ex("[%s, %s]" % (php_str("\\" + target.module.ns + "\\" + target.name), php_str(name)), "callable")
            return Ex("%s::$%s" % ("static" if owner == "cls" else self.class_ref(info), name), None, True)
        if owner == "self":
            cls = self.scope.cls
            if name == "__class__":
                return Ex("P\\cls(static::class)", None, True)
            if name in self.all_methods(cls) and name not in self.all_properties(cls):
                return Ex("P\\bound($this, %s)" % php_str(name), "callable", True)
            where = self.class_attr(cls, name)
            if where:
                return Ex("static::$%s" % name, None, True)
            return Ex("$this->%s" % name, None, True)
        if owner == "std" or owner == "builtin":  # datetime.max, dict.fromkeys (as a value)
            if owner == "std" and name != "__name__":
                cls_name = self.std_class(info[0], info[1], node)[1:]
                if name in self.rt.classes[cls_name]:
                    return Ex("[%s, %s]" % (php_str("\\" + cls_name), php_str(name)), "callable")
                return Ex("\\%s::$%s" % (cls_name, name), None, True)
        if name == "__name__" or name == "__qualname__":
            return Ex("P\\name_of(%s)" % self.ex(node.value), "str", True)
        if name == "__class__":
            return Ex("P\\type_(%s)" % self.ex(node.value), None, True)
        obj = self.obj(node.value)
        known_method = name in self.methods or name in self.rt_methods or name in STR_METHODS
        if known_method and name not in self.attr_names:
            return Ex("P\\getattr_(%s, %s)" % (self.ex(node.value), php_str(name)), None, True)
        return Ex("%s->%s" % (obj, name), None, True)

    def all_methods(self, info: Optional[ClassInfo]) -> Set[str]:
        return set().union(*[set(c.methods) for c in self.hierarchy(info)]) if info else set()

    def all_properties(self, info: Optional[ClassInfo]) -> Set[str]:
        return set().union(*[c.properties for c in self.hierarchy(info)]) if info else set()

    def hierarchy(self, info: Optional[ClassInfo]) -> List[ClassInfo]:
        out = []
        while info is not None:
            out.append(info)
            nxt = None
            for b in info.node.bases:
                kind, detail = self.module_name(info.module, b.id) if isinstance(b, ast.Name) else self.dotted(b)
                if kind == "class":
                    nxt = detail
            info = nxt
        return out

    def class_attr(self, info: Optional[ClassInfo], name: str) -> bool:
        """A class attribute never set on an instance."""
        chain = self.hierarchy(info)
        return any(name in c.attrs for c in chain) and not any(name in c.instance for c in chain)

    def class_ref(self, info: ClassInfo) -> str:
        return info.name if info.module is self.module else "\\" + info.module.ns + "\\" + info.name

    def e_Subscript(self, node: ast.Subscript) -> Ex:
        kind, detail = self.dotted(node.value)
        if kind == "typing":
            real = {"Mapping": "dict", "Dict": "dict", "MutableMapping": "dict", "List": "list", "Tuple": "tuple", "Set": "set"}.get(detail)
            return Ex("P\\typ(%s)" % php_str(real), None, True) if real else Ex("null", "none", True)
        obj = self.ex(node.value)
        if isinstance(node.slice, ast.Slice):
            return Ex("P\\slice(%s, %s)" % (obj, self.slice_args(node.slice)), "str" if obj.typ == "str" else None, True)
        key = self.ex(node.slice)
        if key.typ == "str" and isinstance(node.slice, ast.Constant) and obj.atom and obj.typ is None:
            return Ex("%s[%s]" % (self.obj(node.value), key), None, True)
        return Ex("P\\idx(%s, %s)" % (obj, key), None, True)

    def slice_args(self, s: ast.Slice) -> str:
        args = [str(self.ex(s.lower)), str(self.ex(s.upper))]
        if s.step is not None:
            args.append(str(self.ex(s.step)))
        return ", ".join(args) if s.step is not None else ", ".join(args + ["null"])

    def e_JoinedStr(self, node: ast.JoinedStr) -> Ex:
        parts = []
        for v in node.values:
            if isinstance(v, ast.Constant):
                parts.append(php_str(v.value))
            else:
                spec = self.ex(v.format_spec) if v.format_spec else None
                conv = {-1: "", 115: "s", 114: "r", 97: "a"}[v.conversion]
                if spec is None and conv in ("", "s"):
                    parts.append("P\\str_(%s)" % self.ex(v.value))
                elif spec is None:
                    parts.append("P\\repr_(%s)" % self.ex(v.value))
                else:
                    parts.append("P\\format_(%s, %s)" % ("P\\repr_(%s)" % self.ex(v.value) if conv == "r" else self.ex(v.value), spec))
        return Ex("(" + " . ".join(parts) + ")" if len(parts) > 1 else (parts[0] if parts else "''"), "str", True)

    def e_FormattedValue(self, node: ast.FormattedValue) -> Ex:
        return self.e_JoinedStr(ast.JoinedStr(values=[node]))

    def items(self, nodes: Sequence[ast.expr]) -> str:
        out: List[str] = []
        spread = False
        for n in nodes:
            if isinstance(n, ast.Starred):
                spread = True
                out.append("...P\\arr(%s)" % self.ex(n.value))
            else:  # PHP takes no plain argument after an unpacked one
                out.append(("...[%s]" if spread else "%s") % self.ex(n))
        return ", ".join(out)

    def e_List(self, node: ast.List) -> Ex:
        return Ex("new P\\PyList([%s])" % self.items(node.elts) if node.elts else "new P\\PyList()", "list")

    def e_Tuple(self, node: ast.Tuple) -> Ex:
        return Ex("new P\\PyTuple([%s])" % self.items(node.elts) if node.elts else "new P\\PyTuple()", "tuple")

    def e_Set(self, node: ast.Set) -> Ex:
        return Ex("new P\\PySet([%s])" % self.items(node.elts), "set")

    def e_Dict(self, node: ast.Dict) -> Ex:
        if not node.keys:
            return Ex("new P\\PyDict()", "dict")
        simple = all(isinstance(k, ast.Constant) and isinstance(k.value, str) and re.match(r"[A-Za-z_@$*/#(.]", k.value) for k in node.keys)
        if simple:
            return Ex("P\\d([%s])" % ", ".join("%s => %s" % (php_str(k.value), self.ex(v)) for k, v in zip(node.keys, node.values)), "dict", True)
        parts = []
        for k, v in zip(node.keys, node.values):
            parts.append("P\\kvs(%s)" % self.ex(v) if k is None else "[%s, %s]" % (self.ex(k), self.ex(v)))
        if any(k is None for k in node.keys):
            chunks = []
            for k, v, p in zip(node.keys, node.values, parts):
                chunks.append("...P\\pairs(%s)" % self.ex(v) if k is None else p)
            return Ex("P\\dp([%s])" % ", ".join(chunks), "dict", True)
        return Ex("P\\dp([%s])" % ", ".join(parts), "dict", True)

    def e_IfExp(self, node: ast.IfExp) -> Ex:
        a, b = self.ex(node.body), self.ex(node.orelse)
        return Ex("(%s ? %s : %s)" % (self.cond(node.test), a, b), a.typ if a.typ == b.typ else None, True)

    def e_BoolOp(self, node: ast.BoolOp) -> Ex:
        parts = [self.ex(v) for v in node.values]
        op = "&&" if isinstance(node.op, ast.And) else "||"
        if all(p.typ == "bool" for p in parts):
            return Ex("(" + (" %s " % op).join(str(p) if p.atom else "(%s)" % p for p in parts) + ")", "bool", True)
        # `a or b` is a's value or b's; every operand but the last is kept to be both tested and returned.
        code = str(parts[-1])
        typ = parts[-1].typ
        for p, v in reversed(list(zip(parts[:-1], node.values[:-1]))):
            tmp = self.temp()
            keep = "%s = %s" % (tmp, p)
            test = "(%s)" % keep if p.typ == "bool" else "P\\t(%s)" % keep
            code = "(%s ? %s : %s)" % ((test, code, tmp) if op == "&&" else (test, tmp, code))
            typ = typ if typ == p.typ else None
        return Ex(code, typ, True)

    def e_UnaryOp(self, node: ast.UnaryOp) -> Ex:
        if isinstance(node.op, ast.Not):
            return Ex("!" + self.cond(node.operand), "bool", True)
        e = self.ex(node.operand)
        if isinstance(node.op, ast.USub):
            return Ex("-%s" % e if e.typ in NUMERIC and e.atom else "P\\neg(%s)" % e, e.typ if e.typ in NUMERIC else None, True)
        if isinstance(node.op, ast.UAdd):
            return e
        return Ex("(~%s)" % e, "int", True)

    def e_BinOp(self, node: ast.BinOp) -> Ex:
        op = type(node.op)
        if op is ast.Mod and isinstance(node.left, ast.Constant) and isinstance(node.left.value, str):
            return self.percent(node)
        a, b = self.ex(node.left), self.ex(node.right)
        if op is ast.Add and ("str" in (a.typ, b.typ)):
            return Ex("(%s . %s)" % (self.concat(a), self.concat(b)), "str", True)
        if a.typ in NUMERIC and b.typ in NUMERIC and op in (ast.Add, ast.Sub, ast.Mult):
            sign = {ast.Add: "+", ast.Sub: "-", ast.Mult: "*"}[op]
            typ = "int" if a.typ == b.typ == "int" else "float" if "float" in (a.typ, b.typ) else "num"
            return Ex("(%s %s %s)" % (a, sign, b), typ, True)
        if op in (ast.BitOr, ast.BitAnd, ast.LShift, ast.RShift) and a.typ == b.typ == "int":
            return Ex("(%s %s %s)" % (a, {ast.BitOr: "|", ast.BitAnd: "&", ast.LShift: "<<", ast.RShift: ">>"}[op], b), "int", True)
        typ = None
        if op is ast.Mod and a.typ == "str":
            typ = "str"
        if op is ast.Mult and "str" in (a.typ, b.typ):
            typ = "str"
        if op is ast.Div:
            typ = "float"
        return Ex("P\\%s(%s, %s)" % (BINOPS[op], a, b), typ, True)

    @staticmethod
    def concat(e: Ex) -> str:
        return str(e) if e.typ == "str" else "P\\s(%s)" % e  # s(): the string itself; anything else is a TypeError

    def percent(self, node: ast.BinOp) -> Ex:
        fmt = node.left.value  # type: ignore
        args = node.right.elts if isinstance(node.right, ast.Tuple) else [node.right]
        pieces = re.split(r"(%%|%[sdr])", fmt)
        plain = "%" not in "".join(p for i, p in enumerate(pieces) if i % 2 == 0)
        slots = [p for i, p in enumerate(pieces) if i % 2 and p != "%%"]
        known = isinstance(node.right, ast.Tuple) or (len(slots) == 1 and not isinstance(node.right, (ast.Name, ast.Attribute, ast.Subscript, ast.Call)))
        if plain and known and len(slots) == len(args) and not any(isinstance(a, ast.Starred) for a in args):
            out, it = [], iter(args)
            for i, p in enumerate(pieces):
                if i % 2 == 0:
                    if p:
                        out.append(php_str(p))
                elif p == "%%":
                    out.append("'%'")
                else:
                    e = self.ex(next(it))
                    if p == "%s":
                        out.append(str(e) if e.typ == "str" else "P\\str_(%s)" % e)
                    else:
                        out.append("P\\%s(%s)" % ("dec" if p == "%d" else "repr_", e))
            return Ex("(" + " . ".join(out) + ")" if len(out) > 1 else out[0], "str", True)
        return Ex("P\\percent(%s, %s)" % (php_str(fmt), self.ex(node.right)), "str", True)

    def e_Compare(self, node: ast.Compare) -> Ex:
        left = self.ex(node.left)
        out = []
        n = len(node.ops)
        for i, (op, right_node) in enumerate(zip(node.ops, node.comparators)):
            right = self.ex(right_node)
            if i < n - 1:
                if right.atom and right.code.startswith("$") and "->" not in right.code or isinstance(right_node, ast.Constant):
                    used, nxt = right, right
                else:
                    tmp = self.temp()
                    used, nxt = Ex("%s = %s" % (tmp, right), right.typ), Ex(tmp, right.typ, True)
            else:
                used = nxt = right
            out.append(self.compare(op, left, used, right_node))
            left = nxt
        return Ex(out[0] if n == 1 else "(" + " && ".join(out) + ")", "bool", n > 1 or out[0].startswith(("P\\", "(", "!P\\")))

    def compare(self, op: ast.cmpop, a: Ex, b: Ex, right: ast.expr) -> str:
        if isinstance(op, (ast.Is, ast.IsNot)):
            sign = "===" if isinstance(op, ast.Is) else "!=="
            return "(%s %s %s)" % (a, sign, b if b.atom else "(%s)" % b)
        if isinstance(op, (ast.Eq, ast.NotEq)):
            scalar = ("str", "none")
            if a.typ in scalar or b.typ in scalar or (a.typ == b.typ and a.typ in ("int", "bool")):
                return "(%s %s %s)" % (a if a.atom else "(%s)" % a, "===" if isinstance(op, ast.Eq) else "!==", b if b.atom else "(%s)" % b)
            return ("" if isinstance(op, ast.Eq) else "!") + "P\\eq(%s, %s)" % (a, b)
        if isinstance(op, (ast.In, ast.NotIn)):
            no = "!" if isinstance(op, ast.NotIn) else ""
            if isinstance(right, (ast.Tuple, ast.List, ast.Set)) and all(isinstance(e, ast.Constant) and isinstance(e.value, str) for e in right.elts):
                return "%s\\in_array(%s, [%s], true)" % (no, a, ", ".join(php_str(e.value) for e in right.elts))
            return "%sP\\in_(%s, %s)" % (no, a, b)
        if a.typ in NUMERIC and b.typ in NUMERIC:
            return "(%s %s %s)" % (a, NATIVE_CMP[type(op)], b if b.atom else "(%s)" % b)
        return "P\\%s(%s, %s)" % (CMPOPS[type(op)], a, b)

    def e_Lambda(self, node: ast.Lambda) -> Ex:
        scope = Scope("lambda", self.scope, self.module)
        for a in node.args.args + node.args.kwonlyargs + [a for a in (node.args.vararg, node.args.kwarg) if a]:
            scope.locals.add(a.arg)
        prologue: List[str] = []
        fake = ast.FunctionDef(name="", args=node.args, body=[], decorator_list=[])
        params = self.params(fake, False, prologue)
        prologue += self.frozen_defaults(node.args, scope)
        prev, self.scope = self.scope, scope
        try:
            body = self.ex(node.body)
        finally:
            self.scope = prev
        if len(prologue) == 1 and node.args.vararg and not node.args.kwarg:
            prologue = []  # *args as they come: only passed on or ignored
        # PHP's fn takes the values its variables have now, Python's lambda those they have when it runs.
        late = {c for c in scope.captures if self.assigned_later(c, node)}
        if not prologue and not late:
            return Ex("fn(%s) => %s" % (params, body), "callable")
        use = " use (%s)" % ", ".join(("&" if c in late else "") + var(c) for c in sorted(scope.captures)) if scope.captures else ""
        return Ex("function (%s)%s { %s }" % (params, use, " ".join(prologue + ["return %s;" % body])), "callable")

    def assigned_later(self, name: str, node: ast.Lambda) -> bool:
        """Whether the function around may give `name` another value once this lambda is made."""
        fn = self.scope.function().node
        if fn is None:
            return False
        after = [n for n in ast.walk(fn) if isinstance(n, ast.Name) and n.id == name and isinstance(n.ctx, (ast.Store, ast.Del))
                 and (n.lineno, n.col_offset) > (node.lineno, node.col_offset)]
        loops = [n for n in ast.walk(fn) if isinstance(n, (ast.For, ast.While)) and any(x is node for x in ast.walk(n))]
        return bool(after) or any(isinstance(x, ast.Name) and x.id == name and isinstance(x.ctx, ast.Store) for n in loops for x in ast.walk(n))

    def comprehension(self, node: Any, kind: str) -> Ex:
        # The first iterable belongs to the scope around; the rest to the comprehension.
        scope = Scope("comp", self.scope, self.module)
        first = self.iter(node.generators[0].iter)
        saved, ind = self.out, self.ind
        self.out, self.ind = [], 0
        prev = self.scope
        for g in node.generators:
            scope.locals |= target_names(g.target)
        self.scope = scope
        lines: List[str] = []
        try:
            depth = 0
            for i, g in enumerate(node.generators):
                if i == 0:
                    head, unpack = self.comp_head(g, first)
                else:
                    head, unpack = self.loop_head(g.target, g.iter)
                self.emit(head + " {")
                depth += 1
                if unpack:
                    self.unpack(unpack[0], unpack[1])
                for test in g.ifs:
                    self.emit("if (%s) {" % self.cond(test))
                    depth += 1
            if kind == "dict":
                self.emit("$_r->offsetSet(%s, %s);" % (self.ex(node.key), self.ex(node.value)))
            elif kind == "gen":
                self.emit("yield %s;" % self.ex(node.elt))
            elif kind == "set":
                self.emit("$_r->add(%s);" % self.ex(node.elt))
            else:
                self.emit("$_r[] = %s;" % self.ex(node.elt))
            self.emit("}" * depth)
            lines = self.out
        finally:
            self.out, self.ind, self.scope = saved, ind, prev
        captured = sorted(scope.captures)
        params = ""
        use = " use (%s)" % ", ".join(var(c) for c in captured) if captured else ""
        body = " ".join(lines)
        start, end = {"list": ("$_r = [];", "return new P\\PyList($_r);"), "set": ("$_r = new P\\PySet();", "return $_r;"),
                      "dict": ("$_r = new P\\PyDict();", "return $_r;"), "gen": ("", "")}[kind]
        code = "(function ($_i)%s { %s })(%s)" % (use, " ".join(x for x in (start, body, end) if x), first)
        return Ex(code, kind, True)

    def comp_head(self, g: ast.comprehension, first: str) -> Tuple[str, Optional[Tuple[ast.expr, str]]]:
        if isinstance(g.target, ast.Name):
            return "foreach ($_i as %s)" % self.target(g.target), None
        tmp = self.temp()
        return "foreach ($_i as %s)" % tmp, (g.target, tmp)

    def e_ListComp(self, node: ast.ListComp) -> Ex:
        return self.comprehension(node, "list")

    def e_SetComp(self, node: ast.SetComp) -> Ex:
        return self.comprehension(node, "set")

    def e_DictComp(self, node: ast.DictComp) -> Ex:
        return self.comprehension(node, "dict")

    def e_GeneratorExp(self, node: ast.GeneratorExp) -> Ex:
        return self.comprehension(node, "gen")

    # -- calls ------------------------------------------------------------------------------------------------------------

    def e_Call(self, node: ast.Call) -> Ex:
        try:
            return self.static_call(node)
        except _Dynamic:  # f(*args, limit=n): which parameter gets what is only known at run time
            f = node.func
            kind, detail = self.resolve(f.id) if isinstance(f, ast.Name) else self.dotted(f) if isinstance(f, ast.Attribute) else ("expr", None)
            if kind == "function":
                m, name = detail
                return self.dynamic(node, php_str("\\" + m.ns + "\\" + fn_name(name)))
            if kind in ("class", "cls"):
                return self.dynamic(node, "P\\cls(%s)" % ("static::class" if kind == "cls" else self.class_ref(detail) + "::class"))
            if isinstance(f, ast.Attribute) and kind == "expr":
                return Ex("P\\mcallkw(%s, %s, [%s], %s)" % (self.ex(f.value), php_str(f.attr), self.items(node.args), self.kwdict(node.keywords)), None, True)
            raise self.fail(node, "*arguments with keywords")

    def static_call(self, node: ast.Call) -> Ex:
        f = node.func
        if isinstance(f, ast.Name):
            kind, detail = self.resolve(f.id)
            if kind == "builtin":
                return self.builtin(node, detail)
            if kind == "local":
                scope = self.scope
                fn = None
                while scope is not None and fn is None:
                    fn = scope.defs.get(f.id)
                    scope = scope.parent  # type: ignore
                if fn is not None:
                    return Ex("%s(%s)" % (var(f.id), self.args(node, sig_of(fn, self.module))), None, True)
                return Ex("%s(%s)" % (var(f.id), self.args(node, None, var(f.id))), None, True) if not node.keywords else self.dynamic(node, var(f.id))
            return self.call_symbol(node, kind, detail)
        if isinstance(f, ast.Attribute):
            if isinstance(f.value, ast.Call) and isinstance(f.value.func, ast.Name) and f.value.func.id == "super" and not f.value.args:
                return self.super_call(node, f.attr)
            kind, detail = self.dotted(f)
            if kind != "expr":
                return self.call_symbol(node, kind, detail)
            return self.method_call(node, f)
        fn = self.ex(f)
        if node.keywords:
            return self.dynamic(node, str(fn))
        return Ex("(%s)(%s)" % (fn, self.args(node, None)), None, True)

    def dynamic(self, node: ast.Call, fn: str) -> Ex:
        return Ex("P\\callkw(%s, [%s], %s)" % (fn, self.items(node.args), self.kwdict(node.keywords)), None, True)

    def kwdict(self, keywords: List[ast.keyword]) -> str:
        parts = ["%s => %s" % (php_str(k.arg), self.ex(k.value)) for k in keywords if k.arg]
        code = "[%s]" % ", ".join(parts)
        for k in keywords:
            if k.arg is None:
                code = "P\\kwmerge(%s, %s)" % (code, self.ex(k.value))
        return code

    def call_symbol(self, node: ast.Call, kind: str, detail: Any) -> Ex:
        if kind == "function":
            m, name = detail
            fn = m.functions[name]
            typ = None
            if isinstance(fn.returns, ast.Name) and fn.returns.id in ("str", "bool", "int") and not fn.decorator_list and False:
                typ = fn.returns.id
            prefix = "" if m is self.module else "\\" + m.ns + "\\"
            return Ex("%s%s(%s)" % (prefix, fn_name(name), self.args(node, sig_of(fn, m))), typ, True)
        if kind == "patched":
            full, (m, name) = detail
            return Ex("(P\\Patch::$fn[%s] ?? %s)(%s)" % (php_str(full), php_str("\\" + m.ns + "\\" + fn_name(name)),
                                                       self.args(node, sig_of(m.functions[name], m))), None, True)
        if kind == "class":
            return Ex("new %s(%s)" % (self.class_ref(detail), self.args(node, self.init_sig(detail))))
        if kind == "self" or kind == "global":
            target = "$this" if kind == "self" else self.g(*detail)
            if node.keywords:
                return self.dynamic(node, target)
            return Ex("(%s)(%s)" % (target, self.args(node, None)), None, True)
        if kind == "cls":
            return Ex("new static(%s)" % self.args(node, self.init_sig(self.scope.cls)))
        if kind == "std" or kind == "native":
            ns = self.std_ns(detail[0]) if kind == "std" else self.native_ns(detail[0])
            for candidate in (detail[1], detail[1] + "_"):
                full = ns + "\\" + candidate
                if full in self.rt.functions:
                    typ = {"TsPy\\json\\dumps": "str", "TsPy\\time\\time": "float", "TsPy\\os\\path\\join": "str",
                           "TsPy\\os\\path\\exists": "bool", "TsPy\\os\\path\\isfile": "bool", "TsPy\\os\\path\\isdir": "bool"}.get(full)
                    return Ex("\\%s(%s)" % (full, self.args(node, self.rt.functions[full])), typ, True)
                if full in self.rt.classes:
                    return Ex("new \\%s(%s)" % (full, self.args(node, self.rt.method(full, "__construct") or Sig([]))))
            if ns + "\\" + detail[1] in self.rt.statics:
                return Ex("(\\%s\\_G::$%s)(%s)" % (ns, detail[1], self.args(node, None)), None, True)
            raise self.fail(node, "%s.%s is not in the runtime" % detail)
        if kind == "typing" and detail == "cast":
            return self.ex(node.args[1])
        raise self.fail(node, "call of %s %s" % (kind, detail))

    def init_sig(self, info: ClassInfo) -> Optional[Sig]:
        for c in self.hierarchy(info):
            if c.namedtuple:
                return Sig([Param(f, d) for f, d in c.fields], c.module)
            if "__init__" in c.methods:
                return sig_of(c.methods["__init__"], c.module, True)
        return None

    def super_call(self, node: ast.Call, name: str) -> Ex:
        chain = self.hierarchy(self.scope.cls)[1:]
        sig = None
        for c in chain:
            if name in c.methods:
                sig = sig_of(c.methods[name], c.module, True)
                break
        php = {"__init__": "__construct", "__call__": "__invoke"}.get(name, name)
        return Ex("parent::%s(%s)" % (php, self.args(node, sig)), None, True)

    def method_call(self, node: ast.Call, f: ast.Attribute) -> Ex:
        name = f.attr
        owner, info = self.dotted(f.value)
        if owner == "function" and name in ("cache_clear", "cache_info"):
            return Ex("P\\lru_of(%s)->%s()" % (php_str("\\%s\\_raw_%s" % (info[0].ns, fn_name(info[1]))), name), None, True)
        if owner in ("class", "cls", "self"):
            cls = info if owner == "class" else self.scope.cls
            for c in self.hierarchy(cls):
                if name in c.methods and name not in c.properties:
                    static = name in c.static
                    sig = sig_of(c.methods[name], c.module, not static)
                    if owner == "self":
                        return Ex("$this->%s(%s)" % (name, self.args(node, sig)), None, True)
                    return Ex("%s::%s(%s)" % ("static" if owner == "cls" else self.class_ref(cls), name, self.args(node, sig)), None, True)
            if name == "__new__":
                return Ex("P\\bare(%s::class)" % ("static" if owner == "cls" else self.class_ref(cls)), None, True)
            if owner in ("class", "cls") and cls and self.base_of(cls, "NamedTuple") and name == "_make":
                return Ex("new %s(...P\\arr(%s))" % (self.class_ref(cls), self.ex(node.args[0])))
        if owner == "std" and self.std_ns(info[0]) + "\\" + info[1] not in self.rt.statics:
            cls_name = self.std_class(info[0], info[1], node)[1:]
            sig = self.rt.method(cls_name, name)
            if sig is None:
                raise self.fail(node, "%s.%s.%s is not in the runtime" % (info[0], info[1], name))
            return Ex("\\%s::%s(%s)" % (cls_name, name, self.args(node, sig)), None, True)
        if owner == "builtin":  # int.from_bytes, dict.fromkeys, str.maketrans, bytes.fromhex
            full = "TsPy\\%s_%s" % (info, name)
            if full not in self.rt.functions:
                raise self.fail(node, "%s.%s is not in the runtime" % (info, name))
            return Ex("P\\%s_%s(%s)" % (info, name, self.args(node, self.rt.functions[full])), None, True)
        if name == "update" and isinstance(f.value, ast.Attribute) and f.value.attr == "__dict__":
            return Ex("P\\set_attrs(%s, %s)" % (self.ex(f.value.value), self.ex(node.args[0])), None, True)
        if name in ("_replace", "set_defaults") and node.keywords and not node.args:  # any name at all
            return Ex("%s->%s(%s)" % (self.obj(f.value), {"_replace": "_with", "set_defaults": "_defaults"}[name], self.kwdict(node.keywords)), None, True)
        if name in INT_METHODS and name not in self.methods:
            return Ex("P\\int_%s(%s)" % (name, self.with_first(node, f.value, self.rt.functions["TsPy\\int_" + name])), None, True)
        typ = "str" if name in STR_RESULT else "bool" if name in BOOL_RESULT else None
        defined = name in self.methods or name in self.rt_methods
        if name in STR_METHODS:
            full = "TsPy\\str_" + name
            if full not in self.rt.functions:
                raise self.fail(node, "str.%s is not in the runtime" % name)
            if not defined:
                return Ex("P\\str_%s(%s)" % (name, self.with_first(node, f.value, self.rt.functions[full])), typ, True)
            # A string, or an object with a method of that name (a pattern's split, a list's count).
            if node.keywords:
                return Ex("P\\mcallkw(%s, %s, [%s], %s)" % (self.ex(f.value), php_str(name), self.items(node.args), self.kwdict(node.keywords)), None, True)
            return Ex("P\\mcall(%s, %s%s)" % (self.ex(f.value), php_str(name), "".join(", " + a for a in [self.items(node.args)] if a)), None, True)
        obj = self.obj(f.value)
        if not defined:  # a callable kept in an attribute
            if node.keywords:
                return self.dynamic(node, "%s->%s" % (obj, name))
            return Ex("(%s->%s)(%s)" % (obj, name, self.args(node, None)), None, True)
        if name in self.attr_names and name not in self.rt_methods:
            both = Ex("P\\mcall(%s, %s%s)" % (self.ex(f.value), php_str(name), "".join(", " + a for a in [self.items(node.args)] if a)), typ, True)
            if node.keywords:
                return Ex("P\\mcallkw(%s, %s, [%s], %s)" % (self.ex(f.value), php_str(name), self.items(node.args), self.kwdict(node.keywords)), None, True)
            return both
        if name == "update" and node.keywords:
            args = ([str(self.ex(node.args[0]))] if node.args else ["null"]) + [self.kwdict(node.keywords)]
            return Ex("%s->update(%s)" % (obj, ", ".join(args)), None, True)
        if node.keywords:
            sigs = [sig_of(fn, c.module, name not in c.static) for c, fn in self.methods.get(name, [])] + self.rt_methods.get(name, [])
            wanted = {k.arg for k in node.keywords if k.arg}
            fitting = [s for s in sigs if wanted <= s.names() or s.has("kw")]
            if len(fitting) == 1 and not any(k.arg is None for k in node.keywords):
                return Ex("%s->%s(%s)" % (obj, name, self.args(node, fitting[0])), typ, True)
            return Ex("P\\mcallkw(%s, %s, [%s], %s)" % (self.ex(f.value), php_str(name), self.items(node.args), self.kwdict(node.keywords)), None, True)
        sigs = [sig_of(fn, c.module, name not in c.static) for c, fn in self.methods.get(name, [])]
        if any(s.has("star") and any(p.kind in ("kwonly", "kw") for p in s.params) for s in sigs):
            if len(sigs) == 1 and name not in self.rt_methods:
                return Ex("%s->%s(%s)" % (obj, name, self.args(node, sigs[0])), typ, True)
            return Ex("P\\mcallkw(%s, %s, [%s], [])" % (self.ex(f.value), php_str(name), self.items(node.args)), None, True)
        return Ex("%s->%s(%s)" % (obj, name, self.items(node.args)), typ, True)

    def base_of(self, info: ClassInfo, name: str) -> bool:
        return any(ast.unparse(b).split(".")[-1] == name for c in self.hierarchy(info) for b in c.node.bases)

    def with_first(self, node: ast.Call, first: ast.expr, sig: Sig) -> str:
        call = ast.copy_location(ast.Call(func=node.func, args=[first] + list(node.args), keywords=node.keywords), node)
        return self.args(call, sig)

    def args(self, node: ast.Call, sig: Optional[Sig], name: str = "") -> str:
        """The call's arguments in the order of the PHP parameters."""
        if sig is None:
            if node.keywords:
                raise self.fail(node, "keyword arguments of an unknown function")
            return self.items(node.args)
        positional = [p for p in sig.params if p.kind == "pos"]
        kwonly = [p for p in sig.params if p.kind == "kwonly"]
        star = next((p for p in sig.params if p.kind == "star"), None)
        kwparam = next((p for p in sig.params if p.kind == "kw"), None)
        given = list(node.args)
        starred = any(isinstance(a, ast.Starred) for a in given)
        named = {k.arg: k.value for k in node.keywords if k.arg}
        merged = [k.value for k in node.keywords if k.arg is None]
        if merged and not kwparam:
            raise _Dynamic()
        if starred:
            if named or kwonly or kwparam:
                if given and isinstance(given[-1], ast.Starred) and len(given) - 1 >= len(positional) and star and not any(isinstance(a, ast.Starred) for a in given[:-1]):
                    pass  # f(a, b, *rest) with a and b filling the named parameters
                elif not named and not merged and not star:  # f(*args): the keyword-only ones keep their defaults
                    return self.items(given)
                else:  # f(*args, a, b, limit=n): resolved at run time
                    raise _Dynamic()
            else:
                return self.items(given)
        slots: List[Optional[str]] = [None] * len(positional)
        rest: List[ast.expr] = []
        for i, a in enumerate(given):
            if i < len(positional) and not isinstance(a, ast.Starred):
                slots[i] = str(self.ex(a))
            elif star:
                rest.append(a)
            else:
                raise self.fail(node, "too many arguments")
        for i, p in enumerate(positional):
            if p.name in named:
                if slots[i] is not None:
                    raise self.fail(node, "%s given twice" % p.name)
                slots[i] = str(self.ex(named.pop(p.name)))
        extra: List[Optional[str]] = [str(self.ex(named.pop(p.name))) if p.name in named else None for p in kwonly]
        kw = None
        if kwparam and (named or merged):
            kw = "P\\kwpack(%s)" % self.kwdict([k for k in node.keywords if k.arg is None or k.arg in named])
            named = {}
        if named:
            raise self.fail(node, "no parameter %s" % sorted(named))
        params = positional + kwonly + ([kwparam] if kwparam else [])
        values = slots + extra + ([kw] if kwparam else [])
        if not rest:
            while values and values[-1] is None:
                values.pop()
        out = []
        for p, v in zip(params, values):
            if v is None:
                if p.kind == "kw":
                    v = "null"
                elif p.default is None:
                    raise self.fail(node, "missing argument %s" % p.name)
                else:
                    v = self.default_code(p, sig)
            out.append(v)
        return ", ".join(out + ([self.items(rest)] if rest else []))

    def default_code(self, p: Param, sig: Sig) -> str:
        const = self.const_default(p.default)
        return const if const is not None else "P\\DEF"

    def builtin(self, node: ast.Call, name: str) -> Ex:
        a = node.args
        kw = {k.arg: k.value for k in node.keywords if k.arg}
        special = getattr(self, "b_" + name, None)
        if special:
            r = special(node, a, kw)
            if r is not None:
                return r
        if name in EXCEPTIONS:
            return Ex("new %s(%s)" % (self.exc_class(name), self.items(a)))
        for candidate in (name + "_", name):
            full = "TsPy\\" + candidate
            if full in self.rt.functions:
                typ = {"len": "int", "str": "str", "repr": "str", "isinstance": "bool", "bool": "bool", "any": "bool", "all": "bool", "ord": "int",
                       "chr": "str", "callable": "bool", "hasattr": "bool", "id": "int"}.get(name)
                return Ex("P\\%s(%s)" % (candidate, self.args(node, self.rt.functions[full])), typ, True)
        raise self.fail(node, "builtin %s" % name)

    def b_isinstance(self, node: ast.Call, a: List[ast.expr], kw: Dict[str, Any]) -> Optional[Ex]:
        value = self.ex(a[0])
        types = a[1].elts if isinstance(a[1], ast.Tuple) else [a[1]]
        simple = bool(re.fullmatch(r"\$\w+", str(value)))
        checks: List[str] = []
        names: List[str] = []
        for t in types:
            kind, detail = self.resolve(t.id) if isinstance(t, ast.Name) else self.dotted(t)
            if kind == "builtin" and detail in BUILTIN_TYPES:
                names.append(detail)
                checks.append({"str": "\\is_string(%s)", "int": "(\\is_int(%s) || \\is_bool(%s))", "float": "\\is_float(%s)", "bool": "\\is_bool(%s)",
                               "dict": "%s instanceof P\\PyDict", "list": "%s instanceof P\\PyList", "tuple": "%s instanceof P\\PyTuple",
                               "set": "%s instanceof P\\PySet", "frozenset": "%s instanceof P\\PySet", "bytes": "%s instanceof P\\PyBytes",
                               "bytearray": "%s instanceof P\\PyBytearray", "memoryview": "%s instanceof P\\PyBytes"}[detail].replace("%s", "{}"))
            elif kind == "builtin" and detail in EXCEPTIONS:
                checks.append("{} instanceof " + self.exc_class(detail))
                names.append("\\TsPy" + self.exc_class(detail)[1:])
            elif kind == "class":
                checks.append("{} instanceof " + self.class_ref(detail))
                names.append("\\" + detail.module.ns + "\\" + detail.name)
            elif kind == "std":
                checks.append("{} instanceof " + self.std_class(detail[0], detail[1], t))
                names.append(self.std_class(detail[0], detail[1], t))
            else:
                return Ex("P\\isinstance_(%s, %s)" % (value, self.ex(a[1])), "bool", True)
        if simple:
            return Ex("(" + " || ".join(c.replace("{}", str(value)) for c in dict.fromkeys(checks)) + ")", "bool", True)
        return Ex("P\\isa(%s, [%s])" % (value, ", ".join(php_str(n) for n in names)), "bool", True)

    def b_dict(self, node: ast.Call, a: List[ast.expr], kw: Dict[str, Any]) -> Optional[Ex]:
        if not a and not node.keywords:
            return Ex("new P\\PyDict()", "dict")
        base = str(self.ex(a[0])) if a else "null"
        return Ex("P\\dict_(%s%s)" % (base, ", " + self.kwdict(node.keywords) if node.keywords else ""), "dict", True)

    def b_list(self, node: ast.Call, a: List[ast.expr], kw: Dict[str, Any]) -> Optional[Ex]:
        return Ex("new P\\PyList(P\\arr(%s))" % self.ex(a[0]) if a else "new P\\PyList()", "list")

    def b_tuple(self, node: ast.Call, a: List[ast.expr], kw: Dict[str, Any]) -> Optional[Ex]:
        return Ex("new P\\PyTuple(P\\arr(%s))" % self.ex(a[0]) if a else "new P\\PyTuple()", "tuple")

    def b_set(self, node: ast.Call, a: List[ast.expr], kw: Dict[str, Any]) -> Optional[Ex]:
        return Ex("new P\\PySet(P\\iter(%s))" % self.ex(a[0]) if a else "new P\\PySet()", "set")

    b_frozenset = b_set

    def b_max(self, node: ast.Call, a: List[ast.expr], kw: Dict[str, Any], fn: str = "max_") -> Optional[Ex]:
        items = "P\\iter(%s)" % self.ex(a[0]) if len(a) == 1 and not isinstance(a[0], ast.Starred) else "[%s]" % self.items(a)
        args = [items]
        if kw:
            args.append(str(self.ex(kw["key"])) if "key" in kw else "null")
        if "default" in kw:
            args.append(str(self.ex(kw["default"])))
        return Ex("P\\%s(%s)" % (fn, ", ".join(args)), None, True)

    def b_min(self, node: ast.Call, a: List[ast.expr], kw: Dict[str, Any]) -> Optional[Ex]:
        return self.b_max(node, a, kw, "min_")

    def b_print(self, node: ast.Call, a: List[ast.expr], kw: Dict[str, Any]) -> Optional[Ex]:
        return Ex("P\\print_([%s], %s)" % (self.items(a), self.kwdict(node.keywords)), "none", True)

    def b_next(self, node: ast.Call, a: List[ast.expr], kw: Dict[str, Any]) -> Optional[Ex]:
        it = a[0]
        if isinstance(it, ast.Call) and isinstance(it.func, ast.Name) and it.func.id == "iter" and len(it.args) == 1:
            of, what = it.args[0], ""
            if isinstance(of, ast.Call) and isinstance(of.func, ast.Attribute) and of.func.attr in ("values", "items") and not of.args:
                of, what = of.func.value, of.func.attr
            return Ex("P\\first(%s, %s%s)" % (self.ex(of), php_str(what), ", %s" % self.ex(a[1]) if len(a) > 1 else ""), None, True)
        return None

    def b_zip(self, node: ast.Call, a: List[ast.expr], kw: Dict[str, Any]) -> Optional[Ex]:
        return Ex("P\\zip_(%s)" % ", ".join("P\\iter(%s)" % self.ex(x) for x in a), None, True)

    def b_type(self, node: ast.Call, a: List[ast.expr], kw: Dict[str, Any]) -> Optional[Ex]:
        return Ex("P\\type_(%s)" % self.ex(a[0]), None, True)

    def b_getattr(self, node: ast.Call, a: List[ast.expr], kw: Dict[str, Any]) -> Optional[Ex]:
        kind, detail = self.dotted(a[0]) if isinstance(a[0], (ast.Name, ast.Attribute)) else ("expr", None)
        if kind == "module" and detail not in self.modules and isinstance(a[1], ast.Constant) and len(a) == 3:
            try:
                return self.std_value(detail, a[1].value, node)
            except Unsupported:
                return self.ex(a[2])
        return Ex("P\\getattr_(%s)" % ", ".join(str(self.ex(x)) for x in a), None, True)

    def b_super(self, node: ast.Call, a: List[ast.expr], kw: Dict[str, Any]) -> Optional[Ex]:
        raise self.fail(node, "super() outside a call")


class _Dynamic(Exception):
    pass


class _ClassNames(ast.NodeTransformer):
    """In a class body, names of earlier class attributes: `Cls.name` from outside."""

    def __init__(self, info: ClassInfo) -> None:
        self.info = info

    def visit_Name(self, node: ast.Name) -> ast.AST:
        if node.id in self.info.attrs and isinstance(node.ctx, ast.Load):
            return ast.Attribute(value=ast.Name(id=self.info.name, ctx=ast.Load()), attr=node.id, ctx=ast.Load())
        return node


def load_modules(package: str = PACKAGE, extra: Sequence[Tuple[str, str]] = ()) -> Dict[str, Module]:
    out: Dict[str, Module] = {}
    for root, dirs, files in os.walk(package):
        dirs[:] = sorted(d for d in dirs if d != "__pycache__")
        for name in sorted(files):
            if not name.endswith(".py"):
                continue
            rel = os.path.relpath(os.path.join(root, name), os.path.dirname(package))[:-3].replace(os.sep, ".")
            is_package = rel.endswith(".__init__")
            mod = rel[:-len(".__init__")] if is_package else rel
            if mod not in EXCLUDED and mod not in NATIVE:
                out[mod] = Module(mod, os.path.join(root, name), is_package)
    for mod, path in extra:
        out[mod] = Module(mod, path)
    return out


def php_path(module: str) -> str:
    parts = module.split(".")[1:] or ["init"] if module.startswith("tidesight") else ["tests", module]
    return "/".join(parts) + ".php"


def build(out: str, patchable: Set[str] = frozenset(), extra: Sequence[Tuple[str, str]] = (), translator: Any = None,
          runtimes: Sequence[str] = ()) -> List[str]:
    """Write the PHP core into `out`: core/ (translated modules), runtime/, native modules. Returns the files."""
    modules = load_modules(extra=extra)
    runtime = RuntimeIndex([RUNTIME, os.path.join(HERE, "native")] + list(runtimes))
    tr = (translator or Translator)(modules, runtime, patchable, set(NATIVE))
    written = []
    for name, module in sorted(modules.items()):
        text = tr.translate(module)
        path = os.path.join(out, "core", *php_path(name).split("/"))
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, "w", encoding="utf-8", newline="\n") as fh:
            fh.write(text)
        written.append(path)
    if tr.errors:
        raise Unsupported("\n".join(dict.fromkeys(tr.errors)))
    for name, src in NATIVE.items():
        path = os.path.join(out, "core", *php_path(name).split("/"))
        shutil.copyfile(src, path)
        written.append(path)
    for name in NATIVE_PARTS:
        path = os.path.join(out, "core", name.split(".")[-1] + ".native.php")
        shutil.copyfile(os.path.join(HERE, "native", name.split(".")[-1] + ".php"), path)
        written.append(path)
    shutil.copytree(RUNTIME, os.path.join(out, "runtime"), dirs_exist_ok=True)
    return written


def main(argv: Optional[Sequence[str]] = None) -> None:
    parser = argparse.ArgumentParser(description="Translate Tidesight's Python into PHP.")
    parser.add_argument("--out", required=True, help="the folder to write (core/ and runtime/)")
    parser.add_argument("--patchable", nargs="*", default=[], help="functions tests replace, as module.function")
    args = parser.parse_args(argv)
    try:
        files = build(args.out, set(args.patchable))
    except Unsupported as exc:
        sys.exit("py2php: %s" % exc)
    print("%d modules in %s" % (len(files), args.out))


if __name__ == "__main__":
    main()
