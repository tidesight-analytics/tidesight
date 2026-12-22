<?php
/** What the server's pytest suite needs from pytest, for running its translation. */
namespace TsPy\pytest;

use TsPy as P;

P\std('sys');
P\std('logging');
P\std('re');
P\std('os');

class Skipped extends \Exception {}

final class _G
{
    public static $mark;
    public static $param;
    /** module => [name => [callable, [parameter names], [marks], ?reason it could not be translated]] */
    public static $functions = [];
    public static $imports = [];           // module => [name => [module, name]]
}

/** An integer that PHP cannot hold, in JSON. */
final class Digits
{
    private $digits;

    public function __construct(string $digits)
    {
        $this->digits = $digits;
    }

    public function _json(): string
    {
        return $this->digits;
    }
}

final class Mark
{
    public $kind;
    public $args;
    public $kw;

    public function __construct(string $kind, array $args = [], array $kw = [])
    {
        $this->kind = $kind;
        $this->args = $args;
        $this->kw = $kw;
    }
}

final class Marks
{
    public function parametrize($argnames, $argvalues, $ids = null)
    {
        return new Mark('parametrize', [$argnames, $argvalues, $ids]);
    }

    public function skipif($condition, $reason = '')
    {
        return new Mark('skipif', [$condition, $reason]);
    }
}

_G::$mark = new Marks();

function fixture($autouse = false, $scope = 'function', $params = null)
{
    return new Mark('fixture', [], ['autouse' => $autouse, 'params' => $params]);
}

final class Param
{
    public $values;
    public $id;

    public function __construct($id, array $values)
    {
        $this->id = $id;
        $this->values = $values;
    }
}

function param($id = null, ...$values)
{
    return new Param($id, $values);
}

function skip($reason = '')
{
    throw new Skipped(P\str_($reason));
}

function fail($reason = '')
{
    throw new P\AssertionError_($reason);
}

function importorskip($name, $reason = null)
{
    try {
        return P\import_module($name);
    } catch (P\ImportError_ $e) {
        throw new Skipped('could not import ' . $name);
    }
}

final class Raises
{
    public $value = null;
    private $type;
    private $match;

    public function __construct($type, $match)
    {
        $this->type = $type;
        $this->match = $match;
    }

    public function __enter__()
    {
        return $this;
    }

    public function __exit__($type, $e, $tb)
    {
        if ($e === null) {
            throw new P\AssertionError_('DID NOT RAISE ' . P\repr_($this->type));
        }
        if (!P\isinstance_($e, $this->type)) {
            return false;
        }
        $this->value = $e;
        if ($this->match !== null && \TsPy\re\search($this->match, P\str_($e)) === null) {
            throw new P\AssertionError_('Regex pattern ' . P\repr_($this->match) . ' did not match ' . P\repr_(P\str_($e)));
        }
        return true;
    }
}

function raises($expected, $match = null)
{
    return new Raises($expected, $match);
}

final class Approx
{
    private $x;
    private $rel;
    private $abs;

    public function __construct($x, $rel, $abs)
    {
        $this->x = $x;
        $this->rel = $rel;
        $this->abs = $abs;
    }

    public function _eq($o)
    {
        return \abs($o - $this->x) <= \max($this->rel * \abs($this->x), $this->abs);
    }
}

function approx($x, $rel = 1e-6, $abs = 1e-12)
{
    return new Approx($x, $rel, $abs);
}

/** A failed assertion with the values of both sides. */
function _assert($ok, string $source, ...$sides): void
{
    if (!$ok) {
        $text = $source;
        foreach ($sides as $i => $s) {
            $r = P\repr_($s);
            $text .= "\n        " . ($i ? 'right: ' : 'left:  ') . (\strlen($r) > 1500 ? \substr($r, 0, 1500) . '…' : $r);
        }
        throw new P\AssertionError_($text);
    }
}

// ---- built-in fixtures ----------------------------------------------------------------------------------------

final class MonkeyPatch
{
    private $undo = [];

    /** with monkeypatch.context() as m: what m replaces is back at the end of the block. */
    public function context(): self
    {
        return new self();
    }

    public function __enter__(): self
    {
        return $this;
    }

    public function __exit__($type, $e, $tb): bool
    {
        $this->undo();
        return false;
    }

    private function put($target, string $name, $value): void
    {
        if ($target instanceof P\PyModule) {
            if ($target->__name__ === 'time' && $name === 'time') {
                $name = 'now';
            }
            $g = \ltrim($target->_ns, '\\') . '\\_G';
            if (\class_exists($g, false) && \property_exists($g, $name)) {
                $old = $g::$$name;
                $g::$$name = $value;
                $this->undo[] = function () use ($g, $name, $old) {
                    $g::$$name = $old;
                };
                return;
            }
            $key = $target->__name__ . '.' . $name;
        } elseif ($target instanceof P\PyClass) {
            $key = P\Patch::key($target->php) . '.' . $name;
        } else {
            $old = $target->$name;
            $target->$name = $value;
            $this->undo[] = function () use ($target, $name, $old) {
                $target->$name = $old;
            };
            return;
        }
        $old = P\Patch::$fn[$key] ?? null;
        P\Patch::$fn[$key] = $value;
        $this->undo[] = function () use ($key, $old) {
            if ($old === null) {
                unset(P\Patch::$fn[$key]);
            } else {
                P\Patch::$fn[$key] = $old;
            }
        };
    }

    public function setattr($target, $name, $value = P\DEF, $raising = true): void
    {
        if ($value === P\DEF) {
            $parts = \explode('.', $target);
            $value = $name;
            $name = \array_pop($parts);
            $target = \implode('.', $parts);
            $target = P\module($target === 'tidesight.api.time' ? 'time' : $target);
        }
        $this->put($target, $name, $value);
    }

    public function setitem($dic, $name, $value): void
    {
        $had = P\in_($name, $dic);
        $old = $had ? P\idx($dic, $name) : null;
        P\setidx($dic, $name, $value);
        $this->undo[] = function () use ($dic, $name, $had, $old) {
            if ($had) {
                P\setidx($dic, $name, $old);
            } elseif (P\in_($name, $dic)) {
                P\delidx($dic, $name);
            }
        };
    }

    public function setenv($name, $value): void
    {
        $this->setitem(\TsPy\os\_G::$environ, $name, $value);
    }

    public function delenv($name, $raising = true): void
    {
        $env = \TsPy\os\_G::$environ;
        if (P\in_($name, $env)) {
            $old = P\idx($env, $name);
            P\delidx($env, $name);
            $this->undo[] = function () use ($env, $name, $old) {
                P\setidx($env, $name, $old);
            };
        }
    }

    public function chdir($path): void
    {
        $old = \getcwd();
        \chdir(P\str_($path));
        $this->undo[] = function () use ($old) {
            \chdir($old);
        };
    }

    public function undo(): void
    {
        foreach (\array_reverse($this->undo) as $f) {
            $f();
        }
        $this->undo = [];
    }
}

final class CapLog extends \TsPy\logging\Handler
{
    public $records;

    public function __construct()
    {
        parent::__construct(0);
        $this->records = new P\PyList();
    }

    public function emit($r)
    {
        $this->records->append($r);
    }

    public function clear(): void
    {
        $this->records->a = [];
    }

    public function __isset($name)
    {
        return $name === 'text';
    }

    public function __get($name)
    {
        if ($name === 'text') {
            return \implode('', \array_map(function ($r) {
                return $r->levelname . ' ' . $r->name . ' ' . $r->getMessage() . "\n"
                    . ($r->exc_info ? \get_class($r->exc_info) . ': ' . P\str_($r->exc_info) . "\n" : '');
            }, $this->records->a));
        }
        return P\missing_attr($this, $name);
    }

    public function at_level($level, $logger = null)
    {
        $l = \TsPy\logging\getLogger($logger);
        $old = $l->level;
        return new Restoring(function () use ($l, $level) {
            $l->setLevel($level);
        }, function () use ($l, $old) {
            $l->setLevel($old);
        });
    }
}

final class Restoring
{
    private $in;
    private $out;

    public function __construct($in, $out)
    {
        $this->in = $in;
        $this->out = $out;
    }

    public function __enter__()
    {
        ($this->in)();
    }

    public function __exit__($type, $e, $tb)
    {
        ($this->out)();
        return false;
    }
}

final class CapSys
{
    private $was;

    public function __construct()
    {
        P\std('io');
        $this->was = [\TsPy\sys\_G::$stdout, \TsPy\sys\_G::$stderr];
        $this->fresh();
    }

    private function fresh(): void
    {
        \TsPy\sys\_G::$stdout = new \TsPy\io\StringIO();
        \TsPy\sys\_G::$stderr = new \TsPy\io\StringIO();
    }

    public function readouterr()
    {
        $r = new \stdClass();
        $r->out = \TsPy\sys\_G::$stdout->getvalue();
        $r->err = \TsPy\sys\_G::$stderr->getvalue();
        $this->fresh();
        return $r;
    }

    public function undo(): void
    {
        list(\TsPy\sys\_G::$stdout, \TsPy\sys\_G::$stderr) = $this->was;
    }
}

final class TmpFactory
{
    public function mktemp($name)
    {
        return tmp($name);
    }
}

final class Request
{
    public $param;

    public function __construct($param)
    {
        $this->param = $param;
    }
}

function tmp(string $name)
{
    static $n = 0;
    P\std('pathlib');
    $dir = Runner::$tmp . '/' . \substr(\preg_replace('/\W+/', '_', $name), 0, 40) . $n++;
    \mkdir($dir, 0777, true);
    return new \TsPy\pathlib\Path($dir);
}

// ---- the runner -------------------------------------------------------------------------------------------------

function _register(string $module, string $name, $fn, array $params, array $marks): void
{
    _G::$functions[$module][$name] = [$fn, $params, $marks, null];
}

function _untranslated(string $module, string $name, string $why): void
{
    _G::$functions[$module][$name] = [null, [], [], $why];
}

function _import(string $module, string $name, string $from, string $as): void
{
    _G::$imports[$module][$name] = [$from, $as];
}

final class Runner
{
    public static $tmp;
    private $module;
    private $live = [];           // fixture name => value, for the test being run
    private $finish = [];
    private $caplog = null;

    public function __construct(string $module)
    {
        $this->module = $module;
    }

    private function fixture(string $name): ?array
    {
        $m = $this->module;
        $n = $name;
        for ($i = 0; $i < 5; $i++) {
            if (isset(_G::$functions[$m][$n])) {
                $f = _G::$functions[$m][$n];
                foreach ($f[2] as $mark) {
                    if ($mark instanceof Mark && $mark->kind === 'fixture') {
                        return $f;
                    }
                }
            }
            if (isset($f) && $f[3] !== null) {
                return $f;
            }
            if (!isset(_G::$imports[$m][$n])) {
                break;
            }
            list($m, $n) = _G::$imports[$m][$n];
        }
        return _G::$functions['conftest'][$name] ?? null;
    }

    public function value(string $name, string $test)
    {
        if (\array_key_exists($name, $this->live)) {
            return $this->live[$name];
        }
        switch ($name) {
            case 'monkeypatch':
                $v = new MonkeyPatch();
                $this->finish[] = [$v, 'undo'];
                break;
            case 'capsys':
                $v = new CapSys();
                $this->finish[] = [$v, 'undo'];
                break;
            case 'caplog':
                $v = $this->caplog;
                break;
            case 'tmp_path':
                $v = tmp($test);
                break;
            case 'tmp_path_factory':
                $v = new TmpFactory();
                break;
            default:
                $own = '\\TsPy\\pytest\\fixture_' . $name;
                $f = \function_exists($own) ? [$own, [], [], null] : $this->fixture($name);
                if ($f === null) {
                    throw new P\LookupError_('fixture ' . $name . ' not found');
                }
                if ($f[0] === null) {
                    throw new Skipped('not translated: fixture ' . $name . ': ' . $f[3]);
                }
                $v = ($f[0])(...$this->values($f[1], $test));
                if ($v instanceof \Generator) {
                    $g = $v;
                    $v = $g->current();
                    $this->finish[] = function () use ($g) {
                        $g->next();
                    };
                }
        }
        return $this->live[$name] = $v;
    }

    private function values(array $names, string $test): array
    {
        return \array_map(function ($n) use ($test) {
            return $this->value($n, $test);
        }, $names);
    }

    /** The parameter sets of a test: [id, [name => value]]. */
    private function sets(array $marks): array
    {
        $sets = [['', []]];
        foreach (\array_reverse($marks) as $m) {
            if (!($m instanceof Mark) || $m->kind !== 'parametrize') {
                continue;
            }
            $names = \is_string($m->args[0]) ? \array_map('trim', \explode(',', $m->args[0])) : P\arr($m->args[0]);
            $next = [];
            foreach ($sets as $s) {
                foreach (\array_values(P\arr($m->args[1])) as $i => $v) {
                    $id = null;
                    if ($v instanceof Param) {
                        $id = $v->id;
                        $v = \count($names) === 1 ? $v->values[0] : new P\PyTuple($v->values);
                    }
                    $vals = \count($names) === 1 ? [$v] : P\arr($v);
                    $id = $id ?? \implode('-', \array_map(function ($x) use ($i) {
                        return \is_scalar($x) ? \substr(P\str_($x), 0, 60) : (string)$i;
                    }, $vals));
                    $next[] = [$s[0] === '' ? $id : $s[0] . '-' . $id, \array_combine($names, $vals) + $s[1]];
                }
            }
            $sets = $next;
        }
        return $sets;
    }

    public function run(string $filter, callable $report): void
    {
        foreach (_G::$functions[$this->module] ?? [] as $name => $f) {
            if (\strncmp($name, 'test', 4) !== 0) {
                continue;
            }
            if ($f[0] === null) {
                $report($name, 'untranslated', $f[3], 0.0);
                continue;
            }
            foreach ($this->sets($f[2]) as $n => $set) {
                $id = $name . ($set[0] === '' && !$set[1] ? '' : '[' . $set[0] . ']');
                if ($filter !== '' && \strpos($id, $filter) === false) {
                    continue;
                }
                $t = \microtime(true);
                list($outcome, $why) = $this->one($name, $f, $set[1]);
                $report($id, $outcome, $why, \microtime(true) - $t);
            }
        }
    }

    private function one(string $name, array $f, array $given): array
    {
        $this->live = $given;
        $this->finish = [];
        $this->caplog = new CapLog();
        \TsPy\logging\getLogger()->addHandler($this->caplog);
        P\Exc::$cur = null;
        $result = ['passed', ''];
        try {
            foreach ($f[2] as $m) {
                if ($m instanceof Mark && $m->kind === 'skipif' && P\t($m->args[0])) {
                    throw new Skipped(P\str_($m->args[1]));
                }
            }
            foreach (['conftest', $this->module] as $mod) {
                foreach (_G::$functions[$mod] ?? [] as $n => $g) {
                    foreach ($g[2] as $m) {
                        if ($m instanceof Mark && $m->kind === 'fixture' && P\t($m->kw['autouse'])) {
                            $this->value($n, $name);
                        }
                    }
                }
            }
            ($f[0])(...$this->values($f[1], $name));
        } catch (Skipped $e) {
            $result = ['skipped', $e->getMessage()];
        } catch (\Throwable $e) {
            $result = ['failed', self::describe($e)];
        }
        foreach (\array_reverse($this->finish) as $g) {
            try {
                $g();
            } catch (\Throwable $e) {
                $result = ['failed', 'teardown: ' . self::describe($e)];
            }
        }
        \TsPy\logging\getLogger()->removeHandler($this->caplog);
        $this->live = $this->finish = [];
        return $result;
    }

    /** A PHP error inside a broad `except`: Python has none there, so the translation is wrong somewhere. */
    public static function watch(): void
    {
        P\Exc::$watch = function ($e) {
            if ($e instanceof \Error || ($e instanceof P\TypeError_ || $e instanceof P\AttributeError_ || $e instanceof P\NameError_)
                && \basename($e->getFile()) === 'core.php') {
                self::$swallowed[self::describe($e)] = true;
            }
        };
    }

    public static $swallowed = [];

    private static function describe(\Throwable $e): string
    {
        $text = \get_class($e) . ': ' . $e->getMessage() . "\n        at " . \basename($e->getFile()) . ':' . $e->getLine();
        $n = 0;
        foreach ($e->getTrace() as $s) {
            if (isset($s['file']) && $n++ < 9) {
                $text .= ' < ' . \basename($s['file']) . ':' . $s['line'];
            }
        }
        return $text;
    }
}

namespace Tidesight\tests\test_rebuild;

use TsPy as P;

/** A rebuild that stops after `$count - 1` batches: by the clock here, where Python's tests end a process. */
function kill($cfg, $tmp_path, $place, $count = 1): void
{
    if ($place !== 'batch' || $count < 2) {
        throw new \TsPy\pytest\Skipped('ends a Python process');
    }
    \Tidesight\enrich\pipeline\_G::$REBUILDS_IN_SLICES = true;
    try {
        for ($i = 1; $i < $count; $i++) {
            \Tidesight\enrich\pipeline\run($cfg, false, 0);
        }
    } finally {
        \Tidesight\enrich\pipeline\_G::$REBUILDS_IN_SLICES = false;
    }
}
