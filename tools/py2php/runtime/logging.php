<?php
/** Python's logging, small: loggers by name, levels, handlers on the ones that have them. */
namespace TsPy\logging;

use TsPy as P;

final class _G
{
    public static $DEBUG = 10;
    public static $INFO = 20;
    public static $WARNING = 30;
    public static $ERROR = 40;
    public static $CRITICAL = 50;
    public static $NOTSET = 0;
    public static $all = [];
}

const NAMES = [10 => 'DEBUG', 20 => 'INFO', 30 => 'WARNING', 40 => 'ERROR', 50 => 'CRITICAL'];

final class LogRecord
{
    public $name;
    public $levelno;
    public $levelname;
    public $msg;
    public $args;
    public $created;
    public $exc_info;

    public function __construct($name, $level, $msg, $args, $exc)
    {
        $this->name = $name;
        $this->levelno = $level;
        $this->levelname = NAMES[$level] ?? (string)$level;
        $this->msg = $msg;
        $this->args = $args;
        $this->created = \microtime(true);
        $this->exc_info = $exc;
    }

    public function getMessage(): string
    {
        $m = P\str_($this->msg);
        return $this->args->a ? P\percent($m, \count($this->args->a) === 1 && $this->args->a[0] instanceof P\PyDict ? $this->args->a[0] : $this->args) : $m;
    }
}

final class Logger
{
    public $name;
    public $level = 0;
    public $handlers;
    public $propagate = true;
    public $parent = null;

    public function __construct($name)
    {
        $this->name = $name;
        $this->handlers = new P\PyList();
    }

    public function setLevel($level): void
    {
        $this->level = $level;
    }

    public function addHandler($h): void
    {
        $this->handlers->append($h);
    }

    public function removeHandler($h): void
    {
        if (P\in_($h, $this->handlers)) {
            $this->handlers->remove($h);
        }
    }

    public function hasHandlers(): bool
    {
        for ($l = $this; $l !== null; $l = $l->propagate ? $l->parent : null) {
            if ($l->handlers->a) {
                return true;
            }
        }
        return false;
    }

    public function getEffectiveLevel(): int
    {
        for ($l = $this; $l !== null; $l = $l->parent) {
            if ($l->level) {
                return $l->level;
            }
        }
        return 30;
    }

    public function isEnabledFor($level): bool
    {
        return $level >= $this->getEffectiveLevel();
    }

    public function _log(int $level, $msg, array $args, $exc = null): void
    {
        if (!$this->isEnabledFor($level)) {
            return;
        }
        $r = new LogRecord($this->name, $level, $msg, new P\PyTuple($args), $exc);
        $any = false;
        for ($l = $this; $l !== null; $l = $l->propagate ? $l->parent : null) {
            foreach ($l->handlers->a as $h) {
                $any = true;
                if ($level >= $h->level) {
                    $h->handle($r);
                }
            }
        }
        if (!$any && $level >= 30) {
            lastResort()->handle($r);
        }
    }

    /** log.error(..., exc_info=True): the exception being handled is told too. */
    public function _with(string $name, array $args, array $kw): void
    {
        $level = \array_search(\strtoupper($name), NAMES, true) ?: 40;
        $exc = $kw['exc_info'] ?? $name === 'exception';
        $this->_log($level, $args[0], \array_slice($args, 1), $exc instanceof \Throwable ? $exc : (P\t($exc) ? P\Exc::$cur : null));
    }

    public function debug($msg, ...$args): void
    {
        $this->_log(10, $msg, $args);
    }

    public function info($msg, ...$args): void
    {
        $this->_log(20, $msg, $args);
    }

    public function warning($msg, ...$args): void
    {
        $this->_log(30, $msg, $args);
    }

    public function error($msg, ...$args): void
    {
        $this->_log(40, $msg, $args);
    }

    public function exception($msg, ...$args): void
    {
        $this->_log(40, $msg, $args, P\Exc::$cur);
    }
}

final class Formatter
{
    private $fmt;

    public function __construct($fmt = null, $datefmt = null)
    {
        $this->fmt = $fmt ?? '%(message)s';
    }

    public function format($r): string
    {
        P\std('time');
        $t = (int)$r->created;
        $s = P\percent($this->fmt, P\d(['message' => $r->getMessage(), 'name' => $r->name, 'levelname' => $r->levelname,
            'asctime' => \TsPy\datetime\format_time('%Y-%m-%d %H:%M:%S', $t + \TsPy\time\local_offset($t)) . \sprintf(',%03d', ($r->created - $t) * 1000)]));
        if ($r->exc_info !== null) {
            $e = $r->exc_info;
            $s .= "\n" . \get_class($e) . ': ' . P\str_($e) . ' (' . \basename($e->getFile()) . ':' . $e->getLine() . ")\n" . $e->getTraceAsString();
        }
        return $s;
    }
}

class Handler
{
    public $level = 0;
    public $formatter = null;

    public function __construct($level = 0)
    {
        $this->level = $level;
    }

    public function setLevel($level)
    {
        $this->level = $level;
    }

    public function setFormatter($f)
    {
        $this->formatter = $f;
    }

    public function format($r)
    {
        return ($this->formatter ?? new Formatter())->format($r);
    }

    public function handle($r)
    {
        $this->emit($r);
    }

    public function emit($r)
    {
    }

    public function close()
    {
    }
}

class StreamHandler extends Handler
{
    public $stream;

    public function __construct($stream = null)
    {
        P\std('sys');
        $this->stream = $stream ?? \TsPy\sys\_G::$stderr;
    }

    public function emit($r)
    {
        try {
            $this->stream->write($this->format($r) . "\n");
        } catch (\Throwable $e) {
            return;                       // a log that cannot be written never stops the work
        }
    }
}

final class FileHandler extends StreamHandler
{
    public function __construct($filename, $mode = 'a')
    {
        P\std('io');
        $this->stream = \TsPy\io\open($filename, $mode, -1, 'utf-8');
    }
}

final class NullHandler extends Handler {}

function lastResort()
{
    static $h = null;
    return $h ?? ($h = new StreamHandler());
}

function getLogger($name = null)
{
    $name = $name ?? 'root';
    if (!isset(_G::$all[$name])) {
        $l = new Logger($name);
        if ($name !== 'root') {
            $i = \strrpos($name, '.');
            $l->parent = getLogger($i === false ? null : \substr($name, 0, $i));
        }
        _G::$all[$name] = $l;
    }
    return _G::$all[$name];
}

function basicConfig($level = null, $format = null, $stream = null, $filename = null): void
{
    $root = getLogger();
    if (!$root->handlers->a) {
        $h = $filename !== null ? new FileHandler($filename) : new StreamHandler($stream);
        $h->setFormatter(new Formatter($format ?? '%(levelname)s:%(name)s:%(message)s'));
        $root->addHandler($h);
    }
    if ($level !== null) {
        $root->setLevel($level);
    }
}
