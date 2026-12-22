<?php
/** Python's json: the same text for the same values, and objects read as dicts even when empty or numbered. */
namespace TsPy\json;

use TsPy as P;

class JSONDecodeError extends P\ValueError_ {}

function dumps($obj, $skipkeys = false, $ensure_ascii = true, $check_circular = true, $allow_nan = true, $cls = null, $indent = null, $separators = null,
               $default = null, $sort_keys = false): string
{
    $item = $indent === null ? ', ' : ',';
    $key = ': ';
    if ($separators !== null) {
        list($item, $key) = P\unpack($separators, 2);
    }
    $pad = $indent === null ? null : (\is_int($indent) ? \str_repeat(' ', $indent) : $indent);
    return (new Encoder($ensure_ascii, $allow_nan, $pad, $item, $key, $default, $sort_keys))->text($obj, 0);
}

function dump($obj, $fp, $skipkeys = false, $ensure_ascii = true, $check_circular = true, $allow_nan = true, $cls = null, $indent = null,
              $separators = null, $default = null, $sort_keys = false): void
{
    $fp->write(dumps($obj, $skipkeys, $ensure_ascii, $check_circular, $allow_nan, $cls, $indent, $separators, $default, $sort_keys));
}

final class Encoder
{
    private $ascii;
    private $nan;
    private $pad;
    private $item;
    private $key;
    private $default;
    private $sort;

    public function __construct($ascii, $nan, $pad, $item, $key, $default, $sort)
    {
        $this->ascii = $ascii;
        $this->nan = $nan;
        $this->pad = $pad;
        $this->item = $item;
        $this->key = $key;
        $this->default = $default;
        $this->sort = $sort;
    }

    public function text($v, int $depth): string
    {
        if (\is_string($v)) {
            return $this->str($v);
        }
        if (\is_int($v)) {
            return (string)$v;
        }
        if ($v === null) {
            return 'null';
        }
        if (\is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (\is_float($v)) {
            return $this->number($v);
        }
        if ($v instanceof P\PyDict) {
            if (!$v->d) {
                return '{}';
            }
            $out = [];
            $pairs = [];
            foreach (P\kv($v) as $k => $x) {
                $pairs[] = [$k, $x];
            }
            if ($this->sort) {
                $pairs = P\sort_array($pairs, function ($p) {
                    return $p[0];
                });
            }
            foreach ($pairs as $p) {
                $out[] = $this->str($this->name($p[0])) . $this->key . $this->text($p[1], $depth + 1);
            }
            return $this->join('{', $out, '}', $depth);
        }
        if ($v instanceof P\PyList || $v instanceof P\PyTuple) {
            if (!$v->a) {
                return '[]';
            }
            if ($depth > 900) {
                throw new P\RecursionError_('maximum recursion depth exceeded while encoding a JSON object');
            }
            $out = [];
            foreach ($v->a as $x) {
                $out[] = $this->text($x, $depth + 1);
            }
            return $this->join('[', $out, ']', $depth);
        }
        if (\is_object($v) && \method_exists($v, '_json')) {
            return $v->_json();
        }
        if ($this->default !== null) {
            return $this->text(($this->default)($v), $depth + 1);
        }
        throw new P\TypeError_('Object of type ' . P\type_($v)->__name__ . ' is not JSON serializable');
    }

    private function join(string $open, array $items, string $close, int $depth): string
    {
        if ($this->pad === null) {
            return $open . \implode($this->item, $items) . $close;
        }
        $in = "\n" . \str_repeat($this->pad, $depth + 1);
        return $open . $in . \implode($this->item . $in, $items) . "\n" . \str_repeat($this->pad, $depth) . $close;
    }

    private function name($k): string
    {
        if (\is_string($k)) {
            return $k;
        }
        if ($k === null) {
            return 'null';
        }
        if (\is_bool($k)) {
            return $k ? 'true' : 'false';
        }
        if (\is_int($k)) {
            return (string)$k;
        }
        if (\is_float($k)) {
            return $this->number($k);
        }
        throw new P\TypeError_('keys must be str, int, float, bool or None, not ' . P\type_($k)->__name__);
    }

    private function number(float $v): string
    {
        if (\is_finite($v)) {
            return P\frepr($v);
        }
        if (!$this->nan) {
            throw new P\ValueError_('Out of range float values are not JSON compliant');
        }
        return \is_nan($v) ? 'NaN' : ($v > 0 ? 'Infinity' : '-Infinity');
    }

    private function str(string $s): string
    {
        $flags = \JSON_UNESCAPED_SLASHES | ($this->ascii ? 0 : \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_LINE_TERMINATORS);
        $j = \json_encode($s, $flags);
        if ($j === false) {                       // a lone surrogate: written as its escape
            $j = '"' . \implode('', \array_map(function ($part) use ($flags) {
                if (\preg_match('/^\xED[\xA0-\xBF][\x80-\xBF]\z/', $part)) {
                    return $this->ascii ? \sprintf('\\u%04x', ((\ord($part[1]) & 0x3f) << 6) | (\ord($part[2]) & 0x3f) | 0xd000) : $part;
                }
                return \substr((string)\json_encode($part, $flags | \JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
            }, \preg_split('/(\xED[\xA0-\xBF][\x80-\xBF])/', $s, -1, \PREG_SPLIT_DELIM_CAPTURE))) . '"';
        }
        return $this->ascii && \strpos($j, "\x7f") !== false ? \str_replace("\x7f", '\\u007f', $j) : $j;
    }
}

function loads($s, $cls = null, $object_hook = null, $parse_float = null, $parse_int = null, $parse_constant = null, $object_pairs_hook = null)
{
    if ($s instanceof P\PyBytes) {
        $s = P\str_decode($s, 'utf-8');
    } elseif (!\is_string($s)) {
        throw new P\TypeError_('the JSON object must be str, bytes or bytearray, not ' . P\type_($s)->__name__);
    }
    // A number too large for a float: the caller may want to refuse it (parse_float).
    if ($parse_float !== null && \preg_match('/\d[eE]\+?\d\d|\d{300}/', $s)) {
        return (new Reader($s, $parse_float, $parse_constant))->read();
    }
    $v = \json_decode($s, false, 990);
    $e = \json_last_error();
    if ($e === \JSON_ERROR_NONE) {
        return convert($v);
    }
    if ($e === \JSON_ERROR_DEPTH) {
        throw new P\RecursionError_('maximum recursion depth exceeded while decoding a JSON array');
    }
    // What json_decode() refuses and Python reads: NaN and Infinity, lone surrogates, names that start with \0.
    if ($e === \JSON_ERROR_UTF16 || $e === \JSON_ERROR_INVALID_PROPERTY_NAME || \strpos($s, 'NaN') !== false || \strpos($s, 'Infinity') !== false
        || $e === \JSON_ERROR_UTF8) {
        return (new Reader($s, $parse_float, $parse_constant))->read();
    }
    $at = 0;
    throw new JSONDecodeError(\trim($s) === '' ? 'Expecting value: line 1 column 1 (char 0)' : 'Expecting value: invalid JSON (' . \json_last_error_msg() . ')');
}

function load($fp)
{
    return loads($fp->read());
}

function convert($v)
{
    if (\is_array($v)) {
        foreach ($v as $i => $x) {
            if (\is_array($x) || \is_object($x)) {
                $v[$i] = convert($x);
            }
        }
        $l = new P\PyList();
        $l->a = $v;
        return $l;
    }
    if (\is_object($v)) {
        $d = new P\PyDict();
        foreach ($v as $k => $x) {
            $d->offsetSet((string)$k, \is_array($x) || \is_object($x) ? convert($x) : $x);
        }
        return $d;
    }
    return $v;
}

/** A strict reader for the texts above. */
final class Reader
{
    private $s;
    private $i = 0;

    private $float;
    private $constant;

    public function __construct(string $s, $float = null, $constant = null)
    {
        $this->s = $s;
        $this->float = $float;
        $this->constant = $constant;
    }

    public function read()
    {
        $v = $this->value(0);
        $this->space();
        if ($this->i < \strlen($this->s)) {
            $this->fail('Extra data');
        }
        return $v;
    }

    private function fail(string $why)
    {
        throw new JSONDecodeError($why . ': line 1 column ' . ($this->i + 1) . ' (char ' . $this->i . ')');
    }

    private function space(): void
    {
        $this->i += \strspn($this->s, " \t\n\r", $this->i);
    }

    private function value(int $depth)
    {
        if ($depth > 990) {
            throw new P\RecursionError_('maximum recursion depth exceeded');
        }
        $this->space();
        $c = $this->s[$this->i] ?? '';
        if ($c === '"') {
            return $this->text();
        }
        if ($c === '{') {
            $this->i++;
            $d = new P\PyDict();
            $this->space();
            if (($this->s[$this->i] ?? '') === '}') {
                $this->i++;
                return $d;
            }
            while (true) {
                $this->space();
                if (($this->s[$this->i] ?? '') !== '"') {
                    $this->fail('Expecting property name enclosed in double quotes');
                }
                $k = $this->text();
                $this->space();
                if (($this->s[$this->i] ?? '') !== ':') {
                    $this->fail("Expecting ':' delimiter");
                }
                $this->i++;
                $d->offsetSet($k, $this->value($depth + 1));
                if ($this->more('}')) {
                    return $d;
                }
            }
        }
        if ($c === '[') {
            $this->i++;
            $a = [];
            $this->space();
            if (($this->s[$this->i] ?? '') === ']') {
                $this->i++;
                return new P\PyList();
            }
            while (true) {
                $a[] = $this->value($depth + 1);
                if ($this->more(']')) {
                    return new P\PyList($a);
                }
            }
        }
        if (\preg_match('/\G(?:true|false|null|NaN|-?Infinity)/', $this->s, $m, 0, $this->i)) {
            $this->i += \strlen($m[0]);
            if ($this->constant !== null && !\in_array($m[0], ['true', 'false', 'null'], true)) {
                return ($this->constant)($m[0]);
            }
            $words = ['true' => true, 'false' => false, 'null' => null, 'NaN' => \NAN, 'Infinity' => \INF, '-Infinity' => -\INF];
            return $words[$m[0]];
        }
        if (\preg_match('/\G-?(?:0|[1-9]\d*)(\.\d+)?([eE][+-]?\d+)?/', $this->s, $m, 0, $this->i)) {
            $this->i += \strlen($m[0]);
            return !isset($m[1]) ? P\int_($m[0]) : ($this->float === null ? (float)$m[0] : ($this->float)($m[0]));
        }
        $this->fail('Expecting value');
    }

    private function more(string $close): bool
    {
        $this->space();
        $c = $this->s[$this->i] ?? '';
        if ($c !== ',' && $c !== $close) {
            $this->fail("Expecting ',' delimiter");
        }
        $this->i++;
        return $c === $close;
    }

    private function text(): string
    {
        if (!\preg_match('/\G"((?:[^"\\\\\x00-\x1f]++|\\\\(?:["\\\\\/bfnrt]|u[0-9a-fA-F]{4}))*+)"/', $this->s, $m, 0, $this->i)) {
            $this->fail('Invalid string');
        }
        $this->i += \strlen($m[0]);
        if (\strpos($m[1], '\\') === false) {
            return $m[1];
        }
        return \preg_replace_callback('/\\\\(?:u([dD][89abAB]..)\\\\u([dD][c-fC-F]..)|u(....)|(.))/', function ($x) {
            if (isset($x[4])) {
                return \strtr($x[4], ['b' => "\x08", 'f' => "\f", 'n' => "\n", 'r' => "\r", 't' => "\t"]);
            }
            if (isset($x[3])) {
                $c = (int)\hexdec($x[3]);
                return $c >= 0xd800 && $c < 0xe000 ? \chr(0xe0 | $c >> 12) . \chr(0x80 | $c >> 6 & 0x3f) . \chr(0x80 | $c & 0x3f) : \mb_chr($c, 'UTF-8');
            }
            return \mb_chr(0x10000 + ((\hexdec($x[1]) & 0x3ff) << 10) + (\hexdec($x[2]) & 0x3ff), 'UTF-8');
        }, $m[1]);
    }
}
