<?php
/** collections, contextlib, copy, functools, heapq, importlib, math, string, struct, sys, threading and subprocess. */
namespace TsPy\collections;

use TsPy as P;

class defaultdict extends P\PyDict
{
    public $default_factory;

    public function __construct($default_factory = null, $x = null)
    {
        $this->default_factory = $default_factory;
        parent::__construct($x);
    }

    public function __missing__($k)
    {
        if ($this->default_factory === null) {
            throw new P\KeyError_($k);
        }
        $v = ($this->default_factory)();
        $this->offsetSet($k, $v);
        return $v;
    }
}

class OrderedDict extends P\PyDict {}

class Counter extends P\PyDict
{
    public function __missing__($k)
    {
        return 0;
    }

    public function update($x = null, array $kw = []): void
    {
        if ($x instanceof P\PyDict) {
            foreach (P\kv($x) as $k => $n) {
                $this->offsetSet($k, $this->offsetGet($k) + $n);
            }
        } elseif ($x !== null) {
            foreach (P\iter($x) as $v) {
                $e = P\enc($v);
                if (isset($this->d[$e])) {
                    $this->d[$e]++;
                } else {
                    $this->offsetSet($v, 1);
                }
            }
        }
    }

    public function subtract($x): void
    {
        foreach (P\kv($x instanceof P\PyDict ? $x : new Counter($x)) as $k => $n) {
            $this->offsetSet($k, $this->offsetGet($k) - $n);
        }
    }

    public function most_common($n = null)
    {
        $items = P\sort_array($this->items()->a, function ($p) {
            return $p->a[1];
        }, true);
        return new P\PyList($n === null ? $items : \array_slice($items, 0, \max(0, $n)));
    }

    public function elements()
    {
        foreach (P\kv($this) as $k => $n) {
            for ($i = 0; $i < $n; $i++) {
                yield $k;
            }
        }
    }

    public function total()
    {
        return \array_sum($this->d);
    }

    public function _add($o)
    {
        $c = new Counter();
        foreach ([$this, $o] as $x) {
            foreach (P\kv($x) as $k => $n) {
                $c->offsetSet($k, $c->offsetGet($k) + $n);
            }
        }
        foreach ($c->d as $e => $n) {
            if ($n <= 0) {
                unset($c->d[$e], $c->k[$e]);
            }
        }
        return $c;
    }
}

namespace TsPy\contextlib;

final class suppress
{
    private $types;

    public function __construct(...$types)
    {
        $this->types = $types;
    }

    public function __enter__()
    {
        return null;
    }

    public function __exit__($type, $e, $tb)
    {
        return $e !== null && \TsPy\isinstance_($e, new \TsPy\PyTuple($this->types));
    }
}

final class closing
{
    private $x;

    public function __construct($x)
    {
        $this->x = $x;
    }

    public function __enter__()
    {
        return $this->x;
    }

    public function __exit__($type, $e, $tb)
    {
        $this->x->close();
        return false;
    }
}

namespace TsPy\copy;

use TsPy as P;

function copy($x)
{
    return \is_object($x) ? clone $x : $x;
}

function deepcopy($x)
{
    if (!\is_object($x) || $x instanceof P\PyClass || $x instanceof P\PyType) {
        return $x;
    }
    $c = clone $x;
    if ($x instanceof P\PyDict) {
        foreach ($c->d as $k => $v) {
            if (\is_object($v)) {
                $c->d[$k] = deepcopy($v);
            }
        }
    } elseif ($x instanceof P\PyList || $x instanceof P\PyTuple) {
        $c->a = \array_map('\\TsPy\\copy\\deepcopy', $c->a);
    } elseif (!($x instanceof P\PySet || $x instanceof P\PyBytes)) {
        foreach (\get_object_vars($c) as $k => $v) {
            $c->$k = deepcopy($v);
        }
    }
    return $c;
}

namespace TsPy\functools;

final class partial
{
    public $func;
    public $args_;
    public $kw;

    public function __construct($func, ...$args)
    {
        $this->func = $func;
        $this->args_ = $args;
        $this->kw = [];
    }

    public function __invoke(...$args)
    {
        return \TsPy\callkw($this->func, \array_merge($this->args_, $args), $this->kw);
    }
}

namespace TsPy\heapq;

use TsPy as P;

/** Sorted inputs into one sorted sequence; equal items keep the order of the inputs. */
function merge($key = null, ...$iterables)
{
    $lists = \array_values(\array_filter(\array_map('\\TsPy\\arr', $iterables)));
    if (\count($lists) === 1) {
        foreach ($lists[0] as $v) {
            yield $v;
        }
        return;
    }
    $at = \array_fill(0, \count($lists), 0);
    while (true) {
        $best = null;
        $bk = null;
        foreach ($lists as $i => $l) {
            if ($at[$i] < \count($l)) {
                $k = $key === null ? $l[$at[$i]] : $key($l[$at[$i]]);
                if ($best === null || P\lt($k, $bk)) {
                    $best = $i;
                    $bk = $k;
                }
            }
        }
        if ($best === null) {
            return;
        }
        yield $lists[$best][$at[$best]++];
    }
}

namespace TsPy\importlib;

function import_module($name, $package = null)
{
    return \TsPy\import_module($name);
}

namespace TsPy\importlib\metadata;

class PackageNotFoundError extends \TsPy\ImportError_ {}

function version($name): string
{
    throw new PackageNotFoundError($name);
}

namespace TsPy\math;

use TsPy as P;

final class _G
{
    public static $inf = \INF;
    public static $nan = \NAN;
    public static $pi = \M_PI;
}

function floor($x)
{
    return P\int_(\is_int($x) ? $x : \floor($x));
}

function ceil($x)
{
    return P\int_(\is_int($x) ? $x : \ceil($x));
}

function trunc($x)
{
    return P\int_($x);
}

function isfinite($x): bool
{
    return \is_finite(P\n($x));
}

function isnan($x): bool
{
    return \is_nan(P\n($x));
}

function isinf($x): bool
{
    return \is_infinite(P\n($x));
}

function sqrt($x): float
{
    if ($x < 0) {
        throw new P\ValueError_('math domain error');
    }
    return \sqrt($x);
}

function log($x, $base = null): float
{
    if ($x <= 0) {
        throw new P\ValueError_('math domain error');
    }
    return $base === null ? \log($x) : \log($x, $base);
}

function log2($x): float
{
    return \log($x, 2);
}

function log10($x): float
{
    return \log10($x);
}

function copysign($x, $y): float
{
    $neg = $y < 0 || ($y == 0 && \substr((string)(float)$y, 0, 1) === '-');
    return $neg ? -\abs((float)$x) : \abs((float)$x);
}

function exp($x): float
{
    return \exp($x);
}

namespace TsPy\string;

final class _G
{
    public static $ascii_lowercase = 'abcdefghijklmnopqrstuvwxyz';
    public static $ascii_uppercase = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    public static $ascii_letters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    public static $digits = '0123456789';
    public static $hexdigits = '0123456789abcdefABCDEF';
    public static $punctuation = '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';
}

namespace TsPy\struct;

use TsPy as P;

class error extends P\Exception_ {}

/** Formats of one kind of number, such as ">I" or ">d". */
final class Struct
{
    public $format;
    public $size;
    private $code;

    public function __construct($format)
    {
        $this->format = $format;
        $codes = ['>I' => ['N', 4], '>H' => ['n', 2], '>d' => ['E', 8], '>f' => ['G', 4], '<I' => ['V', 4], '<H' => ['v', 2], '<d' => ['e', 8], '<f' => ['g', 4],
            '>B' => ['C', 1], '>Q' => ['J', 8], '<Q' => ['P', 8]];
        if (!isset($codes[$format])) {
            throw new error('bad char in struct format');
        }
        list($this->code, $this->size) = $codes[$format];
    }

    public function unpack_from($buffer, $offset = 0)
    {
        $s = $buffer instanceof P\PyBytes ? (string)\substr($buffer->b, $offset, $this->size) : $buffer->bytes($offset, $this->size);
        if (\strlen($s) < $this->size) {
            throw new error('unpack_from requires a buffer of at least ' . ($offset + $this->size) . ' bytes');
        }
        return new P\PyTuple([\unpack($this->code, $s)[1]]);
    }

    public function unpack($data)
    {
        if (\strlen($data->b) !== $this->size) {
            throw new error('unpack requires a buffer of ' . $this->size . ' bytes');
        }
        return $this->unpack_from($data);
    }

    public function pack($v)
    {
        return new P\PyBytes(\pack($this->code, $v));
    }
}

function unpack($format, $data)
{
    return (new Struct($format))->unpack($data);
}

function pack($format, $v)
{
    return (new Struct($format))->pack($v);
}

namespace TsPy\sys;

use TsPy as P;

final class _G
{
    public static $argv;
    public static $executable = '';
    public static $platform = \DIRECTORY_SEPARATOR === '\\' ? 'win32' : 'linux';
    public static $version_info;
    public static $version = 'PHP ' . \PHP_VERSION;
    public static $maxsize = \PHP_INT_MAX;
    public static $modules;
    public static $path;
    public static $stdin;
    public static $stdout;
    public static $stderr;
}

function exit_($code = null)
{
    throw new P\SystemExit_($code);
}

function exc_info()
{
    $e = P\Exc::$cur;
    return new P\PyTuple([$e === null ? null : P\type_($e), $e, null]);
}

function getrecursionlimit(): int
{
    return 1000;
}

P\std('io');
_G::$version_info = new P\PyTuple([3, 12, 0, 'final', 0]);
_G::$argv = new P\PyList($GLOBALS['argv'] ?? []);
_G::$modules = new P\PyDict();
_G::$path = new P\PyList();
_G::$stdin = new \TsPy\io\File(\defined('STDIN') ? \STDIN : \fopen('php://input', 'rb'), '<stdin>', 'r', true, 'utf-8');
_G::$stdout = new \TsPy\io\File(\defined('STDOUT') ? \STDOUT : \fopen('php://output', 'wb'), '<stdout>', 'w', true, 'utf-8');
_G::$stderr = new \TsPy\io\File(\defined('STDERR') ? \STDERR : \fopen('php://stderr', 'wb'), '<stderr>', 'w', true, 'utf-8');

namespace TsPy\threading;

/** One thread per process here: locks only keep count. */
class Lock
{
    private $held = false;

    public function acquire($blocking = true, $timeout = -1): bool
    {
        if ($this->held) {
            return false;
        }
        $this->held = true;
        return true;
    }

    public function release(): void
    {
        $this->held = false;
    }

    public function locked(): bool
    {
        return $this->held;
    }

    public function __enter__()
    {
        $this->held = true;
        return true;
    }

    public function __exit__($type, $e, $tb)
    {
        $this->held = false;
        return false;
    }
}

final class RLock extends Lock {}

/** Runs its work at once, when started. */
final class Thread
{
    private $f;

    public function __construct($target = null, $args = null, $kwargs = null, $daemon = null, $name = null)
    {
        $this->f = [$target, $args === null ? [] : \TsPy\arr($args), $kwargs === null ? [] : \TsPy\kv_array($kwargs)];
    }

    public function start(): void
    {
        \TsPy\callkw(...$this->f);
    }

    public function join($timeout = null): void
    {
    }

    public function is_alive(): bool
    {
        return false;
    }
}

#[\AllowDynamicProperties]
final class local {}

namespace TsPy\subprocess;

use TsPy as P;

final class _G
{
    public static $DEVNULL = -3;
    public static $PIPE = -1;
}

final class Popen
{
    public function __construct($args, ...$rest)
    {
        throw new P\OSError_(38, 'Function not implemented');       // shared hosts forbid it: never tried
    }
}
