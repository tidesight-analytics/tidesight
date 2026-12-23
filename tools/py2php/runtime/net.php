<?php
/** urllib, http.client, ssl and socket. Requests go through a replaceable function: WordPress has its own way out. */
namespace TsPy\urllib;

\TsPy\std('io');

namespace TsPy\urllib\error;

use TsPy as P;

class URLError extends P\OSError_
{
    public $reason;

    public function __construct($reason, $filename = null)
    {
        parent::__construct($reason);
        $this->reason = $reason;
    }

    public function _str()
    {
        return '<urlopen error ' . P\str_($this->reason) . '>';
    }
}

class HTTPError extends URLError
{
    public $headers;
    public $fp;
    public $url;

    public function __construct($url, $code, $msg, $hdrs, $fp)
    {
        parent::__construct($msg);
        $this->url = $url;
        $this->code = $code;
        $this->headers = $hdrs;
        $this->fp = $fp;
    }

    public function read($n = -1)
    {
        return $this->fp === null ? new P\PyBytes() : $this->fp->read($n);
    }

    public function close(): void
    {
        if ($this->fp !== null) {
            $this->fp->close();
        }
    }

    public function _str()
    {
        return 'HTTP Error ' . $this->code . ': ' . $this->reason;
    }
}

namespace TsPy\urllib\parse;

use TsPy as P;

class SplitResult extends P\NamedTuple
{
    const FIELDS = ['scheme', 'netloc', 'path', 'query', 'fragment'];
    public $scheme;
    public $netloc;
    public $path;
    public $query;
    public $fragment;

    public function __construct($scheme, $netloc, $path, $query, $fragment)
    {
        $this->a = [$scheme, $netloc, $path, $query, $fragment];
        list($this->scheme, $this->netloc, $this->path, $this->query, $this->fragment) = $this->a;
    }

    public function geturl(): string
    {
        return urlunsplit($this);
    }

    private function host(): array
    {
        $n = $this->netloc;
        $i = \strrpos($n, '@');
        $n = $i === false ? $n : \substr($n, $i + 1);
        $b = \strpos($n, '[');
        if ($b !== false) {
            $n = \substr($n, $b + 1);
            $e = \strpos($n, ']');
            $host = $e === false ? $n : \substr($n, 0, $e);
            $rest = $e === false ? '' : (string)\substr($n, $e + 1);
            $c = \strpos($rest, ':');
            $port = $c === false ? null : \substr($rest, $c + 1);
        } else {
            $c = \strpos($n, ':');
            $host = $c === false ? $n : \substr($n, 0, $c);
            $port = $c === false ? null : \substr($n, $c + 1);
        }
        return [$host, $port === '' || $port === false ? null : $port];
    }

    private function user(): array
    {
        $i = \strrpos($this->netloc, '@');
        return $i === false ? [null, null] : \array_pad(\explode(':', \substr($this->netloc, 0, $i), 2), 2, null);
    }

    public function __get($name)
    {
        switch ($name) {
            case 'hostname':
                $h = $this->host()[0];
                if ($h === '') {
                    return null;
                }
                list($h, $zone) = \array_pad(\explode('%', $h, 2), 2, null);
                return P\str_lower($h) . ($zone === null ? '' : '%' . $zone);
            case 'port':
                $p = $this->host()[1];
                if ($p === null) {
                    return null;
                }
                if (!\ctype_digit($p)) {
                    throw new P\ValueError_('Port could not be cast to integer value as ' . P\repr_($p));
                }
                if ((int)$p > 65535 || \strlen($p) > 9) {
                    throw new P\ValueError_('Port out of range 0-65535');
                }
                return (int)$p;
            case 'username': return $this->user()[0];
            case 'password': return $this->user()[1];
        }
        return parent::__get($name);
    }
}

function urlsplit($url, $scheme = '', $allow_fragments = true)
{
    $url = \ltrim($url, "\0..\x20");
    $url = \str_replace(["\t", "\r", "\n"], '', $url);
    $scheme = \str_replace(["\t", "\r", "\n"], '', \trim($scheme, "\0..\x20"));
    $netloc = $query = $fragment = '';
    if (\preg_match('/^([a-zA-Z][a-zA-Z0-9+.\-]*):/', $url, $m)) {
        $scheme = \strtolower($m[1]);
        $url = (string)\substr($url, \strlen($m[0]));
    }
    if (\strncmp($url, '//', 2) === 0) {
        $n = \strcspn($url, '/?#', 2);
        $netloc = \substr($url, 2, $n);
        $url = (string)\substr($url, 2 + $n);
        $open = \strpos($netloc, '[') !== false;
        $close = \strpos($netloc, ']') !== false;
        if ($open !== $close) {
            throw new P\ValueError_('Invalid IPv6 URL');
        }
        if ($open) {
            $h = \explode(']', \explode('[', $netloc, 2)[1], 2)[0];
            if (!(\strncasecmp($h, 'v', 1) === 0 ? \preg_match('/^v[a-fA-F0-9]+\..+\z/i', $h) : @\inet_pton(\explode('%', $h)[0]) && \strpos($h, ':') !== false)) {
                throw new P\ValueError_(P\repr_($h) . ' does not appear to be an IPv4 or IPv6 address');
            }
        }
    }
    if ($allow_fragments && ($i = \strpos($url, '#')) !== false) {
        $fragment = (string)\substr($url, $i + 1);
        $url = \substr($url, 0, $i);
    }
    if (($i = \strpos($url, '?')) !== false) {
        $query = (string)\substr($url, $i + 1);
        $url = \substr($url, 0, $i);
    }
    if ($netloc !== '' && !P\ascii($netloc) && \class_exists('Normalizer')) {
        $n = \str_replace(['@', ':', '#', '?'], '', $netloc);
        $k = \Normalizer::normalize($n, \Normalizer::FORM_KC);
        if ($k !== $n && $k !== false && \strpbrk($k, '/?#@:') !== false) {
            throw new P\ValueError_('netloc ' . P\repr_($netloc) . ' contains invalid characters under NFKC normalization');
        }
    }
    return new SplitResult($scheme, $netloc, (string)$url, $query, $fragment);
}

function urlunsplit($parts): string
{
    list($scheme, $netloc, $url, $query, $fragment) = P\arr($parts);
    if ($netloc !== '' || \strncmp($url, '//', 2) === 0) {
        $url = '//' . $netloc . ($url !== '' && $url[0] !== '/' ? '/' : '') . $url;
    }
    return ($scheme !== '' ? $scheme . ':' : '') . $url . ($query !== '' ? '?' . $query : '') . ($fragment !== '' ? '#' . $fragment : '');
}

function urljoin($base, $url): string
{
    if ($base === '' || $url === '') {
        return $url ?: $base;
    }
    $b = urlsplit($base);
    $u = urlsplit($url, $b->scheme);
    if ($u->scheme !== $b->scheme || $u->netloc !== '') {
        return $u->netloc !== '' || $u->scheme !== $b->scheme ? $url : urlunsplit($u);
    }
    if ($u->path === '') {
        return urlunsplit([$b->scheme, $b->netloc, $b->path, $u->query !== '' ? $u->query : $b->query, $u->fragment]);
    }
    $path = $u->path[0] === '/' ? $u->path : \substr($b->path, 0, (int)\strrpos($b->path, '/') + 1) . $u->path;
    $out = [];
    foreach (\explode('/', $path) as $x) {
        if ($x === '..') {
            if (\count($out) > 1) {
                \array_pop($out);
            }
        } elseif ($x !== '.') {
            $out[] = $x;
        }
    }
    if (\preg_match('~/\.{1,2}\z~', $path)) {
        $out[] = '';
    }
    return urlunsplit([$b->scheme, $b->netloc, '/' . \ltrim(\implode('/', $out), '/'), $u->query, $u->fragment]);
}

function quote($string, $safe = '/', $encoding = null, $errors = null): string
{
    $raw = P\plain($string);
    return \preg_replace_callback('/[^A-Za-z0-9_.\-~' . \preg_quote($safe, '/') . ']/', function ($m) {
        return '%' . \strtoupper(\bin2hex($m[0]));
    }, $raw);
}

function quote_plus($string, $safe = ''): string
{
    return \str_replace(' ', '+', quote($string, $safe . ' '));
}

function urlencode($query, $doseq = false): string
{
    $out = [];
    $items = $query instanceof P\PyDict ? $query->items()->a : P\arr($query);
    foreach ($items as $p) {
        list($k, $v) = P\unpack($p, 2);
        if ($doseq && ($v instanceof P\PyList || $v instanceof P\PyTuple)) {
            foreach ($v->a as $x) {
                $out[] = quote_plus($k instanceof P\PyBytes ? $k : P\str_($k)) . '=' . quote_plus($x instanceof P\PyBytes ? $x : P\str_($x));
            }
            continue;
        }
        $out[] = quote_plus($k instanceof P\PyBytes ? $k : P\str_($k)) . '=' . quote_plus($v instanceof P\PyBytes ? $v : P\str_($v));
    }
    return \implode('&', $out);
}

function unquote($string, $encoding = 'utf-8', $errors = 'replace'): string
{
    if (\strpos($string, '%') === false) {
        return $string;
    }
    return \preg_replace_callback('/(?:%[0-9A-Fa-f]{2})+/', function ($m) use ($encoding, $errors) {
        return P\str_decode(new P\PyBytes(\rawurldecode($m[0])), $encoding, $errors);
    }, $string);
}

function unquote_plus($string, $encoding = 'utf-8', $errors = 'replace'): string
{
    return unquote(\str_replace('+', ' ', $string), $encoding, $errors);
}

function parse_qsl($qs, $keep_blank_values = false, $strict_parsing = false, $encoding = 'utf-8', $errors = 'replace', $max_num_fields = null, $separator = '&')
{
    $out = [];
    if ($max_num_fields !== null && $qs !== '' && \substr_count($qs, $separator) + 1 > $max_num_fields) {
        throw new P\ValueError_('Max number of fields exceeded');
    }
    foreach ($qs === '' || $qs === null ? [] : \explode($separator, $qs) as $pair) {
        if ($pair === '') {
            continue;
        }
        $i = \strpos($pair, '=');
        $v = $i === false ? '' : (string)\substr($pair, $i + 1);
        if ($i === false && !$keep_blank_values) {
            continue;
        }
        if ($v !== '' || $keep_blank_values) {
            $out[] = new P\PyTuple([unquote_plus($i === false ? $pair : \substr($pair, 0, $i), $encoding, $errors), unquote_plus($v, $encoding, $errors)]);
        }
    }
    return new P\PyList($out);
}

function parse_qs($qs, $keep_blank_values = false, $strict_parsing = false, $encoding = 'utf-8', $errors = 'replace', $max_num_fields = null, $separator = '&')
{
    $d = new P\PyDict();
    foreach (parse_qsl($qs, $keep_blank_values, $strict_parsing, $encoding, $errors, $max_num_fields, $separator)->a as $p) {
        $d->setdefault($p->a[0], new P\PyList())->append($p->a[1]);
    }
    return $d;
}

namespace TsPy\urllib\request;

use TsPy as P;

final class _G
{
    /** fn(method, url, [name => value], ?body, timeout, sink file): [status, reason, [name => value]], or an error text. */
    public static $transport = '\\TsPy\\urllib\\request\\send';
}

final class Request
{
    public $full_url;
    public $data;
    public $headers;
    public $method;
    /** Headers a redirect does not carry along: credentials for the first address only. */
    public $unredirected;

    public function __construct($url, $data = null, $headers = null, $origin_req_host = null, $unverifiable = false, $method = null)
    {
        $this->full_url = $url;
        $this->data = $data;
        $this->headers = new P\PyDict();
        $this->unredirected = new P\PyDict();
        foreach ($headers === null ? [] : P\kv($headers) as $k => $v) {
            $this->add_header($k, $v);
        }
        $this->method = $method;
    }

    public function add_header($key, $val): void
    {
        $this->headers->offsetSet(P\str_capitalize($key), $val);
    }

    public function add_unredirected_header($key, $val): void
    {
        $this->unredirected->offsetSet(P\str_capitalize($key), $val);
    }

    public function get_method(): string
    {
        return $this->method ?? ($this->data === null ? 'GET' : 'POST');
    }
}

/** Header names in any case. */
final class Headers
{
    private $h = [];

    public function __construct(array $h)
    {
        foreach ($h as $k => $v) {
            $this->h[\strtolower((string)$k)] = [(string)$k, $v];
        }
    }

    public function get($name, $default = null)
    {
        return $this->h[\strtolower($name)][1] ?? $default;
    }

    public function items()
    {
        return new P\PyList(\array_map(function ($p) {
            return new P\PyTuple($p);
        }, \array_values($this->h)));
    }

    public function __contains__($name): bool
    {
        return isset($this->h[\strtolower($name)]);
    }
}

/** An answer, kept in memory or in a temporary file when it is large. */
final class Response extends \TsPy\io\Base
{
    public $status;
    public $code;
    public $reason;
    public $headers;
    public $url;
    /** All of it is in $h: enrich/geo_update.py need not stop in the middle. */
    public $whole = true;
    private $h;

    public function __construct($handle, int $status, string $reason, array $headers, string $url)
    {
        $this->h = $handle;
        $this->status = $this->code = $status;
        $this->reason = $reason;
        $this->headers = new Headers($headers);
        $this->url = $url;
    }

    protected function pull(int $n)
    {
        return (string)\fread($this->h, $n);
    }

    public function getheader($name, $default = null)
    {
        return $this->headers->get($name, $default);
    }

    public function info()
    {
        return $this->headers;
    }

    public function geturl(): string
    {
        return $this->url;
    }

    public function getcode(): int
    {
        return $this->status;
    }

    public function close(): void
    {
        parent::close();
        if (\is_resource($this->h)) {
            \fclose($this->h);
        }
    }
}

function urlopen($url, $data = null, $timeout = null, $context = null)
{
    $r = $url instanceof Request ? $url : new Request($url, $data);
    for ($hops = 0; ; $hops++) {
        if (!\preg_match('~^https?://~i', $r->full_url)) {
            throw new \TsPy\urllib\error\URLError('unknown url type: ' . \explode(':', $r->full_url)[0]);
        }
        $headers = P\kv_array($r->headers) + P\kv_array($r->unredirected);
        $headers += ['User-agent' => 'Python-urllib/3'];
        $sink = \fopen('php://temp/maxmemory:2097152', 'w+b');
        $a = (_G::$transport)($r->get_method(), $r->full_url, $headers, $r->data === null ? null : $r->data->b, $timeout ?? 60, $sink);
        if (\is_string($a)) {
            \fclose($sink);
            throw new \TsPy\urllib\error\URLError($a);
        }
        \rewind($sink);
        $res = new Response($sink, $a[0], $a[1], $a[2], $r->full_url);
        if ($a[0] >= 200 && $a[0] < 300) {
            return $res;
        }
        $to = $res->headers->get('location');
        $m = $r->get_method();
        if ($to === null || !(\in_array($a[0], [301, 302, 303], true) || (\in_array($a[0], [307, 308], true) && $m !== 'POST'))) {
            throw new \TsPy\urllib\error\HTTPError($r->full_url, $a[0], $a[1], $res->headers, $res);
        }
        if ($hops >= 10) {
            throw new \TsPy\urllib\error\HTTPError($r->full_url, $a[0], 'too many redirections', $res->headers, $res);
        }
        $res->close();
        \TsPy\std('urllib.parse');
        $next = new Request(\str_replace(' ', '%20', \TsPy\urllib\parse\urljoin($r->full_url, $to)), null, null, null, false, $m === 'HEAD' ? 'HEAD' : 'GET');
        foreach (P\kv($r->headers) as $k => $v) {
            if (!\in_array(\strtolower($k), ['content-length', 'content-type'], true)) {
                $next->add_header($k, $v);
            }
        }
        $r = $next;
    }
}

/** The request itself, with curl or else PHP's own HTTP. Certificates are always checked. */
function send(string $method, string $url, array $headers, $body, $timeout, $sink)
{
    $lines = [];
    foreach ($headers as $k => $v) {
        $lines[] = $k . ': ' . \str_replace(["\r", "\n"], '', (string)$v);
    }
    if (\function_exists('curl_init')) {
        $got = [];
        $reason = '';
        $c = \curl_init($url);
        $o = [\CURLOPT_CUSTOMREQUEST => $method, \CURLOPT_HTTPHEADER => $lines, \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_CONNECTTIMEOUT => (int)\min(30, \max(1, $timeout)), \CURLOPT_LOW_SPEED_LIMIT => 1, \CURLOPT_LOW_SPEED_TIME => (int)\max(1, $timeout),
            \CURLOPT_FILE => $sink, \CURLOPT_PROTOCOLS => 3,
            \CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$got, &$reason, $sink) {
                if (\preg_match('~^HTTP/\S+ \d+ ?(.*)~', $line, $m)) {
                    $got = [];
                    $reason = \trim($m[1]);
                    \ftruncate($sink, 0);
                    \rewind($sink);
                } elseif (\strpos($line, ':')) {
                    list($k, $v) = \explode(':', $line, 2);
                    $got[\trim($k)] = \trim($v);
                }
                return \strlen($line);
            }];
        if ($body !== null) {
            $o[\CURLOPT_POSTFIELDS] = $body;
        }
        if ($method === 'HEAD') {
            $o[\CURLOPT_NOBODY] = true;
        }
        \curl_setopt_array($c, $o);
        $ok = \curl_exec($c);
        $code = (int)\curl_getinfo($c, \CURLINFO_RESPONSE_CODE);
        $error = \curl_error($c);
        return $ok === false ? ($error ?: 'connection failed') : [$code, $reason, $got];
    }
    $context = \stream_context_create(['http' => ['method' => $method, 'header' => $lines, 'content' => $body ?? '', 'timeout' => $timeout,
        'ignore_errors' => true, 'follow_location' => 0], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $h = @\fopen($url, 'rb', false, $context);
    if ($h === false) {
        return \error_get_last()['message'] ?? 'connection failed';
    }
    $code = 0;
    $reason = '';
    $got = [];
    foreach (\stream_get_meta_data($h)['wrapper_data'] ?? [] as $line) {
        if (\preg_match('~^HTTP/\S+ (\d+) ?(.*)~', $line, $m)) {
            $code = (int)$m[1];
            $reason = $m[2];
            $got = [];
        } elseif (\strpos($line, ':')) {
            list($k, $v) = \explode(':', $line, 2);
            $got[\trim($k)] = \trim($v);
        }
    }
    \stream_copy_to_stream($h, $sink);
    $timed = \stream_get_meta_data($h)['timed_out'] ?? false;
    \fclose($h);
    return $timed ? 'timed out' : [$code, $reason, $got];
}

namespace TsPy\http;

namespace TsPy\http\client;

use TsPy as P;

class HTTPException extends P\Exception_ {}

namespace TsPy\ssl;

function create_default_context()
{
    return null;
}

namespace TsPy\socket;

use TsPy as P;

class timeout extends P\TimeoutError_ {}

function gethostname(): string
{
    return \function_exists('gethostname') ? (string)@\gethostname() : (string)@\php_uname('n');
}
