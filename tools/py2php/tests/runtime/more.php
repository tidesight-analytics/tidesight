<?php
/** Modules only the tests use: pathlib, types, itertools, wsgiref.util, uuid, decimal, pickle, xml, http.server, and the MaxMind writer. */
namespace TsPy\pathlib;

use TsPy as P;

P\std('os');

final class Path
{
    private $p;

    public function __construct($p)
    {
        $this->p = \rtrim(\str_replace('\\', '/', P\str_($p)), '/');
    }

    public function _div($o)
    {
        return new Path($this->p . '/' . P\str_($o));
    }

    public function __str__(): string
    {
        return \str_replace('/', \DIRECTORY_SEPARATOR, $this->p);
    }

    public function __fspath__(): string
    {
        return $this->__str__();
    }

    public function __get($name)
    {
        switch ($name) {
            case 'name': return \basename($this->p);
            case 'parent': return new Path(\dirname($this->p));
            case 'parents':
                $out = [];
                for ($p = $this->p; \dirname($p) !== $p; ) {
                    $out[] = new Path($p = \dirname($p));
                }
                return new P\PyList($out);
            case 'suffix': return \TsPy\os\path\splitext($this->p)->a[1];
        }
        return P\missing_attr($this, $name);
    }

    public function as_posix(): string
    {
        return $this->p;
    }

    public function resolve()
    {
        return new Path(\realpath($this->p) ?: $this->p);
    }

    public function exists(): bool
    {
        return \file_exists($this->p);
    }

    public function mkdir($mode = 511, $parents = false, $exist_ok = false): void
    {
        if (\is_dir($this->p) && $exist_ok) {
            return;
        }
        \mkdir($this->p, $mode, $parents);
    }

    public function open($mode = 'r', $buffering = -1, $encoding = null)
    {
        P\std('io');
        return \TsPy\io\open($this->p, $mode, $buffering, $encoding);
    }

    public function read_bytes()
    {
        return new P\PyBytes(\file_get_contents($this->p));
    }

    public function read_text($encoding = null): string
    {
        return \str_replace("\r\n", "\n", \file_get_contents($this->p));
    }

    public function write_bytes($data): int
    {
        return \file_put_contents($this->p, $data->b);
    }

    public function write_text($data, $encoding = null, $newline = null): int
    {
        return \file_put_contents($this->p, $data);
    }

    public function stat()
    {
        return \TsPy\os\stat($this->p);
    }

    public function _hash(): string
    {
        return 'path' . $this->p;
    }

    public function _eq($o): bool
    {
        return $o instanceof Path && $o->as_posix() === $this->p;
    }
}

namespace TsPy\types;

use TsPy as P;

#[\AllowDynamicProperties]
final class SimpleNamespace
{
    public function __construct($_kw = null)
    {
        foreach ($_kw === null ? [] : P\kv($_kw) as $k => $v) {
            $this->$k = $v;
        }
    }

    public function __call($name, $args)
    {
        return ($this->$name)(...$args);
    }
}

#[\AllowDynamicProperties]
final class ModuleType
{
    public $__name__;

    public function __construct($name)
    {
        $this->__name__ = $name;
    }
}

namespace TsPy\itertools;

use TsPy as P;

function product($repeat = 1, ...$its)
{
    $out = [[]];
    for ($i = 0; $i < $repeat; $i++) {
        foreach ($its as $it) {
            $next = [];
            foreach ($out as $o) {
                foreach (P\arr($it) as $v) {
                    $next[] = \array_merge($o, [$v]);
                }
            }
            $out = $next;
        }
    }
    foreach ($out as $o) {
        yield new P\PyTuple($o);
    }
}

namespace TsPy\wsgiref;

namespace TsPy\wsgiref\util;

use TsPy as P;

function setup_testing_defaults($environ): void
{
    P\std('io');
    foreach (['SERVER_NAME' => '127.0.0.1', 'SERVER_PROTOCOL' => 'HTTP/1.0', 'HTTP_HOST' => '127.0.0.1', 'REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '',
        'PATH_INFO' => '/', 'SERVER_PORT' => '80', 'wsgi.version' => new P\PyTuple([1, 0]), 'wsgi.run_once' => false, 'wsgi.multithread' => false,
        'wsgi.multiprocess' => false, 'wsgi.input' => new \TsPy\io\BytesIO(new P\PyBytes('')), 'wsgi.errors' => new \TsPy\io\StringIO(),
        'wsgi.url_scheme' => 'http'] as $k => $v) {
        $environ->setdefault($k, $v);
    }
}

namespace TsPy\decimal;

use TsPy as P;

final class Decimal
{
    private $s;

    public function __construct($s)
    {
        $this->s = P\str_($s);
    }

    public function _eq($o): bool
    {
        return $o instanceof Decimal && $o->s === $this->s;
    }

    public function _repr(): string
    {
        return "Decimal('" . $this->s . "')";
    }
}

namespace TsPy\xml;

namespace TsPy\xml\etree;

namespace TsPy\xml\etree\ElementTree;

use TsPy as P;

/** An element: tag as {namespace}name, attributes, children. */
final class Element
{
    private $e;

    public function __construct(\DOMElement $e)
    {
        $this->e = $e;
    }

    public function __get($name)
    {
        switch ($name) {
            case 'tag': return ($this->e->namespaceURI ? '{' . $this->e->namespaceURI . '}' : '') . $this->e->localName;
            case 'text': return $this->e->firstChild instanceof \DOMText ? $this->e->firstChild->data : null;
        }
        return P\missing_attr($this, $name);
    }

    public function get($name, $default = null)
    {
        return $this->e->hasAttribute($name) ? $this->e->getAttribute($name) : $default;
    }

    public function iter($tag = null)
    {
        $out = [];
        foreach ($this->e->getElementsByTagName('*') as $x) {
            $x = new Element($x);
            if ($tag === null || $x->tag === $tag) {
                $out[] = $x;
            }
        }
        return new P\PyList($out);
    }

    private function path(string $path, $ns = null): array
    {
        foreach ($ns === null ? [] : P\kv($ns) as $prefix => $uri) {
            $path = \preg_replace('/(^|\/)' . $prefix . ':/', '$1{' . \addcslashes($uri, '$\\') . '}', $path);
        }
        $at = [$this->e];
        \preg_match_all('~(\.//|/)?((?:\{[^}]*\})?[^/{]+)~', $path, $m, \PREG_SET_ORDER);
        foreach ($m as $s) {
            $next = [];
            foreach ($at as $e) {
                foreach ($s[1] === './/' ? $e->getElementsByTagName('*') : $e->childNodes as $x) {
                    if ($x instanceof \DOMElement && (new Element($x))->tag === $s[2]) {
                        $next[] = $x;
                    }
                }
            }
            $at = $next;
        }
        return \array_map(function ($x) {
            return new Element($x);
        }, $at);
    }

    public function findall($path, $namespaces = null)
    {
        return new P\PyList($this->path($path, $namespaces));
    }

    public function find($path, $namespaces = null)
    {
        return $this->path($path, $namespaces)[0] ?? null;
    }

    public function findtext($path)
    {
        $x = $this->find($path);
        return $x === null ? null : $x->text ?? '';
    }
}

function fromstring($text)
{
    $d = new \DOMDocument();
    if (!@$d->loadXML(P\plain($text))) {
        throw new P\ValueError_('not well-formed XML');
    }
    return new Element($d->documentElement);
}

namespace TsPy\pytest;

use TsPy as P;

/** test_geo's local HTTP server: requests to it are answered in this process. */
function fixture_server()
{
    P\std('urllib.request');
    P\std('types');
    $s = new \TsPy\types\SimpleNamespace(P\d(['url' => 'http://127.0.0.1:1', 'routes' => new P\PyDict(), 'log' => new P\PyList()]));
    $was = \TsPy\urllib\request\_G::$transport;
    \TsPy\urllib\request\_G::$transport = function ($method, $url, $headers, $body, $timeout, $sink) use ($s) {
        if (\strpos($url, 'http://127.0.0.1:1/') !== 0) {
            return 'connection refused';
        }
        $path = \substr($url, 18);
        $s->log->append(P\d(['path' => $path, 'authorization' => $headers['Authorization'] ?? null, 'user_agent' => $headers['User-agent'] ?? null]));
        list($status, $h, $b) = P\arr($s->routes->get($path, new P\PyTuple([404, new P\PyDict(), new P\PyBytes('not found')])));
        $h = P\kv_array($h) + ['Content-Length' => (string)\strlen($b->b)];
        \fwrite($sink, $b->b);
        return [$status, [200 => 'OK', 302 => 'Found', 404 => 'Not Found', 503 => 'Service Unavailable'][$status] ?? '', $h];
    };
    yield $s;
    \TsPy\urllib\request\_G::$transport = $was;
}

/** conftest.fake_site(): a function that also remembers what it was asked. */
final class FakeSite
{
    public $asked;
    private $f;

    public function __construct($f)
    {
        $this->asked = new P\PyList();
        $this->f = $f;
    }

    public function __invoke($url, $timeout)
    {
        $this->asked->append($url);
        return ($this->f)($url);
    }
}

function helper_fake_site($cfg, $root, $public_url, $status, $health)
{
    $prefix = (string)\parse_url($public_url, \PHP_URL_PATH);
    return new FakeSite(function ($url) use ($cfg, $root, $prefix, $status, $health) {
        $path = (string)\parse_url($url, \PHP_URL_PATH);
        if ($path === $prefix . 'health') {
            \parse_str((string)\parse_url($url, \PHP_URL_QUERY), $q);
            $answer = $health ?? \Tidesight\webcheck\check_digest($cfg, $q['check']);
            return new P\PyTuple([200, new P\PyBytes(\json_encode(['check' => $answer]))]);
        }
        $file = $root . '/' . \rawurldecode(\substr($path, \strlen($prefix)));
        if ($status === 200 && \strpos($path, $prefix) === 0 && \is_file($file)) {
            return new P\PyTuple([200, new P\PyBytes(\file_get_contents($file))]);
        }
        return new P\PyTuple([$status === 200 ? 404 : $status, new P\PyBytes('')]);
    });
}

/** Python checks signatures with its big integers; OpenSSL does here. */
function helper__verify($message, $signature): bool
{
    $key = \openssl_pkey_get_details(\openssl_pkey_get_private(\Tidesight\tests\test_searchengines\_pem()));
    return \openssl_verify($message->b, $signature->b, $key['key'], \OPENSSL_ALGO_SHA256) === 1;
}

function helper_test_rs256_refuses_what_is_not_a_key(): void
{
    foreach (['', 'hello', "-----BEGIN PRIVATE KEY-----\n!!!\n-----END PRIVATE KEY-----", "-----BEGIN PRIVATE KEY-----\nMAA=\n-----END PRIVATE KEY-----", null] as $bad) {
        try {
            \Tidesight\rs256\load_private_key($bad);
        } catch (\Tidesight\rs256\KeyFormatError $e) {
            continue;
        }
        _assert(false, 'a key was accepted: ' . $bad);
    }
}

function helper_test_rs256_matches_openssl(): void
{
    $t = '\\Tidesight\\tests\\test_searchengines\\';
    foreach (['pkcs8', 'pkcs1'] as $kind) {
        $pem = ($t . '_pem')($kind);
        foreach ([$pem, \str_replace("\n", '\\n', $pem)] as $text) {
            $s = \Tidesight\rs256\sign(\Tidesight\rs256\load_private_key($text), \Tidesight\tests\test_searchengines\_G::$MESSAGE);
            _assert(\bin2hex($s->b) === \Tidesight\tests\test_searchengines\_G::$OPENSSL_SIGNATURE, 'signature of a ' . $kind . ' key');
        }
    }
    $jwt = \Tidesight\rs256\jwt(\Tidesight\rs256\load_private_key(($t . '_pem')('pkcs8')), P\d(['iss' => 'x']), P\d(['kid' => 'k']));
    list($head, $claims, $sig) = \explode('.', $jwt);
    _assert(\base64_decode($head) === '{"kid":"k","alg":"RS256","typ":"JWT"}', 'head of the token');
    _assert(helper__verify(new P\PyBytes($head . '.' . $claims), new P\PyBytes(\base64_decode(\strtr($sig, '-_', '+/')))), 'signature of the token');
}

/** A .tar.gz as MaxMind publishes them. */
function helper_maxmind_archive($edition, $content, $member)
{
    $folder = $edition . '_20261007';
    $tar = '';
    foreach ([[$folder . '/COPYRIGHT.txt', 'Database and Contents Copyright (c) MaxMind'], [$folder . '/' . ($member ?: $edition . '.mmdb'), $content->b],
        [$folder . '/LICENSE.txt', 'GeoLite2 End User License Agreement']] as $f) {
        $h = \str_pad($f[0], 100, "\0") . "0000644\0" . "0000000\0" . "0000000\0" . \sprintf("%011o\0", \strlen($f[1])) . \sprintf("%011o\0", 0)
            . '        0' . \str_repeat("\0", 100) . "ustar\x0000" . \str_repeat("\0", 247);
        $sum = \sprintf("%06o\0 ", \array_sum(\array_map('ord', \str_split($h))));
        $tar .= \substr_replace($h, $sum, 148, 8) . $f[1] . \str_repeat("\0", (512 - \strlen($f[1]) % 512) % 512);
    }
    return new P\PyBytes(\gzencode($tar . \str_repeat("\0", 10240)));
}

namespace TsPy\mmdb_writer;

use TsPy as P;

/** mmdb_writer.py stays in Python: its functions run there (mmdb_bridge.py), on values sent as JSON. */
class Box
{
    public $v;

    public function __construct($v)
    {
        $this->v = $v;
    }
}

final class Uint16 extends Box {}
final class Uint32 extends Box {}
final class Uint64 extends Box {}
final class Uint128 extends Box {}
final class Int32 extends Box {}
final class Float32 extends Box {}
final class Raw extends Box {}
final class DataOffset extends Box {}
final class RawRecord extends Box {}

final class _G
{
    public static $METADATA_MARKER;
    public static $SEPARATOR;
    public static $TYPE_POINTER = 1;
    public static $TYPE_UTF8_STRING = 2;
    public static $TYPE_DOUBLE = 3;
    public static $TYPE_BYTES = 4;
    public static $TYPE_UINT16 = 5;
    public static $TYPE_UINT32 = 6;
    public static $TYPE_MAP = 7;
    public static $TYPE_INT32 = 8;
    public static $TYPE_UINT64 = 9;
    public static $TYPE_UINT128 = 10;
    public static $TYPE_ARRAY = 11;
    public static $TYPE_DATA_CACHE_CONTAINER = 12;
    public static $TYPE_END_MARKER = 13;
    public static $TYPE_BOOLEAN = 14;
    public static $TYPE_FLOAT = 15;
}

_G::$METADATA_MARKER = new P\PyBytes("\xab\xcd\xefMaxMind.com");
_G::$SEPARATOR = new P\PyBytes(\str_repeat("\0", 16));

function pack_value($x)
{
    if ($x === null || \is_bool($x) || \is_int($x)) {
        return $x;
    }
    if (\is_float($x)) {
        return ['f', P\repr_($x)];
    }
    if (\is_string($x)) {
        return ['s', \base64_encode($x)];
    }
    if ($x instanceof P\PyBytes) {
        return ['b', \base64_encode($x->b)];
    }
    if ($x instanceof Box) {
        return ['x', \substr(\get_class($x), 17), pack_value($x->v)];
    }
    if ($x instanceof \TsPy\ipaddress\BigBits) {
        return ['i', \bin2hex($x->b)];
    }
    if ($x instanceof P\PyDict) {
        $out = [];
        foreach (P\kv($x) as $k => $v) {
            $out[] = [pack_value($k), pack_value($v)];
        }
        return ['d', $out];
    }
    return [$x instanceof P\PyTuple ? 't' : 'l', \array_map('\\TsPy\\mmdb_writer\\pack_value', \array_values(P\arr($x)))];
}

function bridge(string $name, array $args, $kw)
{
    static $py = null;
    if ($py === null) {
        $py = \proc_open([\getenv('PYTHON') ?: 'python3', '-I', __DIR__ . '/../mmdb_bridge.py', \getenv('TIDESIGHT_TESTS')], [['pipe', 'r'], ['pipe', 'w']], $pipes);
        $py = [$py, $pipes];
    }
    \fwrite($py[1][0], \json_encode([$name, \array_map('\\TsPy\\mmdb_writer\\pack_value', $args), pack_value($kw ?? new P\PyDict())]) . "\n");
    \fflush($py[1][0]);
    $a = \json_decode(\fgets($py[1][1]), true);
    if (isset($a['error'])) {
        throw new P\ValueError_($a['error']);
    }
    return new P\PyBytes(\base64_decode($a['bytes']));
}

function build_database($networks, $_kw = null)
{
    return bridge('build_database', [$networks], $_kw);
}

function encode($value)
{
    return bridge('encode', [$value], null);
}

function control($type_num, $size)
{
    return bridge('control', [$type_num, $size], null);
}

function pointer($target, $size = null)
{
    return bridge('pointer', [$target, $size], null);
}

function write_database($path, $networks, $_kw = null)
{
    \file_put_contents(P\str_($path), build_database($networks, $_kw)->b);
    return $path;
}
