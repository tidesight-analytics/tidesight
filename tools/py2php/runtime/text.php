<?php
/**
 * Python's text: str() and repr(), formatting, and the methods of str and bytes, as functions str_<method>($text, ...).
 * Strings are UTF-8 and count in code points. Positions and lengths take the short way when the text is ASCII.
 */
namespace TsPy;

const SPACES = " \t\n\r\v\f\x1c\x1d\x1e\x1f";
const SPACE_CLASS = '[\s\x{1c}-\x{1f}\x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]';

function ascii(string $s): bool
{
    static $last = '';
    static $is = true;
    if ($s !== $last) {
        $last = $s;
        $is = \mb_strlen($s, 'UTF-8') === \strlen($s) && !\preg_match('/[\x80-\xff]/', $s);
    }
    return $is;
}

/** repr(float): the shortest digits that give the number back, in Python's layout. */
function frepr(float $x): string
{
    if (\is_nan($x)) {
        return 'nan';
    }
    if (\is_infinite($x)) {
        return $x > 0 ? 'inf' : '-inf';
    }
    $s = \json_encode($x);                       // shortest digits (serialize_precision -1), as 1.0e+16 or 0.1
    if (\strpos($s, 'e') === false) {
        if (\strpos($s, '.') === false) {
            $s .= '.0';
        }
        $a = \abs($x);
        if ($a === 0.0) {
            return (string)$x === '-0' ? '-0.0' : '0.0';
        }
        if ($a >= 0.0001 && $a < 1e16) {
            return $s;
        }
    }
    $sign = '';
    if ($s[0] === '-') {
        $sign = '-';
        $s = \substr($s, 1);
    }
    list($m, $e) = \array_pad(\explode('e', $s), 2, '0');
    list($i, $f) = \array_pad(\explode('.', $m), 2, '');
    $e = (int)$e + \strlen($i) - 1;
    $digits = $i . $f;
    $lead = \strspn($digits, '0');
    $digits = \rtrim(\substr($digits, $lead), '0');
    $e -= $lead;
    if ($digits === '') {
        $digits = '0';
    }
    if ($e >= -4 && $e < 16) {
        if ($e < 0) {
            return $sign . '0.' . \str_repeat('0', -$e - 1) . $digits;
        }
        $digits = \str_pad($digits, $e + 1, '0');
        return $sign . \substr($digits, 0, $e + 1) . '.' . (\substr($digits, $e + 1) ?: '0');
    }
    return $sign . $digits[0] . (\strlen($digits) > 1 ? '.' . \substr($digits, 1) : '')
        . 'e' . ($e < 0 ? '-' : '+') . \str_pad((string)\abs($e), 2, '0', \STR_PAD_LEFT);
}

function str_($object = '', $encoding = null, $errors = 'strict'): string
{
    if (\is_string($object)) {
        return $object;
    }
    if (\is_int($object)) {
        return (string)$object;
    }
    if ($object instanceof PyBytes && $encoding !== null) {
        return str_decode($object, $encoding, $errors);
    }
    if ($object instanceof BaseException_) {
        return $object->_str();
    }
    if ($object instanceof \Throwable) {
        return $object->getMessage();
    }
    if (\is_object($object) && \method_exists($object, '__str__')) {
        return $object->__str__();
    }
    return repr_($object);
}

function repr_($x): string
{
    if (\is_string($x)) {
        return repr_text($x);
    }
    if (\is_int($x)) {
        return (string)$x;
    }
    if (\is_float($x)) {
        return frepr($x);
    }
    if ($x === null) {
        return 'None';
    }
    if (\is_bool($x)) {
        return $x ? 'True' : 'False';
    }
    if ($x instanceof NamedTuple) {
        $out = [];
        foreach ($x::FIELDS as $i => $f) {
            $out[] = $f . '=' . repr_($x->a[$i]);
        }
        return cls(\get_class($x))->__name__ . '(' . \implode(', ', $out) . ')';
    }
    if ($x instanceof PyTuple) {
        return '(' . \implode(', ', \array_map('\\TsPy\\repr_', $x->a)) . (\count($x->a) === 1 ? ',)' : ')');
    }
    if ($x instanceof PyList) {
        return '[' . \implode(', ', \array_map('\\TsPy\\repr_', $x->a)) . ']';
    }
    if ($x instanceof PyDict) {
        $out = [];
        foreach (kv($x) as $k => $v) {
            $out[] = repr_($k) . ': ' . repr_($v);
        }
        return '{' . \implode(', ', $out) . '}';
    }
    if ($x instanceof PySet) {
        return $x->d ? '{' . \implode(', ', \array_map('\\TsPy\\repr_', \array_values($x->d))) . '}' : 'set()';
    }
    if ($x instanceof PyBytes) {
        $q = \strpos($x->b, "'") !== false && \strpos($x->b, '"') === false ? '"' : "'";
        return 'b' . $q . \preg_replace_callback('/[\x00-\x1f\\\\\x7f-\xff' . $q . ']/', function ($m) {
            $short = ["\n" => '\\n', "\r" => '\\r', "\t" => '\\t', '\\' => '\\\\', "'" => "\\'", '"' => '\\"'];
            return $short[$m[0]] ?? \sprintf('\\x%02x', \ord($m[0]));
        }, $x->b) . $q;
    }
    if ($x instanceof BaseException_) {
        return name_of(cls(\get_class($x))) . repr_($x->args);
    }
    if ($x instanceof PyClass || $x instanceof PyType) {
        return "<class '" . $x->__name__ . "'>";
    }
    if (\is_object($x)) {
        foreach (['__repr__', '_repr'] as $m) {
            if (\method_exists($x, $m)) {
                return $x->$m();
            }
        }
        return '<' . cls(\get_class($x))->__name__ . ' object>';
    }
    return '<function>';
}

function repr_text(string $s): string
{
    $q = \strpos($s, "'") !== false && \strpos($s, '"') === false ? '"' : "'";
    $s = \str_replace(['\\', $q, "\n", "\r", "\t"], ['\\\\', '\\' . $q, '\\n', '\\r', '\\t'], $s);
    $s = \preg_replace_callback('/[\x00-\x1f\x7f]/', function ($m) {
        return \sprintf('\\x%02x', \ord($m[0]));
    }, $s);
    if (\preg_match('/[\x80-\xff]/', $s)) {      // characters nobody can see: Python writes them as escapes
        $t = @\preg_replace_callback('/[^\x00-\x7f\P{C}]|(?![\x00-\x7f])\p{Z}/u', function ($m) {
            $c = \mb_ord($m[0], 'UTF-8');
            return $c < 256 ? \sprintf('\\x%02x', $c) : ($c < 65536 ? \sprintf('\\u%04x', $c) : \sprintf('\\U%08x', $c));
        }, $s);
        $s = $t === null ? $s : $t;
    }
    return $q . $s . $q;
}

// ---- formatting ---------------------------------------------------------------------------------------------

/** "%d" of a number. */
function dec($x): string
{
    if (\is_int($x)) {
        return (string)$x;
    }
    if (\is_float($x)) {
        $i = int_($x);
        return \is_int($i) ? (string)$i : \sprintf('%.0F', $i);
    }
    if (\is_bool($x)) {
        return (string)(int)$x;
    }
    throw new TypeError_('%d format: a real number is required, not ' . type_($x)->__name__);
}

function percent($fmt, $args): string
{
    $list = $args instanceof PyTuple ? $args->a : [$args];
    $i = 0;
    $out = \preg_replace_callback('/%(?:\(([^)]*)\))?([-+ #0]*)(\d+|\*)?(?:\.(\d+))?([a-zA-Z%])/', function ($m) use ($list, $args, &$i) {
        if ($m[5] === '%') {
            return '%';
        }
        $width = $m[3] === '*' ? $list[$i++] : ($m[3] === '' ? 0 : (int)$m[3]);
        if ($m[1] !== '') {
            $v = $args[$m[1]];
        } else {
            if ($i >= \count($list)) {
                throw new TypeError_('not enough arguments for format string');
            }
            $v = $list[$i++];
        }
        $prec = $m[4] === '' ? null : (int)$m[4];
        $flags = $m[2];
        $left = \strpos($flags, '-') !== false;
        switch ($m[5]) {
            case 's': $s = str_($v); $s = $prec === null ? $s : slice($s, null, $prec); break;
            case 'r': $s = repr_($v); break;
            case 'a': $s = repr_($v); break;
            case 'c': $s = \is_int($v) ? chr_($v) : $v; break;
            case 'd': case 'i': case 'u': $s = dec($v); break;
            case 'x': $s = ($v < 0 ? '-' : '') . \dechex((int)\abs($v)); break;
            case 'X': $s = ($v < 0 ? '-' : '') . \strtoupper(\dechex((int)\abs($v))); break;
            case 'o': $s = ($v < 0 ? '-' : '') . \decoct((int)\abs($v)); break;
            default: $s = float_text((float)n($v), $m[5], $prec ?? 6);
        }
        if (\strpos('diuxXofFeEgG', $m[5]) !== false) {
            if ($s[0] !== '-') {
                $s = (\strpos($flags, '+') !== false ? '+' : (\strpos($flags, ' ') !== false ? ' ' : '')) . $s;
            }
            if (!$left && \strpos($flags, '0') !== false && \strlen($s) < $width) {
                $sign = \strpos('+- ', $s[0]) !== false ? $s[0] : '';
                $s = $sign . \str_pad(\substr($s, \strlen($sign)), $width - \strlen($sign), '0', \STR_PAD_LEFT);
            }
        }
        $pad = $width - len_($s);
        return $pad > 0 ? ($left ? $s . \str_repeat(' ', $pad) : \str_repeat(' ', $pad) . $s) : $s;
    }, $fmt);
    if ($args instanceof PyTuple && $i < \count($list)) {
        throw new TypeError_('not all arguments converted during string formatting');
    }
    return $out;
}

/** A float in one of the layouts e, f, g and %. */
function float_text(float $x, string $type, int $prec): string
{
    if (\is_nan($x)) {
        return \ctype_upper($type) ? 'NAN' : 'nan';
    }
    if (\is_infinite($x)) {
        $s = $x > 0 ? 'inf' : '-inf';
        return \ctype_upper($type) ? \strtoupper($s) : $s;
    }
    switch ($type) {
        case 'f': case 'F': return \sprintf('%.' . $prec . 'F', $x);
        case '%': return \sprintf('%.' . $prec . 'F', $x * 100) . '%';
        case 'e': case 'E':
            $s = \sprintf('%.' . $prec . 'e', $x);
            $s = \preg_replace_callback('/e([+-])(\d+)$/', function ($m) {
                return 'e' . $m[1] . \str_pad($m[2], 2, '0', \STR_PAD_LEFT);
            }, $s);
            return $type === 'E' ? \strtoupper($s) : $s;
        case 'g': case 'G':
            $prec = $prec ?: 1;
            if ($x == 0) {
                return '0';
            }
            $s = \sprintf('%.' . ($prec - 1) . 'e', $x);
            $e = (int)\substr($s, \strpos($s, 'e') + 1);
            if ($e < -4 || $e >= $prec) {
                list($m, $_) = \explode('e', $s);
                $m = \strpos($m, '.') === false ? $m : \rtrim(\rtrim($m, '0'), '.');
                $s = $m . 'e' . ($e < 0 ? '-' : '+') . \str_pad((string)\abs($e), 2, '0', \STR_PAD_LEFT);
            } else {
                $s = \sprintf('%.' . \max(0, $prec - 1 - $e) . 'F', $x);
                $s = \strpos($s, '.') === false ? $s : \rtrim(\rtrim($s, '0'), '.');
            }
            return $type === 'G' ? \strtoupper($s) : $s;
    }
    throw new ValueError_("Unknown format code '" . $type . "'");
}

/** format(value, spec), for f-strings. */
function format_($x, string $spec = ''): string
{
    if ($spec === '') {
        return str_($x);
    }
    if (\is_object($x) && \method_exists($x, '__format__')) {
        return $x->__format__($spec);
    }
    if (!\preg_match('/^(?:(.)?([<>=^]))?([-+ ])?(#)?(0)?(\d+)?([,_])?(?:\.(\d+))?([a-zA-Z%])?\z/us', $spec, $m, \PREG_UNMATCHED_AS_NULL)) {
        throw new ValueError_('Invalid format specifier');
    }
    $m += \array_fill(0, 10, null);
    $number = \is_int($x) || \is_float($x) || \is_bool($x);
    $fill = $m[1] ?? ($m[5] !== null && $number ? '0' : ' ');
    $align = $m[2] ?? ($m[5] !== null && $number ? '=' : ($number ? '>' : '<'));
    $type = $m[9];
    $prec = $m[8] === null ? null : (int)$m[8];
    if (!$number) {
        $s = str_($x);
        $s = $prec === null ? $s : slice($s, null, $prec);
        $sign = '';
    } else {
        if (\is_float($x) || \in_array($type, ['e', 'E', 'f', 'F', 'g', 'G', '%'], true)) {
            $s = $type === null ? ($prec === null ? frepr((float)$x) : float_text((float)$x, 'g', $prec)) : float_text((float)$x, $type, $prec ?? 6);
        } elseif ($type === 'x') {
            $s = \dechex((int)$x);
        } elseif ($type === 'X') {
            $s = \strtoupper(\dechex((int)$x));
        } elseif ($type === 'b') {
            $s = \decbin((int)$x);
        } elseif ($type === 'o') {
            $s = \decoct((int)$x);
        } else {
            $s = dec($x);
        }
        $sign = $s[0] === '-' ? '-' : ($m[3] === '+' || $m[3] === ' ' ? $m[3] : '');
        $s = \ltrim($s, '-');
        if ($m[7] !== null) {
            $s = \preg_replace_callback('/^\d+/', function ($d) use ($m) {
                return \strrev(\implode($m[7], \str_split(\strrev($d[0]), 3)));
            }, $s);
        }
    }
    $pad = (int)$m[6] - len_($s) - \strlen($sign);
    if ($pad <= 0) {
        return $sign . $s;
    }
    switch ($align) {
        case '<': return $sign . $s . \str_repeat($fill, $pad);
        case '^': return \str_repeat($fill, \intdiv($pad, 2)) . $sign . $s . \str_repeat($fill, $pad - \intdiv($pad, 2));
        case '=': return $sign . \str_repeat($fill, $pad) . $s;
    }
    return \str_repeat($fill, $pad) . $sign . $s;
}

function chr_($i): string
{
    if ($i < 0 || $i > 0x10ffff) {
        throw new ValueError_('chr() arg not in range(0x110000)');
    }
    return $i < 128 ? \chr($i) : \mb_chr($i, 'UTF-8');
}

function ord_($c): int
{
    if ($c instanceof PyBytes) {
        return \ord($c->b);
    }
    if (len_($c) !== 1) {
        throw new TypeError_('ord() expected a character, but string of length ' . len_($c) . ' found');
    }
    return \strlen($c) === 1 ? \ord($c) : \mb_ord($c, 'UTF-8');
}

// ---- methods of str and bytes -------------------------------------------------------------------------------------

/** The bytes of $s when it is bytes, and a function that wraps the result as $s was. */
function plain($s): string
{
    if (\is_string($s)) {
        return $s;
    }
    if ($s instanceof PyBytes) {
        return $s->b;
    }
    throw new AttributeError_("'" . type_($s)->__name__ . "' object has no such method");
}

function same($s, $result)
{
    return \is_string($s) ? $result : new PyBytes($result);
}

/** A text argument of the same kind as $s: mixing str and bytes is an error. */
function like($s, $x): string
{
    if (\is_string($s) ? \is_string($x) : $x instanceof PyBytes) {
        return \is_string($x) ? $x : $x->b;
    }
    throw new TypeError_('must be ' . (\is_string($s) ? 'str' : 'a bytes-like object') . ', not ' . type_($x)->__name__);
}

function strip_side($s, $chars, int $sides)
{
    $x = plain($s);
    if ($chars === null) {
        $x = $sides === 3 ? \trim($x, SPACES) : ($sides === 1 ? \ltrim($x, SPACES) : \rtrim($x, SPACES));
        if (\is_string($s) && $x !== '' && ((($sides & 1) && $x[0] >= "\x80") || (($sides & 2) && $x[\strlen($x) - 1] >= "\x80"))) {
            $re = $sides === 3 ? '/^' . SPACE_CLASS . '+|' . SPACE_CLASS . '+\z/u' : ($sides === 1 ? '/^' . SPACE_CLASS . '+/u' : '/' . SPACE_CLASS . '+\z/u');
            $y = @\preg_replace($re, '', $x);
            $x = $y === null ? $x : $y;
        }
        return same($s, $x);
    }
    $c = like($s, $chars);
    if ($c === '') {
        return $s;
    }
    if (\is_string($s) && !ascii($c)) {
        $class = '[' . \preg_quote($c, '/') . ']+';
        $re = $sides === 3 ? '/^' . $class . '|' . $class . '\z/u' : ($sides === 1 ? '/^' . $class . '/u' : '/' . $class . '\z/u');
        return \preg_replace($re, '', $x);
    }
    $c = \str_replace('..', '.', \addcslashes($c, '\\'));       // ".." is a range for trim()
    $c = \stripslashes($c);
    return same($s, $sides === 3 ? \trim($x, $c) : ($sides === 1 ? \ltrim($x, $c) : \rtrim($x, $c)));
}

function str_strip($s, $chars = null)
{
    return strip_side($s, $chars, 3);
}

function str_lstrip($s, $chars = null)
{
    return strip_side($s, $chars, 1);
}

function str_rstrip($s, $chars = null)
{
    return strip_side($s, $chars, 2);
}

function str_lower($s)
{
    $x = plain($s);
    return !\is_string($s) || ascii($x) ? same($s, ascii_case($x, true)) : \mb_strtolower($x, 'UTF-8');
}

function str_upper($s)
{
    $x = plain($s);
    return !\is_string($s) || ascii($x) ? same($s, ascii_case($x, false)) : \mb_strtoupper($x, 'UTF-8');
}

/** strtolower() follows the locale before PHP 8.2; this never does. */
function ascii_case(string $x, bool $lower): string
{
    return $lower ? \strtr($x, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')
        : \strtr($x, 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
}

function str_casefold($s)
{
    return ascii($s) ? ascii_case($s, true) : \mb_convert_case($s, \defined('MB_CASE_FOLD') ? \MB_CASE_FOLD : \MB_CASE_LOWER, 'UTF-8');
}

function str_title($s)
{
    return \preg_replace_callback('/\p{L}+/u', function ($m) {
        return str_capitalize($m[0]);
    }, $s);
}

function str_capitalize($s)
{
    return $s === '' ? '' : \mb_convert_case(\mb_substr($s, 0, 1, 'UTF-8'), \MB_CASE_TITLE, 'UTF-8') . str_lower(\mb_substr($s, 1, null, 'UTF-8'));
}

function str_startswith($s, $prefix, $start = 0, $end = null): bool
{
    if ($start !== 0 || $end !== null) {
        $s = slice($s, $start, $end);
    }
    $x = plain($s);
    foreach ($prefix instanceof PyTuple ? $prefix->a : [$prefix] as $p) {
        $p = like($s, $p);
        if (\strncmp($x, $p, \strlen($p)) === 0) {
            return true;
        }
    }
    return false;
}

function str_endswith($s, $suffix): bool
{
    $x = plain($s);
    foreach ($suffix instanceof PyTuple ? $suffix->a : [$suffix] as $p) {
        $p = like($s, $p);
        if ($p === '' || (\strlen($p) <= \strlen($x) && \substr_compare($x, $p, -\strlen($p)) === 0)) {
            return true;
        }
    }
    return false;
}

function str_removeprefix($s, $p)
{
    return str_startswith($s, $p) ? same($s, (string)\substr(plain($s), \strlen(plain($p)))) : $s;
}

function str_removesuffix($s, $p)
{
    return plain($p) !== '' && str_endswith($s, $p) ? same($s, (string)\substr(plain($s), 0, -\strlen(plain($p)))) : $s;
}

function str_join($s, $items)
{
    $a = arr($items);
    if (\is_string($s)) {
        foreach ($a as $i => $v) {
            if (!\is_string($v)) {
                throw new TypeError_('sequence item ' . $i . ': expected str instance, ' . type_($v)->__name__ . ' found');
            }
        }
        return \implode($s, $a);
    }
    return new PyBytes(\implode($s->b, \array_map(function ($v) use ($s) {
        return like($s, $v);
    }, $a)));
}

function str_split($s, $sep = null, $maxsplit = -1)
{
    $x = plain($s);
    if ($sep === null) {
        $x = plain(strip_side($s, null, 3));
        $u = \is_string($s) && !ascii($x);
        $parts = $x === '' ? [] : ($maxsplit === 0 ? [$x]
            : \preg_split($u ? '/' . SPACE_CLASS . '+/u' : '/[\s\x1c-\x1f]+/', $x, $maxsplit < 0 ? -1 : $maxsplit + 1));
        if ($maxsplit >= 0 && $parts && \count($parts) > $maxsplit) {     // the rest keeps its own spaces, on the right too
            $tail = plain(strip_side($s, null, 1));
            $parts[\count($parts) - 1] = (string)\substr($tail, (int)\strrpos($tail, \end($parts)));
        }
    } else {
        $sep = like($s, $sep);
        if ($sep === '') {
            throw new ValueError_('empty separator');
        }
        $parts = $maxsplit < 0 ? \explode($sep, $x) : \explode($sep, $x, $maxsplit + 1);
    }
    return new PyList(\is_string($s) ? $parts : \array_map('\\TsPy\\b', $parts));
}

function str_rsplit($s, $sep = null, $maxsplit = -1)
{
    if ($maxsplit < 0) {
        return str_split($s, $sep);
    }
    if ($sep === null) {
        $all = str_split($s)->a;
        if (\count($all) <= $maxsplit + 1) {
            return new PyList($all);
        }
        $x = plain($s);
        $out = [];
        for ($i = 0; $i < $maxsplit; $i++) {
            $w = \array_pop($all);
            $x = \rtrim($x, SPACES);
            $x = \substr($x, 0, \strlen($x) - \strlen(plain($w)));
            \array_unshift($out, $w);
        }
        \array_unshift($out, same($s, \rtrim($x, SPACES)));
        return new PyList($out);
    }
    $parts = \explode(like($s, $sep), plain($s));
    $keep = \max(0, \count($parts) - $maxsplit);
    if ($keep > 1) {
        \array_splice($parts, 0, $keep, [\implode(plain($sep), \array_slice($parts, 0, $keep))]);
    }
    return new PyList(\is_string($s) ? $parts : \array_map('\\TsPy\\b', $parts));
}

function str_splitlines($s, $keepends = false)
{
    $x = plain($s);
    if ($x === '') {
        return new PyList();
    }
    $re = \is_string($s) ? (ascii($x) ? '/\r\n|[\n\r\v\f\x1c-\x1e]/' : '/\r\n|[\n\r\v\f\x{1c}-\x{1e}\x{85}\x{2028}\x{2029}]/u') : '/\r\n|[\n\r]/';
    $parts = $keepends ? \preg_split(\str_replace(['/\r\n|', ']/'], ['/(?<=\r\n)|(?<=(?!\r\n)', '])(?<!\r(?=\n))/'], $re), $x) : \preg_split($re, $x);
    if (\end($parts) === '') {
        \array_pop($parts);
    }
    return new PyList(\is_string($s) ? $parts : \array_map('\\TsPy\\b', $parts));
}

function str_partition($s, $sep)
{
    $x = plain($s);
    $p = like($s, $sep);
    $i = \strpos($x, $p);
    if ($i === false) {
        return new PyTuple([$s, same($s, ''), same($s, '')]);
    }
    return new PyTuple([same($s, \substr($x, 0, $i)), $sep, same($s, (string)\substr($x, $i + \strlen($p)))]);
}

function str_rpartition($s, $sep)
{
    $x = plain($s);
    $p = like($s, $sep);
    $i = \strrpos($x, $p);
    if ($i === false) {
        return new PyTuple([same($s, ''), same($s, ''), $s]);
    }
    return new PyTuple([same($s, \substr($x, 0, $i)), $sep, same($s, (string)\substr($x, $i + \strlen($p)))]);
}

function str_replace($s, $old, $new, $count = -1)
{
    $x = plain($s);
    $o = like($s, $old);
    $n = like($s, $new);
    if ($count < 0 && $o !== '') {
        return same($s, \str_replace($o, $n, $x));
    }
    if ($o === '') {
        $chars = $x === '' ? [] : (\is_string($s) ? \mb_str_split($x, 1, 'UTF-8') : \str_split($x));
        $out = '';
        foreach ($chars as $i => $c) {
            $out .= ($count < 0 || $i < $count ? $n : '') . $c;
        }
        return same($s, $out . ($count < 0 || \count($chars) < $count ? $n : ''));
    }
    $parts = \explode($o, $x, $count + 1);
    return same($s, \implode($n, $parts));
}

function find_in($s, $sub, $start, $end, bool $last): int
{
    $x = plain($s);
    $p = \is_int($sub) ? \chr($sub) : like($s, $sub);
    if ($p === '') {                             // found at once (PHP 7 refuses to look for it)
        list($at, $n) = bounds(len_($s), $start, $end);
        return $start > len_($s) ? -1 : ($last ? $at + $n : $at);
    }
    if (!\is_string($s) || ascii($x)) {
        list($at, $n) = bounds(\strlen($x), $start, $end);
        if ($start > \strlen($x)) {
            return -1;
        }
        $part = $n === \strlen($x) ? $x : (string)\substr($x, $at, $n);
        $i = $last ? \strrpos($part, $p) : \strpos($part, $p);
        return $i === false ? -1 : $i + $at;
    }
    list($at, $n) = bounds(\mb_strlen($x, 'UTF-8'), $start, $end);
    $part = \mb_substr($x, $at, $n, 'UTF-8');
    $i = $last ? \strrpos($part, $p) : \strpos($part, $p);
    return $i === false ? -1 : \mb_strlen(\substr($part, 0, $i), 'UTF-8') + $at;
}

function str_find($s, $sub, $start = null, $end = null): int
{
    return find_in($s, $sub, $start, $end, false);
}

function str_rfind($s, $sub, $start = null, $end = null): int
{
    return find_in($s, $sub, $start, $end, true);
}

function str_index($s, $sub, $start = null, $end = null): int
{
    $i = find_in($s, $sub, $start, $end, false);
    if ($i < 0) {
        throw new ValueError_('substring not found');
    }
    return $i;
}

function str_rindex($s, $sub, $start = null, $end = null): int
{
    $i = find_in($s, $sub, $start, $end, true);
    if ($i < 0) {
        throw new ValueError_('substring not found');
    }
    return $i;
}

function str_count($s, $sub, $start = null, $end = null): int
{
    $s = $start === null && $end === null ? $s : slice($s, $start, $end);
    $p = like($s, $sub);
    return $p === '' ? len_($s) + 1 : \substr_count(plain($s), $p);
}

function str_isdigit($s): bool
{
    $x = plain($s);
    return $x !== '' && (\ctype_digit($x) || (\is_string($s) && !ascii($x) && (bool)@\preg_match('/^[\p{Nd}\x{b2}\x{b3}\x{b9}\x{2070}-\x{2079}\x{2080}-\x{2089}]+\z/u', $x)));
}

function str_isdecimal($s): bool
{
    return $s !== '' && (\ctype_digit($s) || (!ascii($s) && (bool)@\preg_match('/^\p{Nd}+\z/u', $s)));
}

function str_isalpha($s): bool
{
    return $s !== '' && (bool)@\preg_match('/^\p{L}+\z/u', $s);
}

function str_isalnum($s): bool
{
    return $s !== '' && (bool)@\preg_match('/^[\p{L}\p{N}]+\z/u', $s);
}

function str_isprintable($s): bool
{
    return !\preg_match(ascii($s) ? '/[\x00-\x1f\x7f]/' : '/[\p{C}\p{Zl}\p{Zp}]|(?! )\p{Zs}/u', $s);
}

function str_isspace($s): bool
{
    return $s !== '' && plain(strip_side($s, null, 3)) === '';
}

function str_isascii($s): bool
{
    return !\preg_match('/[\x80-\xff]/', plain($s));
}

function str_islower($s): bool
{
    return str_lower($s) === $s && str_upper($s) !== $s;
}

function str_isupper($s): bool
{
    return str_upper($s) === $s && str_lower($s) !== $s;
}

function str_zfill($s, $width)
{
    $pad = $width - len_($s);
    if ($pad <= 0) {
        return $s;
    }
    $sign = $s !== '' && ($s[0] === '-' || $s[0] === '+') ? $s[0] : '';
    return $sign . \str_repeat('0', $pad) . \substr($s, \strlen($sign));
}

function str_ljust($s, $width, $fill = ' ')
{
    return $s . \str_repeat($fill, \max(0, $width - len_($s)));
}

function str_rjust($s, $width, $fill = ' ')
{
    return \str_repeat($fill, \max(0, $width - len_($s))) . $s;
}

function str_center($s, $width, $fill = ' ')
{
    $pad = \max(0, $width - len_($s));
    $left = \intdiv($pad, 2) + ($pad & $width & 1);
    return \str_repeat($fill, $left) . $s . \str_repeat($fill, $pad - $left);
}

function str_hex($b): string
{
    return \bin2hex(plain($b));
}

/** str.maketrans() and translate(): a dict from characters (or code points) to text, None to delete. */
function str_maketrans($x, $y = null, $z = null)
{
    $d = new PyDict();
    if ($y !== null) {
        $to = iter($y);
        foreach (iter($x) as $i => $c) {
            $d->offsetSet(ord_($c), $to[$i]);
        }
        foreach ($z === null ? [] : iter($z) as $c) {
            $d->offsetSet(ord_($c), null);
        }
        return $d;
    }
    foreach (kv($x) as $k => $v) {
        $d->offsetSet(\is_string($k) ? ord_($k) : $k, $v);
    }
    return $d;
}

function str_translate($s, $table)
{
    $map = [];
    foreach (kv($table) as $k => $v) {
        $map[chr_($k)] = \is_int($v) ? chr_($v) : ($v ?? '');
    }
    return $map ? \strtr($s, $map) : $s;
}

/** str.format(): {}, {0}, {name}, each with an optional format. */
function str_format($s, $_kw = null, ...$args)
{
    $i = 0;
    return \preg_replace_callback('/\{\{|\}\}|\{(\w*)(?::([^{}]*))?\}/', function ($m) use ($args, $_kw, &$i) {
        if ($m[0] === '{{' || $m[0] === '}}') {
            return $m[0][0];
        }
        $v = $m[1] === '' ? $args[$i++] : (\ctype_digit($m[1]) ? $args[(int)$m[1]] : idx($_kw, $m[1]));
        return format_($v, $m[2] ?? '');
    }, $s);
}

// ---- encodings ----------------------------------------------------------------------------------------------------

function codec(string $name): string
{
    $n = \str_replace(['_', ' '], '-', \strtolower($name));
    $names = ['utf-8' => 'utf-8', 'utf8' => 'utf-8', 'utf-8-sig' => 'utf-8-sig', 'ascii' => 'ascii', 'us-ascii' => 'ascii', 'latin-1' => 'latin-1',
        'latin1' => 'latin-1', 'iso-8859-1' => 'latin-1', 'idna' => 'idna', 'utf-16' => 'UTF-16', 'utf-16-le' => 'UTF-16LE'];
    if (!isset($names[$n])) {
        throw new LookupError_('unknown encoding: ' . $name);
    }
    return $names[$n];
}

function str_encode($s, $encoding = 'utf-8', $errors = 'strict')
{
    if (!\is_string($s)) {
        throw new AttributeError_("'" . type_($s)->__name__ . "' object has no attribute 'encode'");
    }
    switch (codec($encoding)) {
        case 'utf-8':
            if ($errors !== 'surrogatepass' && \strpos($s, "\xED") !== false && \preg_match('/\xED[\xA0-\xBF]/', $s)) {   // a lone surrogate
                if ($errors === 'strict') {
                    throw new UnicodeEncodeError_("'utf-8' codec can't encode a character: surrogates not allowed");
                }
                $s = \preg_replace('/\xED[\xA0-\xBF][\x80-\xBF]/', $errors === 'ignore' ? '' : '?', $s);
            }
            return new PyBytes($s);
        case 'utf-8-sig':
            return new PyBytes("\xEF\xBB\xBF" . $s);
        case 'ascii':
            if (ascii($s)) {
                return new PyBytes($s);
            }
            if ($errors === 'ignore' || $errors === 'replace') {
                return new PyBytes(\preg_replace('/[^\x00-\x7f]/u', $errors === 'ignore' ? '' : '?', $s));
            }
            throw new UnicodeEncodeError_("'ascii' codec can't encode characters: ordinal not in range(128)");
        case 'latin-1':
            if (@\preg_match('/[^\x00-\xff]/u', $s)) {
                if ($errors === 'strict') {
                    throw new UnicodeEncodeError_("'latin-1' codec can't encode characters: ordinal not in range(256)");
                }
                $s = \preg_replace('/[^\x00-\xff]/u', $errors === 'ignore' ? '' : '?', $s);
            }
            return new PyBytes(\mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8'));
        case 'idna':
            return new PyBytes(to_idna($s));
        default:
            return new PyBytes(\mb_convert_encoding($s, codec($encoding), 'UTF-8'));
    }
}

/** "bücher.example" as "xn--bcher-kva.example" (RFC 3492). */
function to_idna(string $host): string
{
    $out = [];
    foreach (\explode('.', $host) as $label) {
        if ($label === '' && \count($out) !== \substr_count($host, '.')) {
            throw new UnicodeError_('label empty or too long');
        }
        $label = ascii($label) ? $label : 'xn--' . punycode(\class_exists('Normalizer') ? \Normalizer::normalize(str_casefold($label), \Normalizer::FORM_KC) : str_casefold($label));
        if (\strlen($label) > 63) {
            throw new UnicodeError_('label empty or too long');
        }
        $out[] = $label;
    }
    return \implode('.', $out);
}

function punycode(string $s): string
{
    $points = \array_map('\\TsPy\\ord_', \mb_str_split($s, 1, 'UTF-8'));
    $out = \implode('', \array_map('chr', \array_filter($points, function ($c) {
        return $c < 128;
    })));
    $b = $h = \strlen($out);
    $out .= $b ? '-' : '';
    $n = 128;
    $delta = 0;
    $bias = 72;
    $digits = 'abcdefghijklmnopqrstuvwxyz0123456789';
    while ($h < \count($points)) {
        $m = \min(\array_filter($points, function ($c) use ($n) {
            return $c >= $n;
        }));
        $delta += ($m - $n) * ($h + 1);
        $n = $m;
        foreach ($points as $c) {
            if ($c < $n) {
                $delta++;
            }
            if ($c === $n) {
                $q = $delta;
                for ($k = 36; ; $k += 36) {
                    $t = $k <= $bias ? 1 : ($k >= $bias + 26 ? 26 : $k - $bias);
                    if ($q < $t) {
                        break;
                    }
                    $out .= $digits[$t + ($q - $t) % (36 - $t)];
                    $q = \intdiv($q - $t, 36 - $t);
                }
                $out .= $digits[$q];
                $delta = $h === $b ? \intdiv($delta, 700) : \intdiv($delta, 2);
                $delta += \intdiv($delta, $h + 1);
                for ($k = 0; $delta > 455; $k += 36) {
                    $delta = \intdiv($delta, 35);
                }
                $bias = $k + \intdiv(36 * $delta, $delta + 38);
                $delta = 0;
                $h++;
            }
        }
        $delta++;
        $n++;
    }
    return $out;
}

function str_decode($b, $encoding = 'utf-8', $errors = 'strict')
{
    if (!($b instanceof PyBytes)) {
        throw new AttributeError_("'" . type_($b)->__name__ . "' object has no attribute 'decode'");
    }
    $x = $b->b;
    switch (codec($encoding)) {
        case 'utf-8-sig':
            if (\strncmp($x, "\xEF\xBB\xBF", 3) === 0) {
                $x = \substr($x, 3);
            }
            return decode_utf8($x, $errors);
        case 'utf-8':
            return decode_utf8($x, $errors);
        case 'ascii':
            if (!\preg_match('/[\x80-\xff]/', $x)) {
                return $x;
            }
            if ($errors === 'strict') {
                throw new UnicodeDecodeError_("'ascii' codec can't decode a byte: ordinal not in range(128)");
            }
            return \preg_replace('/[\x80-\xff]/', $errors === 'ignore' ? '' : "\u{FFFD}", $x);
        case 'latin-1':
            return \mb_convert_encoding($x, 'UTF-8', 'ISO-8859-1');
        default:
            return \mb_convert_encoding($x, 'UTF-8', codec($encoding));
    }
}

function decode_utf8(string $x, string $errors): string
{
    if (\preg_match('//u', $x)) {
        return $x;
    }
    if ($errors === 'strict') {
        throw new UnicodeDecodeError_("'utf-8' codec can't decode bytes: invalid data");
    }
    $by = $errors === 'ignore' ? '' : "\u{FFFD}";
    // Valid sequences are kept; what remains is replaced as Python does, one mark per maximal wrong prefix.
    return \preg_replace_callback(
        '/((?:[\x00-\x7f]|[\xc2-\xdf][\x80-\xbf]|\xe0[\xa0-\xbf][\x80-\xbf]|[\xe1-\xec\xee\xef][\x80-\xbf]{2}|\xed[\x80-\x9f][\x80-\xbf]|\xf0[\x90-\xbf][\x80-\xbf]{2}|[\xf1-\xf3][\x80-\xbf]{3}|\xf4[\x80-\x8f][\x80-\xbf]{2}){1,2000})'
        . '|\xe0[\xa0-\xbf]|[\xe1-\xec\xee\xef][\x80-\xbf]|\xed[\x80-\x9f]|\xf0[\x90-\xbf][\x80-\xbf]?|[\xf1-\xf3][\x80-\xbf]{1,2}|\xf4[\x80-\x8f][\x80-\xbf]?|[\x80-\xff]/',
        function ($m) use ($by) {
            return isset($m[1]) && $m[1] !== '' ? $m[1] : $by;
        }, $x);
}
