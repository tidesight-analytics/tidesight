<?php
/**
 * What Python does and PHP does not, for the code translated by tools/py2php: containers, truth, comparisons,
 * arithmetic, exceptions and the built-in functions. Everything here behaves as Python 3 does for the values Tidesight
 * handles; where it cannot (integers beyond 64 bits become floats), the comment says so. mbstring required.
 */
namespace TsPy;

const DEF = "\0py-default\0";   // "this argument was not given", where the default is not a constant

/**
 * The settings the translated code runs under. A program of its own calls enter() once; inside another one (WordPress),
 * leave() gives it back its settings: they change how PHP prints numbers and what a warning does.
 */
final class Settings
{
    const INI = ['precision' => '17', 'serialize_precision' => '-1', 'pcre.backtrack_limit' => '10000000'];
    public static $depth = 0;
    public static $was = [];
    public static $strict = false;          // the tests: what PHP deprecates is an error
}

function enter(): void
{
    if (Settings::$depth++ > 0) {
        return;
    }
    $was = ['ini' => [], 'errors' => \error_reporting(\E_ALL)];
    foreach (Settings::INI as $k => $v) {     // until leave(), which gives them back
        $was['ini'][$k] = \function_exists('ini_set') && \ini_get($k) !== $v ? \ini_set($k, $v) : false;
    }
    if (\function_exists('umask')) {
        $was['umask'] = \umask(077);          // every file Tidesight makes is for this account only
    }
    \set_error_handler('TsPy\\on_php_error');
    Settings::$was = $was;
}

function leave(): void
{
    if (--Settings::$depth > 0) {
        return;
    }
    \restore_error_handler();
    foreach (Settings::$was['ini'] as $k => $v) {
        if ($v !== false) {
            \ini_set($k, $v);
        }
    }
    if (isset(Settings::$was['umask'])) {
        \umask(Settings::$was['umask']);
    }
    \error_reporting(Settings::$was['errors']);
}

// ---- loading ----------------------------------------------------------------------------------------------

final class Loader
{
    public static $core = '';           // the folder of the translated modules
    public static $done = [];
    public static $std = [
        'json' => 'json', 're' => 're', 'sqlite3' => 'sqlite3', 'datetime' => 'datetime', 'zoneinfo' => 'datetime', 'time' => 'datetime',
        'calendar' => 'datetime', 'os' => 'files', 'os.path' => 'files', 'posixpath' => 'files', 'stat' => 'files', 'shutil' => 'files',
        'glob' => 'files', 'fnmatch' => 'files', 'tempfile' => 'files', 'io' => 'files', 'fcntl' => 'files', 'msvcrt' => 'files', 'mmap' => 'files',
        'gzip' => 'archives', 'zlib' => 'archives', 'zipfile' => 'archives', 'tarfile' => 'archives', 'csv' => 'csv',
        'hashlib' => 'crypto', 'hmac' => 'crypto', 'secrets' => 'crypto', 'base64' => 'crypto', 'random' => 'crypto',
        'urllib' => 'net', 'urllib.parse' => 'net', 'urllib.request' => 'net', 'urllib.error' => 'net', 'http' => 'net', 'http.client' => 'net',
        'ssl' => 'net', 'socket' => 'net', 'ipaddress' => 'ipaddress', 'logging' => 'logging', 'argparse' => 'argparse', 'getpass' => 'argparse',
        'collections' => 'misc', 'contextlib' => 'misc', 'copy' => 'misc', 'functools' => 'misc', 'heapq' => 'misc', 'importlib' => 'misc',
        'importlib.metadata' => 'misc', 'math' => 'misc', 'string' => 'misc', 'struct' => 'misc', 'sys' => 'misc', 'threading' => 'misc',
        'subprocess' => 'misc',
    ];
}

/** Load a translated module once ("tidesight.enrich.ua"). A module being loaded counts as loaded, as in Python. */
function need(string $module): void
{
    if (isset(Loader::$done[$module])) {
        return;
    }
    Loader::$done[$module] = true;
    $parts = \explode('.', $module);
    $package = 'tidesight';
    if (\count($parts) > 1) {
        need(\implode('.', \array_slice($parts, 0, -1)));
    }
    if (\array_shift($parts) !== $package) {
        $parts = ['tests', $module];              // a test
    }
    $file = Loader::$core . '/' . (\implode('/', $parts) ?: 'init') . '.php';
    if (\is_file($file)) {
        require_once $file;
    }
}

/** Load the runtime's part for a standard module ("json", "os.path"). */
function std(string $module): void
{
    if (isset(Loader::$done['std:' . $module])) {
        return;
    }
    Loader::$done['std:' . $module] = true;
    if (!isset(Loader::$std[$module])) {
        missing_module($module);
    }
    require_once __DIR__ . '/' . Loader::$std[$module] . '.php';
}

function missing_module($module)
{
    throw new ImportError_("No module named '" . $module . "'");
}

/** An optional import: the module, or ImportError when this runtime has none. */
function import_module($module)
{
    if (!isset(Loader::$std[$module])) {
        missing_module($module);
    }
    std($module);
    return new PyModule($module);
}

function import_symbol($module, $name)
{
    return import_module($module)->__get($name);
}

function module($name)
{
    return new PyModule($name);
}

/** A module as a value: its functions, classes and variables as attributes. */
final class PyModule
{
    public $_ns;
    public $__name__;

    public function __construct($name)
    {
        $this->__name__ = $name;
        $this->_ns = '\\TsPy\\' . \str_replace('.', '\\', $name);
        if (\strpos($name, 'tidesight') === 0) {
            $this->_ns = '\\Tidesight' . \str_replace('.', '\\', \substr($name, 9));
        }
    }

    public function __get($name)
    {
        foreach ([$name, $name . '_'] as $n) {
            if (\function_exists($this->_ns . '\\' . $n)) {
                return $this->_ns . '\\' . $n;
            }
            if (\class_exists($this->_ns . '\\' . $n, false)) {
                return cls($this->_ns . '\\' . $n);
            }
        }
        if (\property_exists($this->_ns . '\\_G', $name)) {
            return ($this->_ns . '\\_G')::$$name;
        }
        throw new AttributeError_("module '" . $this->__name__ . "' has no attribute '" . $name . "'");
    }

    public function __call($name, $args)
    {
        return ($this->__get($name))(...$args);
    }
}

/** Functions that tests replace (monkeypatch): module.function => callable. Never used outside tests. */
final class Patch
{
    public static $fn = [];
    private static $on = [];       // methods replaced on one object: "id.method" => [the object, the function]

    public static function set($object, string $method, $fn): void
    {
        self::$on[\spl_object_id($object) . '.' . $method] = [$object, $fn];
    }

    public static function of($object, string $method)
    {
        return self::$on[\spl_object_id($object) . '.' . $method][1] ?? null;
    }

    /** A function as a value: the one in its place now, or itself. */
    public static function now(string $full, string $real)
    {
        return self::$fn[$full] ?? $real;
    }

    /** "\Tidesight\collect\Collector" as "tidesight.collect.Collector". */
    public static function key(string $class): string
    {
        return 't' . \substr(\str_replace('\\', '.', \ltrim($class, '\\')), 1);
    }
}

// ---- exceptions ---------------------------------------------------------------------------------------------

class BaseException_ extends \Exception
{
    public $message = '';
    public $code = 0;
    public $args;

    public function __construct(...$args)
    {
        parent::__construct(\count($args) === 1 ? str_($args[0]) : ($args ? repr_(new PyTuple($args)) : ''));
        $this->args = new PyTuple($args);
    }

    public function __get($name)
    {
        if ($name === '__class__') {
            return cls(static::class);
        }
        if ($name === '__cause__' || $name === '__context__' || $name === '__traceback__') {
            return null;
        }
        return missing_attr($this, $name);
    }

    public function _str()
    {
        return $this->getMessage();
    }
}

class SystemExit_ extends BaseException_
{
    public function __construct(...$args)
    {
        parent::__construct(...$args);
        $this->code = $args[0] ?? null;
    }
}
class KeyboardInterrupt_ extends BaseException_ {}
class GeneratorExit_ extends BaseException_ {}
class Exception_ extends BaseException_ {}
class ArithmeticError_ extends Exception_ {}
class ZeroDivisionError_ extends ArithmeticError_ {}
class OverflowError_ extends ArithmeticError_ {}
class AssertionError_ extends Exception_ {}
class AttributeError_ extends Exception_ {}
class EOFError_ extends Exception_ {}
class ImportError_ extends Exception_ {}
class LookupError_ extends Exception_ {}
class IndexError_ extends LookupError_ {}
class KeyError_ extends LookupError_
{
    public function __construct(...$args)
    {
        parent::__construct(...$args);
        if (\count($args) === 1) {
            $this->message = repr_($args[0]);
        }
    }
}
class MemoryError_ extends Exception_ {}
class NameError_ extends Exception_ {}
class RuntimeError_ extends Exception_ {}
class NotImplementedError_ extends RuntimeError_ {}
class RecursionError_ extends RuntimeError_ {}
class StopIteration_ extends Exception_ {}
class SyntaxError_ extends Exception_ {}
class TypeError_ extends Exception_ {}
class ValueError_ extends Exception_ {}
class UnicodeError_ extends ValueError_ {}
class UnicodeDecodeError_ extends UnicodeError_ {}
class UnicodeEncodeError_ extends UnicodeError_ {}
class Warning_ extends Exception_ {}
class UserWarning_ extends Warning_ {}
class DeprecationWarning_ extends Warning_ {}

class OSError_ extends Exception_
{
    public $errno;
    public $strerror;
    public $filename;

    public function __construct(...$args)
    {
        parent::__construct(...$args);
        if (\count($args) >= 2) {
            $this->errno = $args[0];
            $this->strerror = $args[1];
            $this->filename = $args[2] ?? null;
            $this->message = '[Errno ' . str_($args[0]) . '] ' . str_($args[1]) . ($this->filename === null ? '' : ': ' . repr_($this->filename));
        }
    }
}
class BlockingIOError_ extends OSError_ {}
class ConnectionError_ extends OSError_ {}
class BrokenPipeError_ extends ConnectionError_ {}
class ConnectionResetError_ extends ConnectionError_ {}
class FileExistsError_ extends OSError_ {}
class FileNotFoundError_ extends OSError_ {}
class InterruptedError_ extends OSError_ {}
class IsADirectoryError_ extends OSError_ {}
class NotADirectoryError_ extends OSError_ {}
class PermissionError_ extends OSError_ {}
class TimeoutError_ extends OSError_ {}

final class Exc
{
    public static $cur = null;     // the exception being handled, for logger.exception()
    public static $watch = null;   // tests: called with what a broad `except` takes
}

function raising($e)
{
    return $e instanceof PyClass ? $e() : $e;
}

/** `except Exception`: SystemExit and other kinds of BaseException go through, but those named next to it. */
function not_exit($e, string ...$but): void
{
    if ($e instanceof BaseException_ && !$e instanceof Exception_) {
        foreach ($but as $class) {
            if ($e instanceof $class) {
                return;
            }
        }
        throw $e;
    }
    if (Exc::$watch !== null) {
        (Exc::$watch)($e);
    }
}

function missing_attr($obj, $name)
{
    if ($name === '__class__') {
        return cls(\get_class($obj));
    }
    if ($name === '__dict__') {
        return vars_($obj);
    }
    throw new AttributeError_("'" . name_of(type_($obj)) . "' object has no attribute '" . $name . "'");
}

/** PHP's warnings as exceptions: what they report (a missing key of an array, a bad offset) is an error in Python. */
function on_php_error($severity, $message, $file = '', $line = 0)
{
    if (!(\error_reporting() & $severity)) {
        return false;                       // silenced with @: the caller checks the result
    }
    if (!Settings::$strict && ($severity === \E_DEPRECATED || $severity === \E_USER_DEPRECATED)) {
        return true;                        // said by a newer PHP: neither printed in an answer nor logged at each visit
    }
    $where = ' (' . \basename($file) . ':' . $line . ')';
    if (\strpos($message, 'ndefined variable') !== false) {
        throw new NameError_($message . $where);
    }
    if (\strpos($message, 'ndefined property') !== false) {
        throw new AttributeError_($message . $where);
    }
    throw new TypeError_($message . $where);
}

/** End of a `with` block left by an exception: the context may swallow it. */
function with_error($cm, $e): void
{
    if (!t($cm->__exit__(type_($e), $e, null))) {
        throw $e;
    }
}

final class GeneratorContext
{
    private $g;

    public function __construct($g)
    {
        $this->g = $g;
    }

    public function __enter__()
    {
        return $this->g->current();
    }

    public function __exit__($type, $e, $tb)
    {
        if ($e === null) {
            $this->g->next();
            if ($this->g->valid()) {
                throw new RuntimeError_("generator didn't stop");
            }
            return false;
        }
        try {
            $this->g->throw($e);
        } catch (\Throwable $x) {
            if ($x === $e) {
                return false;
            }
            throw $x;
        }
        return true;
    }
}

// ---- types as values -------------------------------------------------------------------------------------------

/** A class used as a value: called, compared, passed to isinstance(). One object per class, so `is` works. */
final class PyClass
{
    public $php;
    public $__name__;

    public function __construct($php)
    {
        $this->php = $php;
        $name = \substr(\strrchr('\\' . $php, '\\'), 1);
        $this->__name__ = \strpos($php, 'TsPy\\') === 0 ? \rtrim($name, '_') : $name;
    }

    public function __invoke(...$args)
    {
        $c = $this->php;
        return new $c(...$args);
    }

    public function __get($name)
    {
        if ($name === '__qualname__') {
            return $this->__name__;
        }
        if ($name === '__module__') {
            return \strtolower(\str_replace('\\', '.', \substr($this->php, 0, (int)\strrpos($this->php, '\\'))));
        }
        return ($this->php)::$$name;
    }

    public function __call($name, $args)
    {
        return ([$this->php, $name])(...$args);
    }
}

/** int, str, dict... as values. */
final class PyType
{
    public $__name__;

    public function __construct($name)
    {
        $this->__name__ = $name;
    }

    public function __invoke(...$a)
    {
        switch ($this->__name__) {
            case 'int': return $a ? int_(...$a) : 0;
            case 'float': return $a ? float_($a[0]) : 0.0;
            case 'str': return str_(...$a);
            case 'bool': return $a ? t($a[0]) : false;
            case 'list': return new PyList($a ? arr($a[0]) : []);
            case 'tuple': return new PyTuple($a ? arr($a[0]) : []);
            case 'dict': return dict_(...$a);
            case 'set':
            case 'frozenset': return new PySet($a ? iter($a[0]) : []);
            case 'bytes': return bytes_(...$a);
        }
        throw new TypeError_("cannot create '" . $this->__name__ . "' instances");
    }
}

function cls($php)
{
    static $all = [];
    $php = \ltrim($php, '\\');
    return $all[$php] ?? ($all[$php] = new PyClass($php));
}

function typ($name)
{
    static $all = [];
    return $all[$name] ?? ($all[$name] = new PyType($name));
}

function type_($x)
{
    if (\is_string($x)) {
        return typ('str');
    }
    if (\is_int($x)) {
        return typ('int');
    }
    if (\is_float($x)) {
        return typ('float');
    }
    if (\is_bool($x)) {
        return typ('bool');
    }
    if ($x === null) {
        return typ('NoneType');
    }
    if (\is_object($x)) {
        switch (\get_class($x)) {
            case PyList::class: return typ('list');
            case PyDict::class: return typ('dict');
            case PyTuple::class: return typ('tuple');
            case PySet::class: return typ('set');
            case PyBytes::class: return typ('bytes');
            case \Closure::class: return typ('function');
            case \Generator::class: return typ('generator');
            case PyClass::class:
            case PyType::class: return typ('type');
        }
        return cls(\get_class($x));
    }
    return typ('function');
}

function name_of($x)
{
    if (\is_object($x) && isset($x->__name__)) {
        return $x->__name__;
    }
    if (\is_string($x)) {
        return \rtrim(\substr(\strrchr('\\' . $x, '\\'), 1), '_');
    }
    throw new AttributeError_("'" . type_($x)->__name__ . "' object has no attribute '__name__'");
}

/** isinstance() with types known by name when the code was translated. */
function isa($x, array $names): bool
{
    foreach ($names as $n) {
        switch ($n) {
            case 'str': if (\is_string($x)) { return true; } break;
            case 'int': if (\is_int($x) || \is_bool($x)) { return true; } break;
            case 'float': if (\is_float($x)) { return true; } break;
            case 'bool': if (\is_bool($x)) { return true; } break;
            case 'dict': if ($x instanceof PyDict) { return true; } break;
            case 'list': if ($x instanceof PyList) { return true; } break;
            case 'tuple': if ($x instanceof PyTuple) { return true; } break;
            case 'set':
            case 'frozenset': if ($x instanceof PySet) { return true; } break;
            case 'bytes':
            case 'memoryview': if ($x instanceof PyBytes && !($x instanceof PyBytearray)) { return true; } break;
            case 'bytearray': if ($x instanceof PyBytearray) { return true; } break;
            case 'object': return true;
            default: if ($n[0] === '\\' && \is_a($x, \substr($n, 1))) { return true; }
        }
    }
    return false;
}

function isinstance_($x, $types): bool
{
    foreach ($types instanceof PyTuple ? $types->a : [$types] as $c) {
        if ($c instanceof PyTuple ? isinstance_($x, $c) : isa($x, [$c instanceof PyClass ? '\\' . $c->php : $c->__name__])) {
            return true;
        }
    }
    return false;
}

function bound($obj, $name)
{
    return [$obj, $name];
}

/** Class.method as a value: its first argument is the object. It is the method itself, also while a test replaces it. */
function unbound(string $class, string $name): \Closure
{
    $key = Patch::key($class) . '.' . $name;
    return function ($self, ...$args) use ($key, $name) {
        $was = Patch::$fn[$key] ?? null;
        unset(Patch::$fn[$key]);
        try {
            return $self->$name(...$args);
        } finally {
            if ($was !== null) {
                Patch::$fn[$key] = $was;
            }
        }
    };
}

function getattr_($o, $name, $default = DEF)
{
    if (\is_object($o)) {
        if ($o instanceof PyModule || $o instanceof PyClass || $o instanceof PyType) {
            if ($o instanceof PyClass && \method_exists($o->php, $name)) {
                return [$o->php, $name];
            }
            try {
                return $o->$name;
            } catch (\Throwable $e) {
                if ($default !== DEF) {
                    return $default;
                }
                throw new AttributeError_("no attribute '" . $name . "'");
            }
        }
        if (isset($o->$name)) {
            return $o->$name;
        }
        if (\method_exists($o, $name)) {
            return [$o, $name];
        }
        if (\property_exists($o, $name)) {
            $r = new \ReflectionProperty($o, $name);
            return $r->isStatic() ? $r->getValue() : $o->$name;
        }
        if (\method_exists($o, '_get_' . $name)) {
            return $o->{'_get_' . $name}();
        }
        if (\method_exists($o, '__get')) {
            try {
                return $o->$name;
            } catch (AttributeError_ $e) {
                if ($default === DEF) {
                    throw $e;
                }
            }
        }
    } elseif (\is_string($o) && \function_exists('\\TsPy\\str_' . $name)) {
        return function (...$a) use ($o, $name) {
            return ('\\TsPy\\str_' . $name)($o, ...$a);
        };
    }
    if ($default !== DEF) {
        return $default;
    }
    throw new AttributeError_("'" . type_($o)->__name__ . "' object has no attribute '" . $name . "'");
}

function hasattr_($o, $name): bool
{
    try {
        getattr_($o, $name);
        return true;
    } catch (AttributeError_ $e) {
        return false;
    }
}

/** Cls.__new__(Cls): an instance whose __init__ did not run. */
function bare(string $class)
{
    return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
}

function setattr_($o, $name, $value): void
{
    if (\property_exists($o, $name) && !($o instanceof \stdClass)) {
        $p = new \ReflectionProperty($o, $name);
        if ($p->isStatic()) {              // a class attribute given another value through an instance
            $p->setValue(null, $value);
            return;
        }
    }
    $o->$name = $value;
}

function vars_($o)
{
    $d = new PyDict();
    foreach (\get_object_vars($o) as $k => $v) {
        $d->offsetSet((string)$k, $v);
    }
    return $d;
}

/** obj.__dict__.update(other): sets attributes. */
/** A dict of texts as a PHP array. */
function kv_array($d): array
{
    $out = [];
    foreach (kv($d) as $k => $v) {
        $out[$k] = $v;
    }
    return $out;
}

function set_attrs($o, $values): void
{
    foreach (kv($values) as $k => $v) {
        $o->$k = $v;
    }
}

/** object(): a thing equal to itself only. */
function object_()
{
    return new \stdClass();
}

function callable_($x): bool
{
    return $x instanceof PyClass || $x instanceof PyType || \is_callable($x);
}

function id_($x): int
{
    return \is_object($x) ? \spl_object_id($x) : \crc32(\serialize($x));
}

// ---- calls resolved at run time ----------------------------------------------------------------------------------------

function mcall($o, $name, ...$args)
{
    if (\is_string($o) || $o instanceof PyBytes) {
        if ($name === 'format') {
            return str_format($o, null, ...$args);
        }
        return ('\\TsPy\\str_' . $name)($o, ...$args);
    }
    if ($o instanceof PyClass) {
        return ([$o->php, $name])(...$args);
    }
    if ($o === null) {
        throw new AttributeError_("'NoneType' object has no attribute '" . $name . "'");
    }
    if (!\method_exists($o, $name) && isset($o->$name)) {
        return ($o->$name)(...$args);
    }
    return $o->$name(...$args);
}

function mcallkw($o, $name, array $args, array $kw)
{
    if ($o instanceof logging\Logger) {
        return $o->_with($name, $args, $kw);
    }
    if (\is_string($o) || $o instanceof PyBytes) {
        \array_unshift($args, $o);
        return callkw('\\TsPy\\str_' . $name, $args, $kw);
    }
    if (!\method_exists($o, $name) && isset($o->$name)) {
        return callkw($o->$name, $args, $kw);
    }
    return callkw([$o, $name], $args, $kw);
}

/** A call with keyword arguments to something only known at run time: parameters are found by reflection. */
function callkw($fn, array $args, array $kw)
{
    if ($fn instanceof functools\partial) {
        return callkw($fn->func, \array_merge($fn->args_, $args), $kw + $fn->kw);
    }
    if ($fn instanceof PyType) {
        if ($fn->__name__ === 'dict') {
            return dict_($args[0] ?? null, $kw);
        }
        if ($kw) {
            throw new TypeError_($fn->__name__ . '() takes no keyword arguments');
        }
        return $fn(...$args);
    }
    if ($fn instanceof PyClass) {
        $r = new \ReflectionClass($fn->php);
        $ctor = $r->getConstructor();
        return $r->newInstanceArgs($ctor ? place($ctor, $args, $kw) : $args);
    }
    if (\is_array($fn)) {
        $r = new \ReflectionMethod($fn[0], $fn[1]);
    } elseif (\is_object($fn) && !($fn instanceof \Closure)) {
        $r = new \ReflectionMethod($fn, '__invoke');
    } else {
        $r = new \ReflectionFunction(\is_string($fn) ? \ltrim($fn, '\\') : $fn);
    }
    return $fn(...place($r, $args, $kw));
}

/** The arguments in the order of the parameters: $_kw takes the names no parameter has, a last ...$rest the values left. */
function place(\ReflectionFunctionAbstract $r, array $args, array $kw): array
{
    $params = $r->getParameters();
    $out = [];
    $all = null;
    $last = $params ? \end($params) : null;
    $native = $last !== null && $last->isVariadic() && \strncmp((string)$r->getNamespaceName(), 'TsPy', 4) === 0;
    foreach ($params as $i => $p) {
        $name = $p->getName();
        if (\strncmp($name, '_k_', 3) === 0 || ($native && $p->isOptional() && $name !== '_kw' && !$p->isVariadic())) {     // keyword-only
            $name = $name[0] === '_' ? \substr($name, 3) : $name;
            if (\array_key_exists($name, $kw)) {
                $out[$i] = $kw[$name];
                unset($kw[$name]);
            } else {
                $out[$i] = $p->getDefaultValue();
            }
            continue;
        }
        if ($p->isVariadic()) {
            break;
        }
        if ($name === '_kw') {
            $all = $i;
            $out[$i] = null;
        } elseif ($args) {
            $out[$i] = \array_shift($args);
        } elseif (\array_key_exists($name, $kw)) {
            $out[$i] = $kw[$name];
            unset($kw[$name]);
        } elseif ($p->isDefaultValueAvailable()) {
            $out[$i] = $p->getDefaultValue();
        } elseif ($p->isOptional()) {
            break;                                  // PHP's own function: its defaults are not known
        } else {
            throw new TypeError_($r->getName() . "() missing argument '" . $name . "'");
        }
    }
    if ($all !== null) {
        $out[$all] = $kw ? kwpack($kw) : null;
    } elseif ($kw) {
        throw new TypeError_($r->getName() . "() got an unexpected keyword argument '" . \key($kw) . "'");
    }
    return \array_merge($out, $args);
}

function kwpack(array $kw)
{
    $d = new PyDict();
    foreach ($kw as $k => $v) {
        $d->offsetSet((string)$k, $v);
    }
    return $d;
}

/** f(a=1, **more): the names of `more` join the others, twice the same is an error. */
function kwmerge(array $kw, $more): array
{
    foreach (kv($more) as $k => $v) {
        if (\array_key_exists($k, $kw)) {
            throw new TypeError_("got multiple values for keyword argument '" . $k . "'");
        }
        $kw[$k] = $v;
    }
    return $kw;
}

// ---- truth and comparison -------------------------------------------------------------------------------------------------

function t($x): bool
{
    if (\is_string($x)) {
        return $x !== '';
    }
    if (\is_object($x)) {
        if ($x instanceof PyDict || $x instanceof PySet) {
            return (bool)$x->d;
        }
        if ($x instanceof PyList || $x instanceof PyTuple) {
            return (bool)$x->a;
        }
        if ($x instanceof PyBytes) {
            return $x->b !== '';
        }
        if ($x instanceof \Countable) {
            return \count($x) > 0;
        }
        return !($x instanceof datetime\timedelta) || $x->us !== 0;
    }
    return (bool)$x;           // null, bool, int, float (and callables, which are strings or arrays)
}

function bool_($x = false): bool
{
    return t($x);
}

function eq($a, $b): bool
{
    if ($a === $b) {
        return !\is_float($a) || !\is_nan($a);
    }
    if (\is_object($a)) {
        if (!\is_object($b)) {
            return \method_exists($a, '_eq') && $a->_eq($b);
        }
        if ($a instanceof PyTuple) {
            return $b instanceof PyTuple && eq_arrays($a->a, $b->a);
        }
        if ($a instanceof PyList) {
            return $b instanceof PyList && eq_arrays($a->a, $b->a);
        }
        if ($a instanceof PyDict) {
            if (!($b instanceof PyDict) || \count($a->d) !== \count($b->d)) {
                return false;
            }
            foreach ($a->d as $k => $v) {
                if (!\array_key_exists($k, $b->d) || !eq($v, $b->d[$k])) {
                    return false;
                }
            }
            return true;
        }
        if ($a instanceof PySet) {
            return $b instanceof PySet && \count($a->d) === \count($b->d) && !\array_diff_key($a->d, $b->d);
        }
        if ($a instanceof PyBytes) {
            return $b instanceof PyBytes && $a->b === $b->b;
        }
        if (\method_exists($a, '_eq')) {
            return $a->_eq($b);
        }
        return false;
    }
    if (\is_object($b) && \method_exists($b, '_eq')) {
        return $b->_eq($a);
    }
    if (\is_string($a) || \is_string($b) || $a === null || $b === null || \is_object($b) || \is_array($a) || \is_array($b)) {
        return \is_array($a) && \is_array($b) && \count($a) === 2 && \count($b) === 2 && $a[0] === $b[0] && $a[1] === $b[1];
    }
    return n($a) == n($b);     // int, float and bool compare by value
}

function eq_arrays(array $a, array $b): bool
{
    if (\count($a) !== \count($b)) {
        return false;
    }
    foreach ($a as $i => $v) {
        if ($v !== $b[$i] && !eq($v, $b[$i])) {
            return false;
        }
    }
    return true;
}

/** -1, 0 or 1; null when one side is NaN. */
function cmp($a, $b)
{
    if (\is_string($a) && \is_string($b)) {
        $c = \strcmp($a, $b);          // UTF-8 bytes sort as code points do
        return $c < 0 ? -1 : ($c > 0 ? 1 : 0);
    }
    if ((\is_int($a) || \is_float($a) || \is_bool($a)) && (\is_int($b) || \is_float($b) || \is_bool($b))) {
        $a = n($a);
        $b = n($b);
        if (\is_float($a) !== \is_float($b)) {   // PHP would round a large int to compare it to a float
            $f = \is_float($a) ? $a : $b;
            if ($f >= 9223372036854775808.0) {
                return \is_float($a) ? 1 : -1;
            }
            if ($f < -9223372036854775808.0) {
                return \is_float($a) ? -1 : 1;
            }
            if (($f >= 9007199254740992.0 || $f <= -9007199254740992.0) && \is_finite($f)) {
                return (\is_float($a) ? (int)$a : $a) <=> (\is_float($b) ? (int)$b : $b);
            }
        }
        if ((\is_float($a) && \is_nan($a)) || (\is_float($b) && \is_nan($b))) {
            return null;
        }
        return $a <=> $b;
    }
    if (\is_object($a) && \is_object($b)) {
        if (($a instanceof PyTuple && $b instanceof PyTuple) || ($a instanceof PyList && $b instanceof PyList)) {
            $x = $a->a;
            $y = $b->a;
            $n = \min(\count($x), \count($y));
            for ($i = 0; $i < $n; $i++) {
                if ($x[$i] === $y[$i] || eq($x[$i], $y[$i])) {
                    continue;
                }
                return cmp($x[$i], $y[$i]);
            }
            return \count($x) <=> \count($y);
        }
        if ($a instanceof PyBytes && $b instanceof PyBytes) {
            return \strcmp($a->b, $b->b) <=> 0;
        }
        if (\method_exists($a, '_cmp')) {
            $c = $a->_cmp($b);
            if ($c !== null) {
                return $c;
            }
        }
    }
    throw new TypeError_("'<' not supported between instances of '" . type_($a)->__name__ . "' and '" . type_($b)->__name__ . "'");
}

function lt($a, $b): bool
{
    if (\is_int($a) && \is_int($b)) {
        return $a < $b;
    }
    if ($a instanceof PySet && $b instanceof PySet) {
        return \count($a->d) < \count($b->d) && !\array_diff_key($a->d, $b->d);
    }
    return cmp($a, $b) === -1;
}

function gt($a, $b): bool
{
    if (\is_int($a) && \is_int($b)) {
        return $a > $b;
    }
    return $a instanceof PySet ? lt($b, $a) : cmp($a, $b) === 1;
}

function le($a, $b): bool
{
    if (\is_int($a) && \is_int($b)) {
        return $a <= $b;
    }
    if ($a instanceof PySet && $b instanceof PySet) {
        return !\array_diff_key($a->d, $b->d);
    }
    $c = cmp($a, $b);
    return $c !== null && $c <= 0;
}

function ge($a, $b): bool
{
    if (\is_int($a) && \is_int($b)) {
        return $a >= $b;
    }
    if ($a instanceof PySet) {
        return le($b, $a);
    }
    $c = cmp($a, $b);
    return $c !== null && $c >= 0;
}

/** `$x in $c` */
function in_($x, $c): bool
{
    if ($c instanceof PyDict || $c instanceof PySet) {
        return \array_key_exists(enc($x), $c->d);
    }
    if (\is_string($c)) {
        if (!\is_string($x)) {
            throw new TypeError_("'in <string>' requires string as left operand, not " . type_($x)->__name__);
        }
        return $x === '' || \strpos($c, $x) !== false;
    }
    if ($c instanceof PyTuple || $c instanceof PyList) {
        if (\is_string($x) || $x === null) {
            return \in_array($x, $c->a, true);
        }
        foreach ($c->a as $v) {
            if ($v === $x || eq($v, $x)) {
                return true;
            }
        }
        return false;
    }
    if ($c instanceof PyBytes) {
        $x = \is_int($x) ? \chr($x) : $x->b;
        return $x === '' || \strpos($c->b, $x) !== false;
    }
    if (\is_object($c) && \method_exists($c, '__contains__')) {
        return $c->__contains__($x);
    }
    if ($c instanceof \Traversable) {
        foreach ($c as $v) {
            if (eq($v, $x)) {
                return true;
            }
        }
        return false;
    }
    throw new TypeError_("argument of type '" . type_($c)->__name__ . "' is not iterable");
}

// ---- arithmetic --------------------------------------------------------------------------------------------------------

/** A number (True is 1), or TypeError. */
function n($x)
{
    if (\is_int($x) || \is_float($x)) {
        return $x;
    }
    if (\is_bool($x)) {
        return (int)$x;
    }
    if ($x instanceof datetime\timedelta) {
        return $x;
    }
    throw new TypeError_("unsupported operand type: '" . type_($x)->__name__ . "'");
}

/** A string, or TypeError: what `"..." + x` accepts. */
function s($x): string
{
    if (\is_string($x)) {
        return $x;
    }
    throw new TypeError_('can only concatenate str (not "' . type_($x)->__name__ . '") to str');
}

function add($a, $b)
{
    if ((\is_int($a) || \is_float($a)) && (\is_int($b) || \is_float($b))) {
        return $a + $b;
    }
    if (\is_string($a) && \is_string($b)) {
        return $a . $b;
    }
    if (\is_object($a) && \is_object($b)) {
        if ($a instanceof PyList && $b instanceof PyList) {
            return new PyList(\array_merge($a->a, $b->a));
        }
        if ($a instanceof PyTuple && $b instanceof PyTuple) {
            return new PyTuple(\array_merge($a->a, $b->a));
        }
        if ($a instanceof PyBytes && $b instanceof PyBytes) {
            return new PyBytes($a->b . $b->b);
        }
        if (\method_exists($a, '_add')) {
            return $a->_add($b);
        }
    }
    if (\is_string($a) || \is_string($b) || \is_object($a) || \is_object($b)) {
        throw new TypeError_("unsupported operand type(s) for +: '" . type_($a)->__name__ . "' and '" . type_($b)->__name__ . "'");
    }
    return n($a) + n($b);
}

/** a += b: lists grow in place. */
function iadd($a, $b)
{
    if ($a instanceof PyList) {
        $a->extend($b);
        return $a;
    }
    if ($a instanceof PyBytearray) {
        $a->b .= $b->b;
        return $a;
    }
    return add($a, $b);
}

function sub($a, $b)
{
    if ((\is_int($a) || \is_float($a)) && (\is_int($b) || \is_float($b))) {
        return $a - $b;
    }
    if ($a instanceof PySet) {
        return $a->difference($b);
    }
    if (\is_object($a) && \method_exists($a, '_sub')) {
        return $a->_sub($b);
    }
    return n($a) - n($b);
}

function isub($a, $b)
{
    if ($a instanceof PySet) {
        $a->difference_update($b);
        return $a;
    }
    return sub($a, $b);
}

function mul($a, $b)
{
    if ((\is_int($a) || \is_float($a)) && (\is_int($b) || \is_float($b))) {
        return $a * $b;
    }
    if (\is_int($a) && !\is_int($b)) {
        list($a, $b) = [$b, $a];
    }
    if (\is_string($a)) {
        return \str_repeat($a, \max(0, n($b)));
    }
    if ($a instanceof PyBytes) {
        return new PyBytes(\str_repeat($a->b, \max(0, $b)));
    }
    if ($a instanceof PyList || $a instanceof PyTuple) {
        $out = [];
        for ($i = 0; $i < $b; $i++) {
            foreach ($a->a as $v) {
                $out[] = $v;
            }
        }
        return $a instanceof PyList ? new PyList($out) : new PyTuple($out);
    }
    if ($a instanceof datetime\timedelta) {
        return $a->_mul($b);
    }
    return n($a) * n($b);
}

function div($a, $b)
{
    if (\is_object($a) && \method_exists($a, '_div')) {
        return $a->_div($b);
    }
    $b = n($b);
    if ($b == 0) {
        throw new ZeroDivisionError_('division by zero');
    }
    return (float)(n($a) / $b);
}

function floordiv($a, $b)
{
    if (\is_object($a) && \method_exists($a, '_floordiv')) {
        return $a->_floordiv($b);
    }
    $a = n($a);
    $b = n($b);
    if ($b == 0) {
        throw new ZeroDivisionError_('integer division or modulo by zero');
    }
    if (\is_int($a) && \is_int($b)) {
        $q = \intdiv($a, $b);
        return ($a % $b !== 0 && ($a < 0) !== ($b < 0)) ? $q - 1 : $q;
    }
    return \floor(($a - mod($a, $b)) / $b);
}

function mod($a, $b)
{
    if (\is_int($a) && \is_int($b)) {
        if ($b === 0) {
            throw new ZeroDivisionError_('integer division or modulo by zero');
        }
        $r = $a % $b;
        return $r !== 0 && ($r < 0) !== ($b < 0) ? $r + $b : $r;
    }
    if (\is_string($a)) {
        return percent($a, $b);
    }
    $a = n($a);
    $b = n($b);
    if (\is_int($a) && \is_int($b)) {
        return mod($a, $b);
    }
    if ($b == 0) {
        throw new ZeroDivisionError_('float modulo');
    }
    $r = \fmod($a, $b);
    return $r != 0 && ($r < 0) !== ($b < 0) ? $r + $b : (float)$r;
}

function divmod_($a, $b)
{
    return new PyTuple([floordiv($a, $b), mod($a, $b)]);
}

function pow_($a, $b, $m = null)
{
    if ($m !== null) {
        $a = mod($a, $m);
        $r = 1;
        while ($b > 0) {
            if ($b & 1) {
                $r = mod($r * $a, $m);
            }
            $a = mod($a * $a, $m);
            $b >>= 1;
        }
        return $r;
    }
    $a = n($a);
    $b = n($b);
    return \is_int($b) && $b < 0 ? (float)$a ** $b : $a ** $b;
}

function bor($a, $b)
{
    if ($a instanceof PySet) {
        return $a->union($b);
    }
    if ($a instanceof PyDict) {
        $c = $a->copy();
        $c->update($b);
        return $c;
    }
    if (\is_object($a) || \is_object($b)) {
        return big($a, $b)->_or(\is_object($a) ? $b : $a);
    }
    return \is_bool($a) && \is_bool($b) ? $a || $b : n($a) | n($b);
}

function ior($a, $b)
{
    if ($a instanceof PySet || $a instanceof PyDict) {
        $a->update($b);
        return $a;
    }
    return bor($a, $b);
}

function band($a, $b)
{
    if ($a instanceof PySet) {
        return $a->intersection($b);
    }
    if (\is_object($a) || \is_object($b)) {
        return big($a, $b)->_and(\is_object($a) ? $b : $a);
    }
    return \is_bool($a) && \is_bool($b) ? $a && $b : n($a) & n($b);
}

/** The one of two operands that is a 128-bit integer. */
function big($a, $b)
{
    foreach ([$a, $b] as $x) {
        if (\is_object($x) && \method_exists($x, '_and')) {
            return $x;
        }
    }
    throw new TypeError_("unsupported operand type(s): '" . type_($a)->__name__ . "' and '" . type_($b)->__name__ . "'");
}

function iand($a, $b)
{
    if ($a instanceof PySet) {
        $a->d = \array_intersect_key($a->d, set_of($b)->d);
        return $a;
    }
    return band($a, $b);
}

function bxor($a, $b)
{
    if ($a instanceof PySet) {
        return $a->symmetric_difference($b);
    }
    return \is_bool($a) && \is_bool($b) ? $a !== $b : n($a) ^ n($b);
}

function shl($a, $b)
{
    if ($b > 62 && $a === 1) {
        std('ipaddress');
        return ipaddress\BigBits::bit($b);       // the only shifts past 62 bits are masks for IPv6 addresses
    }
    return $b > 62 && $a !== 0 ? $a * 2.0 ** $b : n($a) << n($b);
}

function shr($a, $b)
{
    if (\is_object($a)) {
        return $a->_shr($b);
    }
    return $b > 63 ? ($a < 0 ? -1 : 0) : n($a) >> n($b);
}

function abs_($x)
{
    return $x instanceof datetime\timedelta ? $x->_abs() : \abs(n($x));
}

/** Python's round(): to the nearest, exact ties to even, on the number as it is stored. */
function round_($number, $ndigits = null)
{
    $x = n($number);
    if ($ndigits === null) {
        if (\is_int($x)) {
            return $x;
        }
        if (!\is_finite($x)) {
            throw \is_nan($x) ? new ValueError_('cannot convert float NaN to integer') : new OverflowError_('cannot convert float infinity to integer');
        }
        $f = \floor($x);
        $d = $x - $f;
        if ($d > 0.5 || ($d === 0.5 && \fmod($f, 2.0) !== 0.0)) {
            $f += 1;
        }
        return (int)$f;
    }
    if (\is_int($x) && $ndigits >= 0) {
        return $x;
    }
    if ($ndigits < 0) {
        $p = 10 ** -$ndigits;
        $r = round_($x / $p) * $p;
        return \is_int($x) ? (int)$r : (float)$r;
    }
    return \is_finite($x) && $ndigits < 300 ? (float)\sprintf('%.' . $ndigits . 'F', $x) : $x;
}

function int_($x = 0, $base = 10)
{
    if (\is_int($x)) {
        return $x;
    }
    if (\is_float($x)) {
        if (\is_nan($x)) {
            throw new ValueError_('cannot convert float NaN to integer');
        }
        if (\is_infinite($x)) {
            throw new OverflowError_('cannot convert float infinity to integer');
        }
        $f = $x < 0 ? \ceil($x) : \floor($x);
        return $f >= -9223372036854775808.0 && $f < 9223372036854775808.0 ? (int)$f : $f;  // beyond 64 bits: a float
    }
    if (\is_bool($x)) {
        return (int)$x;
    }
    if ($x instanceof PyBytes) {
        $x = $x->b;
    }
    if (\is_string($x)) {
        $s = str_strip($x);
        if ($base === 10) {
            if (\preg_match('/^[+-]?\d+(?:_\d+)*\z/', $s)) {
                $s = \str_replace('_', '', $s);
                if (\strlen($s) > 4301) {
                    throw new ValueError_('Exceeds the limit (4300 digits) for integer string conversion');
                }
                $i = (int)$s;
                return \strlen($s) < 19 || (\ltrim(\ltrim($s, '+-'), '0') ?: '0') === \ltrim((string)$i, '-') ? $i : (float)$s;
            }
            if (\preg_match('/^[+-]?\p{Nd}+\z/u', $s)) {        // digits of other scripts
                return int_(ascii_digits($s));
            }
        } else {
            $p = \strtolower($s);
            $neg = $p !== '' && $p[0] === '-';
            $p = \ltrim($p, '+-');
            foreach (['0x' => 16, '0o' => 8, '0b' => 2] as $mark => $b) {
                if (($base === $b || $base === 0) && \strncmp($p, $mark, 2) === 0) {
                    $p = \ltrim(\substr($p, 2), '_');
                    $base = $b;
                    break;
                }
            }
            if ($base === 0) {
                if (\preg_match('/^(?:[1-9](?:_?\d)*|0(?:_?0)*)\z/', $p)) {
                    return int_($s, 10);
                }
            } elseif ($p !== '' && \preg_match('/^[0-9a-z]+(?:_[0-9a-z]+)*\z/', $p)) {
                $p = \str_replace('_', '', $p);
                if (\strspn($p, \substr('0123456789abcdefghijklmnopqrstuvwxyz', 0, $base)) === \strlen($p)) {
                    $v = 0;
                    foreach (\str_split($p) as $c) {
                        $v = $v * $base + \intval($c, 36);     // past 64 bits: a float
                    }
                    return $neg ? -$v : $v;
                }
            }
        }
        throw new ValueError_('invalid literal for int() with base ' . $base . ': ' . repr_($x));
    }
    if (\is_object($x) && \method_exists($x, '__toInt')) {
        return $x->__toInt();
    }
    throw new TypeError_("int() argument must be a string, a bytes-like object or a real number, not '" . type_($x)->__name__ . "'");
}

/** "١٢" as "12": every digit of a script sits in a run of ten that starts at its zero. */
function ascii_digits(string $s): string
{
    return \preg_replace_callback('/[^\x00-\x7f]/u', function ($m) {
        $c = \mb_ord($m[0], 'UTF-8');
        $v = 0;
        while ($v < 9 && \preg_match('/^\p{Nd}\z/u', \mb_chr($c - $v - 1, 'UTF-8'))) {
            $v++;
        }
        return (string)$v;
    }, $s);
}

function float_($x = 0.0): float
{
    if (\is_int($x) || \is_float($x) || \is_bool($x)) {
        return (float)$x;
    }
    if ($x instanceof PyBytes) {
        $x = $x->b;
    }
    if (\is_string($x)) {
        $s = str_strip($x);
        if (\preg_match('/^[+-]?(?:\d+(?:_\d+)*\.?(?:\d+(?:_\d+)*)?|\.\d+(?:_\d+)*)(?:[eE][+-]?\d+(?:_\d+)*)?\z/', $s)) {
            return (float)\str_replace('_', '', $s);
        }
        if (\preg_match('/^([+-]?)(inf|infinity|nan)\z/i', $s, $m)) {
            $v = \strtolower($m[2]) === 'nan' ? \NAN : \INF;
            return $m[1] === '-' ? -$v : $v;
        }
        throw new ValueError_('could not convert string to float: ' . repr_($x));
    }
    throw new TypeError_("float() argument must be a string or a real number, not '" . type_($x)->__name__ . "'");
}

/** int.from_bytes(). More than 8 bytes: a float when it does not fit. */
function neg($x)
{
    if (\is_object($x)) {
        if (\method_exists($x, '_mul')) {
            return $x->_mul(-1);
        }
        throw new TypeError_("bad operand type for unary -: '" . type_($x)->__name__ . "'");
    }
    return -n($x);
}

function int_bit_length($x): int
{
    if ($x instanceof ipaddress\BigBits) {
        return \strlen(\ltrim(\implode('', \array_map(function ($c) {
            return \str_pad(\decbin(\ord($c)), 8, '0', \STR_PAD_LEFT);
        }, \str_split($x->b))), '0'));
    }
    return $x === 0 ? 0 : \strlen(\decbin(\abs($x)));
}

function int_to_bytes($x, $length = 1, $byteorder = 'big')
{
    if ($x < 0 || int_bit_length($x) > 8 * $length) {
        throw new OverflowError_($x < 0 ? "can't convert negative int to unsigned" : 'int too big to convert');
    }
    $b = $x instanceof ipaddress\BigBits ? $x->b : \pack('J', $x);
    $b = \substr(\str_pad($b, $length, "\0", \STR_PAD_LEFT), -$length);
    return new PyBytes($length === 0 ? '' : ($byteorder === 'big' ? $b : \strrev($b)));
}

function int_is_integer($x): bool
{
    return \is_int($x) || \floor($x) === (float)$x;
}

function int_from_bytes($b, $byteorder = 'big', $signed = false)
{
    $raw = $byteorder === 'big' ? $b->b : \strrev($b->b);
    $v = 0;
    foreach (\str_split($raw === '' ? "\0" : $raw) as $c) {
        $v = \is_int($v) && $v < 0x80000000000000 ? ($v << 8) | \ord($c) : $v * 256.0 + \ord($c);
    }
    if ($signed && $raw !== '' && \ord($raw[0]) >= 128) {
        $v -= 2 ** (8 * \strlen($raw));
    }
    return $v;
}

// ---- subscripts --------------------------------------------------------------------------------------------------------------

function idx($o, $k)
{
    if (\is_object($o)) {
        if ($o instanceof PyList || $o instanceof PyTuple) {
            if (!\is_int($k)) {
                if (\is_bool($k)) {
                    $k = (int)$k;
                } else {
                    throw new TypeError_(type_($o)->__name__ . ' indices must be integers or slices, not ' . type_($k)->__name__);
                }
            }
            if ($k < 0) {
                $k += \count($o->a);
            }
            if (isset($o->a[$k]) || \array_key_exists($k, $o->a)) {
                return $o->a[$k];
            }
            throw new IndexError_(type_($o)->__name__ . ' index out of range');
        }
        if ($o instanceof PyBytes) {
            $i = $k < 0 ? $k + \strlen($o->b) : $k;
            if ($i < 0 || !isset($o->b[$i])) {
                throw new IndexError_('index out of range');
            }
            return \ord($o->b[$i]);
        }
        if ($o instanceof \ArrayAccess) {
            return $o->offsetGet($k);
        }
        if (\method_exists($o, 'groups') && \method_exists($o, 'group')) {
            return $o->group($k);
        }
    }
    if (\is_string($o)) {
        if (!\is_int($k)) {
            throw new TypeError_('string indices must be integers');
        }
        $n = slen($o);
        $i = $k < 0 ? $k + $n : $k;
        if ($i < 0 || $i >= $n) {
            throw new IndexError_('string index out of range');
        }
        return $n === \strlen($o) ? $o[$i] : \mb_substr($o, $i, 1, 'UTF-8');
    }
    throw new TypeError_("'" . type_($o)->__name__ . "' object is not subscriptable");
}

function setidx($o, $k, $v): void
{
    if ($o instanceof PyList) {
        if ($k < 0) {
            $k += \count($o->a);
        }
        if ($k < 0 || $k >= \count($o->a)) {
            throw new IndexError_('list assignment index out of range');
        }
        $o->a[$k] = $v;
        return;
    }
    if (!($o instanceof \ArrayAccess) || $o instanceof PyTuple) {
        throw new TypeError_("'" . type_($o)->__name__ . "' object does not support item assignment");
    }
    $o->offsetSet($k, $v);
}

function delidx($o, $k): void
{
    if ($o instanceof PyList) {
        if ($k < 0) {
            $k += \count($o->a);
        }
        if ($k < 0 || $k >= \count($o->a)) {
            throw new IndexError_('list assignment index out of range');
        }
        \array_splice($o->a, $k, 1);
        return;
    }
    if ($o instanceof PyDict && !\array_key_exists(enc($k), $o->d)) {
        throw new KeyError_($k);
    }
    $o->offsetUnset($k);
}

/** [first index, number of items] of a slice without a step, or with a step of 1. */
function bounds(int $n, $a, $b): array
{
    $a = $a === null ? 0 : ($a < 0 ? \max(0, $a + $n) : \min($a, $n));
    $b = $b === null ? $n : ($b < 0 ? \max(0, $b + $n) : \min($b, $n));
    return [(int)$a, (int)\max(0, $b - $a)];
}

function slice($o, $a, $b, $step = null)
{
    if ($step !== null && $step !== 1) {
        $items = \is_string($o) ? \mb_str_split($o, 1, 'UTF-8') : ($o instanceof PyBytes ? ($o->b === '' ? [] : \str_split($o->b)) : arr($o));
        $n = \count($items);
        $out = [];
        if ($step > 0) {
            list($i, $count) = bounds($n, $a, $b);
            for ($end = $i + $count; $i < $end; $i += $step) {
                $out[] = $items[$i];
            }
        } else {
            $i = $a === null ? $n - 1 : ($a < 0 ? $a + $n : \min($a, $n - 1));
            $end = $b === null ? -1 : ($b < 0 ? \max(-1, $b + $n) : $b);
            for (; $i > $end; $i += $step) {
                $out[] = $items[$i];
            }
        }
        if (\is_string($o)) {
            return \implode('', $out);
        }
        return $o instanceof PyBytes ? new PyBytes(\implode('', $out)) : ($o instanceof PyTuple ? new PyTuple($out) : new PyList($out));
    }
    if (\is_string($o)) {
        $len = \strlen($o);
        if ($a === null && \is_int($b) && $b >= $len) {
            return $o;
        }
        $n = slen($o);
        list($at, $count) = bounds($n, $a, $b);
        return $n === $len ? (string)\substr($o, $at, $count) : \mb_substr($o, $at, $count, 'UTF-8');
    }
    if ($o instanceof PyList || $o instanceof PyTuple) {
        list($at, $count) = bounds(\count($o->a), $a, $b);
        $part = \array_slice($o->a, $at, $count);
        return $o instanceof PyList ? new PyList($part) : new PyTuple($part);
    }
    if ($o instanceof PyBytes) {
        list($at, $count) = bounds(\strlen($o->b), $a, $b);
        return new PyBytes((string)\substr($o->b, $at, $count));
    }
    if (\is_object($o) && \method_exists($o, '_slice')) {
        return $o->_slice($a, $b);
    }
    throw new TypeError_("'" . type_($o)->__name__ . "' object is not subscriptable");
}

function setslice($o, $a, $b, $step, $v): void
{
    if ($o instanceof PyBytearray) {
        list($at, $count) = bounds(\strlen($o->b), $a, $b);
        $o->b = \substr_replace($o->b, $v->b, $at, $count);
        return;
    }
    list($at, $count) = bounds(\count($o->a), $a, $b);
    \array_splice($o->a, $at, $count, arr($v));
}

function delslice($o, $a, $b, $step = null): void
{
    if ($o instanceof PyBytearray) {
        list($at, $count) = bounds(\strlen($o->b), $a, $b);
        $o->b = \substr($o->b, 0, $at) . \substr($o->b, $at + $count);
        return;
    }
    list($at, $count) = bounds(\count($o->a), $a, $b);
    \array_splice($o->a, $at, $count);
}

/** The $n values of $v as a PHP array; with $star, the one at that place takes what is left, as a list. */
function unpack($v, int $n, $star = null): array
{
    $a = $v instanceof PyTuple || $v instanceof PyList ? $v->a : arr($v);
    $c = \count($a);
    if ($star === null) {
        if ($c !== $n) {
            throw new ValueError_($c < $n ? 'not enough values to unpack (expected ' . $n . ', got ' . $c . ')' : 'too many values to unpack (expected ' . $n . ')');
        }
        return $a;
    }
    if ($c < $n - 1) {
        throw new ValueError_('not enough values to unpack (expected at least ' . ($n - 1) . ', got ' . $c . ')');
    }
    $rest = $c - ($n - 1);
    return \array_merge(\array_slice($a, 0, $star), [new PyList(\array_slice($a, $star, $rest))], \array_slice($a, $star + $rest));
}

// ---- iteration ------------------------------------------------------------------------------------------------------------------

/** Something `foreach` walks, giving Python's items. */
function iter($x)
{
    if ($x instanceof PyList || $x instanceof PyTuple) {
        return $x->a;
    }
    if ($x instanceof PyDict) {
        return $x->k ? \iterator_to_array(dict_keys($x), false) : \array_keys($x->d);
    }
    if ($x instanceof PySet) {
        return \array_values($x->d);
    }
    if ($x instanceof PyBytes) {
        return $x->b === '' ? [] : \array_values(\unpack('C*', $x->b));
    }
    if ($x instanceof \Traversable || \is_array($x)) {
        return $x;
    }
    if (\is_string($x)) {
        return $x === '' ? [] : \mb_str_split($x, 1, 'UTF-8');
    }
    throw new TypeError_("'" . type_($x)->__name__ . "' object is not iterable");
}

function dict_keys(PyDict $x)
{
    foreach ($x->d as $e => $_) {
        yield $x->k[$e] ?? $e;
    }
}

/** The items of $x as a PHP list. */
function arr($x): array
{
    $i = iter($x);
    if (\is_array($i)) {
        return $i;
    }
    return \iterator_to_array($i, false);
}

/** `for k, v in d.items()`: key => value. */
function kv($x)
{
    if ($x instanceof PyDict) {
        return $x->k ? kv_encoded($x) : $x->d;
    }
    if (\is_object($x) && \method_exists($x, 'items')) {
        return kv_pairs($x->items());
    }
    throw new AttributeError_("'" . type_($x)->__name__ . "' object has no attribute 'items'");
}

function kv_encoded(PyDict $x)
{
    foreach ($x->d as $e => $v) {
        yield $x->k[$e] ?? $e => $v;
    }
}

function kv_pairs($items)
{
    foreach (iter($items) as $p) {
        yield $p->a[0] => $p->a[1];
    }
}

/** The [key, value] arrays of a dict, for `{**a, "b": 1}`. */
function pairs($x): array
{
    $out = [];
    foreach (kv($x) as $k => $v) {
        $out[] = [$k, $v];
    }
    return $out;
}

/** An iterator that remembers its place: iter(x), and what next() takes. */
final class PyIter implements \IteratorAggregate
{
    private $it;
    private $held = false;     // next() gave the current item: move on before the next one

    public function __construct($x)
    {
        $x = iter($x);
        $this->it = \is_array($x) ? new \ArrayIterator($x) : ($x instanceof \IteratorAggregate ? $x->getIterator() : $x);
        if (!($this->it instanceof \Generator)) {
            $this->it->rewind();
        }
    }

    public function throw($e)
    {
        throw $e;
    }

    public function next_($default)
    {
        if ($this->held) {
            $this->it->next();
        }
        $this->held = $this->it->valid();
        if ($this->held) {
            return $this->it->current();
        }
        if ($default === DEF) {
            throw new StopIteration_();
        }
        return $default;
    }

    public function getIterator(): \Traversable
    {
        if ($this->held) {
            $this->it->next();
            $this->held = false;
        }
        while ($this->it->valid()) {
            yield $this->it->current();
            $this->it->next();
        }
    }
}

function iter_($x)
{
    return $x instanceof PyIter ? $x : new PyIter($x);
}

/** next(it, default) on a generator made for this call: it is looked at once and dropped, so it never moves on. */
/**
 * The first key of an array that loses its first items one by one: array_key_first() walks over the holes they leave,
 * the array's own pointer moves on when its item goes (nothing else here moves it).
 */
function first_key(array &$a)
{
    $k = \key($a);
    if ($k === null) {
        \reset($a);
        $k = \key($a);
    }
    return $k;
}

/** next(iter(x)), next(iter(d.values())) or next(iter(d.items())), without copying a large dict. */
function first($x, string $what = '', $default = DEF)
{
    if ($x instanceof PyDict && \get_parent_class($x) !== PyIter::class) {
        $k = first_key($x->d);
        if ($k !== null) {
            return $what === 'values' ? $x->d[$k] : ($what === 'items' ? new PyTuple([$x->k[$k] ?? $k, $x->d[$k]]) : $x->k[$k] ?? $k);
        }
    } else {
        foreach (iter($what === '' ? $x : $x->$what()) as $v) {
            return $v;
        }
    }
    if ($default === DEF) {
        throw new StopIteration_();
    }
    return $default;
}

function next_($it, $default = DEF)
{
    if ($it instanceof PyIter) {
        return $it->next_($default);
    }
    if (\is_object($it) && \method_exists($it, '__next__')) {
        try {
            return $it->__next__();
        } catch (StopIteration_ $e) {
            if ($default === DEF) {
                throw $e;
            }
            return $default;
        }
    }
    if ($it instanceof \Generator) {
        if ($it->valid()) {
            return $it->current();
        }
        if ($default === DEF) {
            throw new StopIteration_();
        }
        return $default;
    }
    throw new TypeError_("'" . type_($it)->__name__ . "' object is not an iterator");
}

function enumerate_($iterable, $start = 0)
{
    foreach (iter($iterable) as $v) {
        yield new PyTuple([$start++, $v]);
    }
}

function range_($a, $b = null, $step = 1)
{
    if ($b === null) {
        $b = $a;
        $a = 0;
    }
    if ($step === 1) {
        return $b > $a ? new PyList(\range($a, $b - 1)) : new PyList();
    }
    if ($step === 0) {
        throw new ValueError_('range() arg 3 must not be zero');
    }
    $out = [];
    for ($i = $a; $step > 0 ? $i < $b : $i > $b; $i += $step) {
        $out[] = $i;
    }
    return new PyList($out);
}

function zip_(...$its)
{
    if (!$its) {
        return;
    }
    foreach ($its as $i => $x) {
        if (\is_array($x)) {
            $its[$i] = new \ArrayIterator($x);
        } elseif ($x instanceof \IteratorAggregate) {
            $its[$i] = $x->getIterator();
        }
    }
    while (true) {
        $row = [];
        foreach ($its as $x) {
            if (!$x->valid()) {
                return;
            }
            $row[] = $x->current();
        }
        yield new PyTuple($row);
        foreach ($its as $x) {
            $x->next();
        }
    }
}

function map_($fn, $it)
{
    foreach (iter($it) as $v) {
        yield $fn($v);
    }
}

function filter_($fn, $it)
{
    foreach (iter($it) as $v) {
        if (t($fn === null ? $v : $fn($v))) {
            yield $v;
        }
    }
}

function reversed_($x)
{
    return new PyList(\array_reverse(arr($x)));
}

/** Sorted as Python does: stable, and equal items keep their order with reverse too. */
function sort_array(array $a, $key = null, $reverse = false): array
{
    if (\count($a) < 2) {
        return $a;
    }
    $keys = $key === null ? $a : \array_map($key, $a);
    $kind = kind_of($keys);
    $dir = $reverse ? \SORT_DESC : \SORT_ASC;
    $order = \range(0, \count($a) - 1);
    if ($kind !== null) {
        \array_multisort($keys, $dir, $kind, $order, \SORT_ASC, \SORT_NUMERIC);
    } elseif (($columns = columns_of($keys)) !== null) {
        $args = [];
        foreach ($columns as $i => $c) {
            $args[] = &$columns[$i][0];
            $args[] = $dir;
            $args[] = $c[1];
        }
        $args[] = &$order;
        $args[] = \SORT_ASC;
        $args[] = \SORT_NUMERIC;
        \array_multisort(...$args);
    } else {
        \usort($order, function ($i, $j) use ($keys, $reverse) {
            $c = cmp($keys[$i], $keys[$j]);
            return $c ? ($reverse ? -$c : $c) : $i - $j;
        });
    }
    $out = [];
    foreach ($order as $i) {
        $out[] = $a[$i];
    }
    return $out;
}

/** SORT_STRING or SORT_NUMERIC when every value is a string, or a number PHP orders as Python does; else null. */
function kind_of(array $keys)
{
    $first = \reset($keys);
    if (\is_string($first)) {
        foreach ($keys as $k) {
            if (!\is_string($k)) {
                return null;
            }
        }
        return \SORT_STRING;
    }
    foreach ($keys as $k) {
        if (!(\is_int($k) && $k < 9007199254740992 && $k > -9007199254740992) && !(\is_float($k) && !\is_nan($k))) {
            return null;
        }
    }
    return \SORT_NUMERIC;
}

/** Keys that are tuples of the same length with one kind of value per place: one array per place, for array_multisort. */
function columns_of(array $keys)
{
    $n = $keys[0] instanceof PyTuple ? \count($keys[0]->a) : 0;
    if ($n === 0 || $n > 6) {
        return null;
    }
    foreach ($keys as $k) {
        if (!($k instanceof PyTuple) || \count($k->a) !== $n) {
            return null;
        }
    }
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $c = [];
        foreach ($keys as $k) {
            $c[] = $k->a[$i];
        }
        $kind = kind_of($c);
        if ($kind === null) {
            return null;
        }
        $out[] = [$c, $kind];
    }
    return $out;
}

function sorted_($iterable, $key = null, $reverse = false)
{
    return new PyList(sort_array(arr($iterable), $key, t($reverse)));
}

function sum_($iterable, $start = 0)
{
    foreach (iter($iterable) as $v) {
        $start = \is_int($v) && \is_int($start) ? $start + $v : add($start, $v);
    }
    return $start;
}

function any_($iterable): bool
{
    foreach (iter($iterable) as $v) {
        if (t($v)) {
            return true;
        }
    }
    return false;
}

function all_($iterable): bool
{
    foreach (iter($iterable) as $v) {
        if (!t($v)) {
            return false;
        }
    }
    return true;
}

function best($items, $key, $default, int $sign, string $name)
{
    $found = false;
    $best = $bk = null;
    foreach ($items as $v) {
        $k = $key === null ? $v : $key($v);
        if (!$found || cmp($k, $bk) === $sign) {
            $best = $v;
            $bk = $k;
            $found = true;
        }
    }
    if (!$found) {
        if ($default === DEF) {
            throw new ValueError_($name . '() arg is an empty sequence');
        }
        return $default;
    }
    return $best;
}

function max_($items, $key = null, $default = DEF)
{
    return best($items, $key, $default, 1, 'max');
}

function min_($items, $key = null, $default = DEF)
{
    return best($items, $key, $default, -1, 'min');
}

/** The characters of a text. A loop over its positions asks for the same text again and again. */
function slen(string $s): int
{
    static $last = '';
    static $n = 0;
    if ($s !== $last) {
        $last = $s;
        $n = \mb_strlen($s, 'UTF-8');
    }
    return $n;
}

function len_($x): int
{
    if (\is_string($x)) {
        return slen($x);
    }
    if ($x instanceof PyList || $x instanceof PyTuple) {
        return \count($x->a);
    }
    if ($x instanceof PyDict || $x instanceof PySet) {
        return \count($x->d);
    }
    if ($x instanceof PyBytes) {
        return \strlen($x->b);
    }
    if ($x instanceof \Countable) {
        return \count($x);
    }
    throw new TypeError_("object of type '" . type_($x)->__name__ . "' has no len()");
}

function print_(array $args, array $kw = []): void
{
    $text = \implode($kw['sep'] ?? ' ', \array_map('\\TsPy\\str_', $args)) . ($kw['end'] ?? "\n");
    if (isset($kw['file'])) {
        $kw['file']->write($text);
        if (t($kw['flush'] ?? false)) {
            $kw['file']->flush();
        }
        return;
    }
    std('sys');
    sys\_G::$stdout->write($text);
}

// ---- containers -----------------------------------------------------------------------------------------------------------------------

/**
 * A dict key as a PHP array key. Ints stay ints and strings stay strings, except the strings PHP would turn into ints;
 * everything else becomes a string starting with \0, whose original is kept beside.
 */
function enc($k)
{
    if (\is_string($k)) {
        if ($k === '' || ($c = $k[0]) > '9') {
            return $k;
        }
        return $c === "\0" || (string)(int)$k === $k ? "\0s" . $k : $k;
    }
    if (\is_int($k)) {
        return $k;
    }
    if (\is_bool($k)) {
        return (int)$k;
    }
    if ($k === null) {
        return "\0n";
    }
    if (\is_float($k)) {
        return \floor($k) === $k && \abs($k) < 9.2e18 ? (int)$k : "\0f" . frepr($k);
    }
    if ($k instanceof PyTuple) {
        $s = "\0t";
        foreach ($k->a as $v) {
            $e = enc($v);
            $s .= \is_int($e) ? 'i' . $e . ';' : \strlen($e) . ':' . $e;
        }
        return $s;
    }
    if ($k instanceof PyBytes && !($k instanceof PyBytearray)) {
        return "\0b" . $k->b;
    }
    if ($k instanceof PyList || $k instanceof PyDict || $k instanceof PyBytearray) {
        throw new TypeError_("unhashable type: '" . type_($k)->__name__ . "'");
    }
    if ($k instanceof PySet) {
        $e = \array_map('strval', \array_keys($k->d));
        \sort($e, \SORT_STRING);
        return "\0z" . \implode("\0", $e);
    }
    if (\is_object($k)) {
        return \method_exists($k, '_hash') ? "\0h" . $k->_hash() : "\0o" . \spl_object_id($k);
    }
    return "\0c" . \json_encode($k);     // a method, as [object, name]
}

class PyDict implements \ArrayAccess, \Countable, \IteratorAggregate
{
    public $d = [];      // encoded key => value
    public $k = [];      // encoded key => key, only for the keys enc() changed

    public function __construct($x = null)
    {
        if ($x !== null) {
            $this->update($x);
        }
    }

    #[\ReturnTypeWillChange]
    public function offsetGet($k)
    {
        $e = enc($k);
        if (isset($this->d[$e]) || \array_key_exists($e, $this->d)) {
            return $this->d[$e];
        }
        return $this->__missing__($k);
    }

    public function __missing__($k)
    {
        throw new KeyError_($k);
    }

    public function offsetSet($k, $v): void
    {
        $e = enc($k);
        $this->d[$e] = $v;
        if ($e !== $k) {
            $this->k[$e] = $k;
        }
    }

    public function offsetExists($k): bool
    {
        return \array_key_exists(enc($k), $this->d);
    }

    public function offsetUnset($k): void
    {
        $e = enc($k);
        unset($this->d[$e], $this->k[$e]);
    }

    public function count(): int
    {
        return \count($this->d);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator(iter($this));
    }

    public function get($k, $default = null)
    {
        $e = enc($k);
        return $this->d[$e] ?? (\array_key_exists($e, $this->d) ? null : $default);
    }

    public function items()
    {
        $out = [];
        foreach ($this->d as $e => $v) {
            $out[] = new PyTuple([$this->k[$e] ?? $e, $v]);
        }
        return new PyList($out);
    }

    public function keys()
    {
        $s = new PySet();
        foreach ($this->d as $e => $_) {
            $s->d[$e] = $this->k[$e] ?? $e;
        }
        return $s;
    }

    public function values()
    {
        return new PyList(\array_values($this->d));
    }

    public function pop($k, $default = DEF)
    {
        $e = enc($k);
        if (\array_key_exists($e, $this->d)) {
            $v = $this->d[$e];
            unset($this->d[$e], $this->k[$e]);
            return $v;
        }
        if ($default === DEF) {
            throw new KeyError_($k);
        }
        return $default;
    }

    public function popitem($last = true)
    {
        if (!$this->d) {
            throw new KeyError_('popitem(): dictionary is empty');
        }
        $e = $last ? \array_key_last($this->d) : first_key($this->d);
        $out = new PyTuple([$this->k[$e] ?? $e, $this->d[$e]]);
        unset($this->d[$e], $this->k[$e]);
        return $out;
    }

    public function setdefault($k, $default = null)
    {
        $e = enc($k);
        if (!\array_key_exists($e, $this->d)) {
            $this->offsetSet($k, $default);
            return $default;
        }
        return $this->d[$e];
    }

    public function update($x = null, array $kw = []): void
    {
        if ($x instanceof PyDict) {
            foreach ($x->d as $e => $v) {
                $this->d[$e] = $v;
            }
            if ($x->k) {
                $this->k = $x->k + $this->k;
            }
        } elseif (\is_object($x) && \method_exists($x, 'keys')) {
            foreach (iter($x->keys()) as $k) {
                $this->offsetSet($k, $x[$k]);
            }
        } elseif ($x !== null) {
            foreach (iter($x) as $p) {
                list($k, $v) = unpack($p, 2);
                $this->offsetSet($k, $v);
            }
        }
        foreach ($kw as $k => $v) {
            $this->offsetSet((string)$k, $v);
        }
    }

    public function copy()
    {
        return clone $this;
    }

    public function clear(): void
    {
        $this->d = $this->k = [];
    }

    public function __contains__($k): bool
    {
        return \array_key_exists(enc($k), $this->d);
    }

    public function move_to_end($k, $last = true): void
    {
        $e = enc($k);
        if (!\array_key_exists($e, $this->d)) {
            throw new KeyError_($k);
        }
        $v = $this->d[$e];
        unset($this->d[$e]);
        $this->d = $last ? $this->d + [$e => $v] : [$e => $v] + $this->d;
    }
}

/** A dict from a PHP array whose keys are plain names. */
function d(array $a)
{
    $x = new PyDict();
    $x->d = $a;
    return $x;
}

/** A dict from [key, value] arrays. */
function dp(array $pairs)
{
    $x = new PyDict();
    foreach ($pairs as $p) {
        $x->offsetSet($p[0], $p[1]);
    }
    return $x;
}

function dict_($x = null, array $kw = [])
{
    $d = new PyDict();
    if ($x instanceof PyDict) {
        $d->d = $x->d;
        $d->k = $x->k;
    } elseif ($x !== null) {
        $d->update($x);
    }
    foreach ($kw as $k => $v) {
        $d->offsetSet((string)$k, $v);
    }
    return $d;
}

function dict_fromkeys($keys, $value = null)
{
    $d = new PyDict();
    foreach (iter($keys) as $k) {
        $d->offsetSet($k, $value);
    }
    return $d;
}

class PyList implements \ArrayAccess, \Countable, \IteratorAggregate
{
    public $a;

    public function __construct($a = [])
    {
        $this->a = \is_array($a) ? $a : arr($a);
    }

    #[\ReturnTypeWillChange]
    public function offsetGet($i)
    {
        return idx($this, $i);
    }

    public function offsetSet($i, $v): void
    {
        setidx($this, $i, $v);
    }

    public function offsetExists($i): bool
    {
        return isset($this->a[$i]);
    }

    public function offsetUnset($i): void
    {
        delidx($this, $i);
    }

    public function count($x = DEF): int
    {
        if ($x === DEF) {
            return \count($this->a);
        }
        $n = 0;
        foreach ($this->a as $v) {
            $n += eq($v, $x) ? 1 : 0;
        }
        return $n;
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->a);
    }

    public function append($v): void
    {
        $this->a[] = $v;
    }

    public function extend($x): void
    {
        foreach (iter($x) as $v) {
            $this->a[] = $v;
        }
    }

    public function insert($i, $v): void
    {
        $n = \count($this->a);
        \array_splice($this->a, $i < 0 ? \max(0, $i + $n) : \min($i, $n), 0, [$v]);
    }

    public function pop($i = -1)
    {
        if (!$this->a) {
            throw new IndexError_('pop from empty list');
        }
        if ($i === -1) {
            return \array_pop($this->a);
        }
        $v = idx($this, $i);
        delidx($this, $i);
        return $v;
    }

    public function remove($x): void
    {
        \array_splice($this->a, $this->index($x), 1);
    }

    public function index($x, $start = 0)
    {
        foreach ($this->a as $i => $v) {
            if ($i >= $start && eq($v, $x)) {
                return $i;
            }
        }
        throw new ValueError_(repr_($x) . ' is not in list');
    }

    public function sort($key = null, $reverse = false): void
    {
        $this->a = sort_array($this->a, $key, t($reverse));
    }

    public function reverse(): void
    {
        $this->a = \array_reverse($this->a);
    }

    public function copy()
    {
        return new PyList($this->a);
    }

    public function clear(): void
    {
        $this->a = [];
    }
}

class PyTuple implements \ArrayAccess, \Countable, \IteratorAggregate
{
    public $a;

    public function __construct($a = [])
    {
        $this->a = \is_array($a) ? $a : arr($a);
    }

    #[\ReturnTypeWillChange]
    public function offsetGet($i)
    {
        return idx($this, $i);
    }

    public function offsetSet($i, $v): void
    {
        throw new TypeError_("'tuple' object does not support item assignment");
    }

    public function offsetExists($i): bool
    {
        return isset($this->a[$i]);
    }

    public function offsetUnset($i): void
    {
        throw new TypeError_("'tuple' object doesn't support item deletion");
    }

    public function count($x = DEF): int
    {
        return $x === DEF ? \count($this->a) : (new PyList($this->a))->count($x);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->a);
    }

    public function index($x, $start = 0)
    {
        return (new PyList($this->a))->index($x, $start);
    }
}

/** Base of the translated NamedTuple classes: fields by name and by place. */
class NamedTuple extends PyTuple
{
    const FIELDS = [];

    public function _asdict()
    {
        return d(\array_combine(static::FIELDS, $this->a));
    }

    public function _replace(...$args)
    {
        throw new NotImplementedError_('_replace() takes keywords');
    }

    public function _with(array $kw)
    {
        $a = \array_combine(static::FIELDS, $this->a);
        foreach ($kw as $k => $v) {
            if (!\array_key_exists($k, $a)) {
                throw new ValueError_('Got unexpected field names: ' . $k);
            }
            $a[$k] = $v;
        }
        return new static(...\array_values($a));
    }

    public function __get($name)
    {
        return $name === '_fields' ? new PyTuple(static::FIELDS) : missing_attr($this, $name);
    }
}

class PySet implements \Countable, \IteratorAggregate
{
    public $d = [];      // encoded value => value

    public function __construct($x = [])
    {
        if ($x instanceof PySet) {
            $this->d = $x->d;
            return;
        }
        foreach (\is_array($x) ? $x : iter($x) as $v) {
            $this->d[enc($v)] = $v;
        }
    }

    public function count(): int
    {
        return \count($this->d);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator(\array_values($this->d));
    }

    public function add($v): void
    {
        $e = enc($v);
        if (!isset($this->d[$e])) {
            $this->d[$e] = $v;
        }
    }

    public function discard($v): void
    {
        unset($this->d[enc($v)]);
    }

    public function remove($v): void
    {
        $e = enc($v);
        if (!\array_key_exists($e, $this->d)) {
            throw new KeyError_($v);
        }
        unset($this->d[$e]);
    }

    public function pop()
    {
        if (!$this->d) {
            throw new KeyError_('pop from an empty set');
        }
        return \array_shift($this->d);
    }

    public function update(...$others): void
    {
        foreach ($others as $x) {
            if ($x instanceof PySet) {
                $this->d += $x->d;
                continue;
            }
            foreach (iter($x) as $v) {
                $this->d[enc($v)] = $v;
            }
        }
    }

    public function union(...$others)
    {
        $s = clone $this;
        $s->update(...$others);
        return $s;
    }

    public function intersection($x)
    {
        $s = new PySet();
        $s->d = \array_intersect_key($this->d, set_of($x)->d);
        return $s;
    }

    public function difference($x)
    {
        $s = new PySet();
        $s->d = \array_diff_key($this->d, set_of($x)->d);
        return $s;
    }

    public function difference_update($x): void
    {
        $this->d = \array_diff_key($this->d, set_of($x)->d);
    }

    public function symmetric_difference($x)
    {
        $o = set_of($x)->d;
        $s = new PySet();
        $s->d = \array_diff_key($this->d, $o) + \array_diff_key($o, $this->d);
        return $s;
    }

    public function issubset($x): bool
    {
        return !\array_diff_key($this->d, set_of($x)->d);
    }

    public function issuperset($x): bool
    {
        return !\array_diff_key(set_of($x)->d, $this->d);
    }

    public function isdisjoint($x): bool
    {
        return !\array_intersect_key($this->d, set_of($x)->d);
    }

    public function copy()
    {
        return clone $this;
    }

    public function clear(): void
    {
        $this->d = [];
    }
}

function set_of($x): PySet
{
    return $x instanceof PySet ? $x : new PySet($x);
}

/** bytes: kept apart from text, as Python does. */
class PyBytes implements \Countable
{
    public $b;

    public function __construct(string $b = '')
    {
        $this->b = $b;
    }

    public function count($x = DEF): int
    {
        return $x === DEF ? \strlen($this->b) : \substr_count($this->b, $x->b);
    }

    public function hex(): string
    {
        return \bin2hex($this->b);
    }

    public function tobytes()
    {
        return new PyBytes($this->b);
    }
}

final class PyBytearray extends PyBytes
{
    public function append(int $v): void
    {
        $this->b .= \chr($v);
    }

    public function extend($x): void
    {
        $this->b .= bytes_($x)->b;
    }

    public function clear(): void
    {
        $this->b = '';
    }
}

function b(string $raw)
{
    return new PyBytes($raw);
}

function raw_bytes($x, $encoding = null, $errors = 'strict'): string
{
    if ($x instanceof PyBytes) {
        return $x->b;
    }
    if (\is_int($x)) {
        return \str_repeat("\0", $x);
    }
    if (\is_string($x)) {
        if ($encoding === null) {
            throw new TypeError_('string argument without an encoding');
        }
        return str_encode($x, $encoding, $errors)->b;
    }
    $out = '';
    foreach (iter($x) as $v) {
        if ($v < 0 || $v > 255) {
            throw new ValueError_('bytes must be in range(0, 256)');
        }
        $out .= \chr($v);
    }
    return $out;
}

function bytes_($x = 0, $encoding = null, $errors = 'strict')
{
    return new PyBytes(raw_bytes($x, $encoding, $errors));
}

function bytes_fromhex($s)
{
    $raw = @\hex2bin(\preg_replace('/\s+/', '', $s));
    if ($raw === false) {
        throw new ValueError_('non-hexadecimal number found in fromhex() arg');
    }
    return new PyBytes($raw);
}

function bytearray_($x = 0, $encoding = null, $errors = 'strict')
{
    return new PyBytearray(raw_bytes($x, $encoding, $errors));
}

function memoryview_($x)
{
    return $x;
}

function open_($file, $mode = 'r', $buffering = -1, $encoding = null, $errors = null, $newline = null)
{
    std('io');
    return io\open($file, $mode, $buffering, $encoding, $errors, $newline);
}

/** functools.lru_cache around a function of this program. */
final class LruCache
{
    private $fn;
    private $max;
    private $c = [];
    private $hits = 0;
    private $misses = 0;

    public function __construct($fn, $max)
    {
        $this->fn = $fn;
        $this->max = $max;
        self::$all[$fn] = $this;
    }

    public static $all = [];

    public function call(array $args)
    {
        $k = \count($args) === 1 && \is_string($args[0]) ? enc($args[0]) : enc(new PyTuple($args));
        if (isset($this->c[$k]) || \array_key_exists($k, $this->c)) {
            $v = $this->c[$k];
            $this->hits++;
            if (\count($this->c) * 2 > $this->max) {      // near the limit, the order of use starts to matter
                unset($this->c[$k]);
                $this->c[$k] = $v;
            }
            return $v;
        }
        $v = ($this->fn)(...$args);
        $this->misses++;
        if ($this->max !== null && \count($this->c) >= $this->max) {
            unset($this->c[first_key($this->c)]);
        }
        return $this->c[$k] = $v;
    }

    public function cache_clear(): void
    {
        $this->c = [];
        $this->hits = $this->misses = 0;
    }

    public function cache_info()
    {
        return object_of(['hits' => $this->hits, 'maxsize' => $this->max, 'currsize' => \count($this->c), 'misses' => $this->misses]);
    }
}

/** The cache of a function that has one, by the function's name (an empty one before its first call). */
function lru_of(string $fn)
{
    return LruCache::$all[$fn] ?? new LruCache($fn, 0);
}

function object_of(array $values)
{
    return (object)$values;
}

function lru($fn, $max)
{
    return new LruCache($fn, $max);
}

require_once __DIR__ . '/text.php';
