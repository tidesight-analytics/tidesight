<?php
/**
 * Python's re on PCRE. Each pattern has two PCRE forms: a plain one for ASCII text (nearly all of it, and faster) and a
 * Unicode one for the rest, where \w, \d, \s and \b know every script as they do in Python.
 */
namespace TsPy\re;

use TsPy as P;

\ini_set('pcre.backtrack_limit', '10000000');

final class _G
{
    public static $A = 256;
    public static $ASCII = 256;
    public static $I = 2;
    public static $IGNORECASE = 2;
    public static $M = 8;
    public static $MULTILINE = 8;
    public static $S = 16;
    public static $DOTALL = 16;
    public static $X = 64;
    public static $VERBOSE = 64;
    public static $U = 32;
    public static $UNICODE = 32;
}

class error extends P\Exception_ {}

/**
 * A Python pattern in PCRE's syntax. $unicode: for PCRE's UTF-8 mode; else for text known to be ASCII, where the
 * other characters of a class cannot match and are left out ($bytes: a pattern for bytes, kept as it is).
 */
function translate(string $p, bool $unicode, bool $bytes = false): string
{
    $p = \str_replace("\0", '\\x00', $p);            // PHP before 8.2 refuses the character itself
    $out = '';
    $n = \strlen($p);
    $class = false;
    for ($i = 0; $i < $n; $i++) {
        $c = $p[$i];
        if ($c === '\\') {
            $e = $p[$i + 1] ?? '';
            $i++;
            if ($e === 'u' || $e === 'U' || ($e === 'x' && ($p[$i + 1] ?? '') >= '8')) {
                $len = $e === 'u' ? 4 : ($e === 'U' ? 8 : 2);
                $code = (int)\hexdec(\substr($p, $i + 1, $len));
                $i += $len;
                if ($code >= 0xd800 && $code < 0xe000) {      // surrogates: never in this program's UTF-8 text
                    if ($class && \preg_match('/\G-\\\\u[dD][c-fC-F]../', $p, $m, 0, $i + 1)) {
                        $i += \strlen($m[0]);
                    }
                    continue;
                }
                if ($class && $code >= 128 && !$unicode && !$bytes) {
                    $p = \substr($p, 0, $i + 1) . \mb_chr($code, 'UTF-8') . \substr($p, $i + 1);      // as if written so: see below
                    $n = \strlen($p);
                    continue;
                }
                $ch = $code < 128 ? \preg_quote(\chr($code), "\1") : \mb_chr($code, 'UTF-8');
                $out .= $class || $unicode || $code < 128 ? $ch : '(?:' . $ch . ')';
                continue;
            }
            if ($e === 'Z') {
                $out .= '\\z';
            } elseif ($e === 'v') {
                $out .= '\\x0b';
            } elseif ($e === 's') {
                $out .= $class ? '\\s\\x1c-\\x1f' : '[\\s\\x1c-\\x1f]';
            } elseif ($e === 'S' && !$class) {
                $out .= '[^\\s\\x1c-\\x1f]';
            } elseif ($e >= "\x80") {
                $i--;                          // an escaped letter that is not ASCII: the letter itself, next turn
            } else {
                $out .= '\\' . $e;
            }
            continue;
        }
        if ($class) {
            if ($c === ']' && $i > $first) {
                $class = false;
            } elseif ($c === '[') {
                $c = '\\[';                    // PCRE would read [: as a named class
            } elseif ($c === "\xED" && ($p[$i + 1] ?? '') >= "\xA0") {
                if (($p[$i + 3] ?? '') === '-') {       // a range of surrogates, written as characters
                    $i += 4;
                }
                $i += 2;
                continue;
            } elseif ($c >= "\xC0" && !$unicode && !$bytes) {
                $len = $c >= "\xF0" ? 4 : ($c >= "\xE0" ? 3 : 2);
                if (\substr($out, -1) === '-' && \substr($out, -2, 1) !== '[' && $p[$i - 1] === '-') {
                    $out .= '\\x7f';                     // from an ASCII character to this one
                } elseif (($p[$i + $len] ?? '') === '-' && ($p[$i + $len + 1] ?? ']') !== ']') {
                    $x = \substr($p, $i + $len + 1);    // from this one to another that is not ASCII either
                    $len += 1 + (\preg_match('/^\\\\(?:u....|x..|U.{8})/', $x, $m) ? \strlen($m[0]) : ($x[0] >= "\xF0" ? 4 : ($x[0] >= "\xE0" ? 3 : 2)));
                }
                $i += $len - 1;
                continue;
            }
            $out .= $c;
            continue;
        }
        if ($c === '[') {
            $class = true;
            $first = $i + (($p[$i + 1] ?? '') === '^' ? 2 : 1);
            $body = \substr($p, $i, $first - $i);
            $out .= $body;
            $i = $first - 1;
            if (($p[$first] ?? '') === ']') {
                $out .= '\\]';
                $i = $first;
            }
            continue;
        }
        if ($c === '{' && ($p[$i + 1] ?? '') === ',') {
            $out .= '{0';
            continue;
        }
        if ($c >= "\xC0" && !$unicode) {       // one character is several bytes here: keep them together
            $len = $c >= "\xF0" ? 4 : ($c >= "\xE0" ? 3 : 2);
            $out .= '(?:' . \substr($p, $i, $len) . ')';
            $i += $len - 1;
            continue;
        }
        $out .= $c;
    }
    return \str_replace(['[]', '[^]'], ['(?!)', '(?s:.)'], $out);
}

final class Pattern
{
    public $pattern;
    public $flags;
    private $mods;
    private $forms = [];
    private $names = null;

    public function __construct($pattern, $flags = 0)
    {
        $this->pattern = $pattern;
        $this->flags = $flags;
        $this->mods = ($flags & 2 ? 'i' : '') . ($flags & 8 ? 'm' : '') . ($flags & 16 ? 's' : '') . ($flags & 64 ? 'x' : '');
    }

    /** How: '' search, 'A' at the position, 'F' the whole text. */
    private function form(bool $unicode, string $how, bool $jit = true): string
    {
        $k = ($unicode ? 'u' : 'a') . $how . ($jit ? '' : 'n');
        if (!isset($this->forms[$k])) {
            $p = translate(P\plain($this->pattern), $unicode, !\is_string($this->pattern));
            if ($how === 'F') {
                $p = '(?:' . $p . ($this->flags & 64 ? "\n" : '') . ')\\z';
            }
            $this->forms[$k] = "\1" . ($jit ? '' : '(*NO_JIT)') . ($unicode && !($this->flags & 256) ? '(*UCP)' : '') . $p . "\1" . $this->mods
                . ($how === '' ? '' : 'A') . ($unicode ? 'u' : '');
        }
        return $this->forms[$k];
    }

    /** Run a preg function, again without the just-in-time compiler or with repaired text when it says so. */
    private function run(string $text, string $how, callable $f)
    {
        $unicode = !P\ascii($text) && \is_string($this->pattern);
        $r = @$f($this->form($unicode, $how), $text);
        $e = \preg_last_error();
        if ($e === \PREG_NO_ERROR && $r !== false && $r !== null) {
            return $r;
        }
        if ($e === \PREG_BAD_UTF8_ERROR || $e === \PREG_BAD_UTF8_OFFSET_ERROR) {
            $text = \preg_replace('/\xED[\xA0-\xBF][\x80-\xBF]/', "\u{FFFD}", $text);      // same length: offsets hold
            $r = @$f($this->form(true, $how), $text);
        } elseif ($e === \PREG_JIT_STACKLIMIT_ERROR) {
            $r = @$f($this->form($unicode, $how, false), $text);
        }
        if ($r === false || $r === null) {
            throw \preg_last_error() === \PREG_NO_ERROR || \preg_last_error() === \PREG_INTERNAL_ERROR
                ? new error('invalid pattern: ' . $this->pattern) : new P\RuntimeError_('regular expression too costly');
        }
        return $r;
    }

    public function check(): void
    {
        if (@\preg_match($this->form(false, ''), '') === false) {
            throw new error('invalid pattern: ' . $this->pattern);
        }
    }

    private function find($text, string $how, $pos, $endpos)
    {
        $s = P\like($this->pattern, $text);
        if ($endpos !== null) {
            $s = P\plain(P\slice($text, 0, $endpos));
        }
        $at = 0;
        if ($pos) {
            $at = \strlen($s) === \mb_strlen($s, 'UTF-8') || !\is_string($text) ? $pos : \strlen(\mb_substr($s, 0, $pos, 'UTF-8'));
            if ($at > \strlen($s)) {
                return null;
            }
        }
        $m = [];
        $ok = $this->run($s, $how, function ($re, $s) use (&$m, $at) {
            return \preg_match($re, $s, $m, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL, $at);
        });
        return $ok ? new Match_($this, $text, $m) : null;
    }

    public function search($string, $pos = 0, $endpos = null)
    {
        return $this->find($string, '', $pos, $endpos);
    }

    public function match($string, $pos = 0, $endpos = null)
    {
        return $this->find($string, 'A', $pos, $endpos);
    }

    public function fullmatch($string, $pos = 0, $endpos = null)
    {
        return $this->find($string, 'F', $pos, $endpos);
    }

    public function finditer($string, $pos = 0, $endpos = null)
    {
        $s = P\like($this->pattern, $endpos === null ? $string : P\slice($string, 0, $endpos));
        $at = $pos ? \strlen(\mb_substr($s, 0, $pos, 'UTF-8')) : 0;
        $all = [];
        $this->run($s, '', function ($re, $s) use (&$all, $at) {
            return \preg_match_all($re, $s, $all, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL, $at);
        });
        $out = [];
        foreach ($all as $m) {
            $out[] = new Match_($this, $string, $m);
        }
        return new P\PyList($out);
    }

    public function findall($string, $pos = 0, $endpos = null)
    {
        $out = [];
        foreach ($this->finditer($string, $pos, $endpos)->a as $m) {
            $g = $m->groups('')->a;
            $out[] = \count($g) > 1 ? new P\PyTuple($g) : ($g ? $g[0] : $m->group());
        }
        return new P\PyList($out);
    }

    public function sub($repl, $string, $count = 0)
    {
        $s = P\like($this->pattern, $string);
        if (\is_string($repl) && !\is_callable($repl) || $repl instanceof P\PyBytes) {
            $parts = template(P\plain($repl));
            $fn = function ($m) use ($parts) {
                $out = '';
                foreach ($parts as $p) {
                    $out .= \is_array($p) ? ($m[$p[0]] ?? '') : $p;
                }
                return $out;
            };
            $r = $this->run($s, '', function ($re, $s) use ($fn, $count) {
                return \preg_replace_callback($re, $fn, $s, $count ?: -1);
            });
        } else {
            $r = $this->run($s, '', function ($re, $s) use ($repl, $string, $count) {
                return \preg_replace_callback($re, function ($m) use ($repl, $string) {
                    return P\plain($repl(new Match_($this, $string, $m)));
                }, $s, $count ?: -1, $n, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
            });
        }
        return P\same($string, $r);
    }

    public function split($string, $maxsplit = 0)
    {
        $s = P\like($this->pattern, $string);
        $out = [];
        $at = 0;
        foreach ($this->finditer($string)->a as $i => $m) {
            if ($maxsplit && $i >= $maxsplit) {
                break;
            }
            $out[] = P\same($string, \substr($s, $at, $m->m[0][1] - $at));
            foreach ($m->groups()->a as $g) {
                $out[] = $g;
            }
            $at = $m->m[0][1] + \strlen($m->m[0][0]);
        }
        $out[] = P\same($string, (string)\substr($s, $at));
        return new P\PyList($out);
    }

    /** Group names by number. */
    public function names(): array
    {
        if ($this->names === null) {
            $this->names = [];
            $i = 0;
            \preg_match_all('/\\\\.|\[\^?\]?(?:\\\\.|[^\]\\\\])*\]|\((?!\?)|\(\?P<(\w+)>/s', P\plain($this->pattern), $all, \PREG_SET_ORDER);
            foreach ($all as $m) {
                if ($m[0][0] === '(') {
                    $i++;
                    if (isset($m[1])) {
                        $this->names[$i] = $m[1];
                    }
                }
            }
            $this->names[0] = $i;     // how many groups there are
        }
        return $this->names;
    }

    public function __get($name)
    {
        if ($name === 'groups') {
            return $this->names()[0];
        }
        return P\missing_attr($this, $name);
    }

    public function _repr(): string
    {
        return 're.compile(' . P\repr_($this->pattern) . ')';
    }
}

/** "\1-\g<name>" in pieces: texts, and [group] for each group. */
function template(string $repl): array
{
    if (\strpos($repl, '\\') === false) {
        return [$repl];
    }
    $out = [];
    \preg_match_all('/\\\\(?:g<(\w+)>|([1-9]\d?)|(.))|[^\\\\]+/s', $repl, $all, \PREG_SET_ORDER);
    $chars = ['n' => "\n", 't' => "\t", 'r' => "\r", '\\' => '\\', '0' => "\0"];
    foreach ($all as $m) {
        if (($m[1] ?? '') !== '') {
            $out[] = [\ctype_digit($m[1]) ? (int)$m[1] : $m[1]];
        } elseif (($m[2] ?? '') !== '') {
            $out[] = [(int)$m[2]];
        } elseif (isset($m[3])) {
            $out[] = $chars[$m[3]] ?? '\\' . $m[3];
        } else {
            $out[] = $m[0];
        }
    }
    return $out;
}

final class Match_
{
    public $re;
    public $string;
    public $m;           // group number or name => [text or null, byte offset]

    public function __construct($re, $string, array $m)
    {
        $this->re = $re;
        $this->string = $string;
        $this->m = $m;
    }

    private function one($g)
    {
        if (!isset($this->m[$g])) {
            if (\is_int($g) ? $g > 0 && $g <= $this->re->names()[0] : \in_array($g, \array_slice($this->re->names(), 0), true)) {
                return null;                  // a last group that took no part
            }
            throw new P\IndexError_('no such group');
        }
        $v = $this->m[$g][0];
        return $v === null || \is_string($this->string) ? $v : new P\PyBytes($v);
    }

    public function group(...$g)
    {
        if (\count($g) < 2) {
            return $this->one($g[0] ?? 0);
        }
        return new P\PyTuple(\array_map([$this, 'one'], $g));
    }

    public function __invoke()
    {
        return $this->one(0);
    }

    public function groups($default = null)
    {
        $out = [];
        for ($i = 1, $n = $this->re->names()[0]; $i <= $n; $i++) {
            $out[] = $this->one($i) ?? $default;
        }
        return new P\PyTuple($out);
    }

    public function groupdict($default = null)
    {
        $d = new P\PyDict();
        foreach ($this->re->names() as $i => $name) {
            if ($i > 0) {
                $d->offsetSet($name, $this->one($i) ?? $default);
            }
        }
        return $d;
    }

    private function at(int $bytes): int
    {
        return \is_string($this->string) ? \mb_strlen(\substr($this->string, 0, $bytes), 'UTF-8') : $bytes;
    }

    public function start($g = 0): int
    {
        return $this->one($g) === null ? -1 : $this->at($this->m[$g][1]);
    }

    public function end($g = 0): int
    {
        return $this->one($g) === null ? -1 : $this->at($this->m[$g][1] + \strlen($this->m[$g][0]));
    }

    public function span($g = 0)
    {
        return new P\PyTuple([$this->start($g), $this->end($g)]);
    }

    public function __get($name)
    {
        if ($name === 'lastindex' || $name === 'lastgroup') {
            $names = $this->re->names();
            for ($i = $names[0]; $i > 0; $i--) {
                if ($this->one($i) !== null) {
                    return $name === 'lastindex' ? $i : ($names[$i] ?? null);
                }
            }
            return null;
        }
        return P\missing_attr($this, $name);
    }
}

function compile($pattern, $flags = 0)
{
    static $cache = [];
    if ($pattern instanceof Pattern) {
        return $pattern;
    }
    $k = $flags . ':' . (\is_string($pattern) ? 's' : 'b') . P\plain($pattern);
    if (!isset($cache[$k])) {
        $p = new Pattern($pattern, $flags);
        $p->check();
        $cache[$k] = $p;
    }
    return $cache[$k];
}

function search($pattern, $string, $flags = 0)
{
    return compile($pattern, $flags)->search($string);
}

function match_($pattern, $string, $flags = 0)
{
    return compile($pattern, $flags)->match($string);
}

function fullmatch($pattern, $string, $flags = 0)
{
    return compile($pattern, $flags)->fullmatch($string);
}

function sub($pattern, $repl, $string, $count = 0, $flags = 0)
{
    return compile($pattern, $flags)->sub($repl, $string, $count);
}

function split($pattern, $string, $maxsplit = 0, $flags = 0)
{
    return compile($pattern, $flags)->split($string, $maxsplit);
}

function findall($pattern, $string, $flags = 0)
{
    return compile($pattern, $flags)->findall($string);
}

function finditer($pattern, $string, $flags = 0)
{
    return compile($pattern, $flags)->finditer($string);
}

function escape($pattern)
{
    return P\same($pattern, \preg_replace_callback('/[\t\n\v\f\r #$&()*+\-.?\[\\\\\]^{|}~]/', function ($m) {
        return '\\' . $m[0];
    }, P\plain($pattern)));
}
