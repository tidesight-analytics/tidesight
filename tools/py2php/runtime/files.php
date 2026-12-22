<?php
/** Files and folders: open(), io, os, os.path, shutil, glob, tempfile, file locks and memory maps. */
namespace TsPy\io;

use TsPy as P;

/** Python's exception for a failed file operation. */
function failure(string $path, string $what = '')
{
    \clearstatcache(true, $path);
    if (!@\file_exists($path) && !@\is_link($path)) {
        return new P\FileNotFoundError_(2, 'No such file or directory', $path);
    }
    if (@\is_dir($path) && $what !== 'dir') {
        return new P\IsADirectoryError_(21, 'Is a directory', $path);
    }
    if ($what === 'exists') {
        return new P\FileExistsError_(17, 'File exists', $path);
    }
    if (!@\is_writable($path) || !@\is_readable($path)) {
        return new P\PermissionError_(13, 'Permission denied', $path);
    }
    $e = \error_get_last();
    return new P\OSError_(5, $e['message'] ?? 'Input/output error', $path);
}

/** What every file has: reading by size and by line, as text or bytes. A kind of file gives pull() and put(). */
abstract class Base implements \IteratorAggregate
{
    public $name = '';
    public $mode = 'r';
    public $closed = false;
    public $encoding = null;
    protected $text = false;
    protected $errors = 'strict';
    protected $newline = null;
    protected $buf = '';
    protected $ended = false;
    protected $started = false;

    /** The next bytes, at most $n; '' at the end. */
    abstract protected function pull(int $n);

    protected function put(string $bytes)
    {
        throw new P\OSError_('not writable');
    }

    private function more(int $n): bool
    {
        if ($this->ended) {
            return false;
        }
        $s = $this->pull($n);
        if ($s === '') {
            $this->ended = true;
            return false;
        }
        if (!$this->started) {
            $this->started = true;
            if ($this->encoding !== null && P\codec($this->encoding) === 'utf-8-sig') {
                while (\strlen($s) < 3 && ($x = $this->pull(3)) !== '') {
                    $s .= $x;
                }
                $s = \strncmp($s, "\xEF\xBB\xBF", 3) === 0 ? \substr($s, 3) : $s;
            }
        }
        $this->buf .= $s;
        return true;
    }

    private function out(string $raw)
    {
        if (!$this->text) {
            return new P\PyBytes($raw);
        }
        $e = $this->encoding === null || P\codec($this->encoding) === 'utf-8-sig' ? 'utf-8' : $this->encoding;
        $s = P\str_decode(new P\PyBytes($raw), $e, $this->errors ?? 'strict');
        return $this->newline === null && \strpos($s, "\r") !== false ? \str_replace(["\r\n", "\r"], "\n", $s) : $s;
    }

    public function read($size = -1)
    {
        $this->check();
        if ($size === null || $size < 0) {
            while ($this->more(1 << 20)) {
                continue;
            }
            $s = $this->buf;
            $this->buf = '';
            return $this->out($s);
        }
        $bytes = $this->text ? $size * 4 : $size;
        while (\strlen($this->buf) < $bytes && $this->more(\max(8192, \min(1 << 20, $bytes - \strlen($this->buf))))) {
            continue;
        }
        if ($this->text) {
            $part = \mb_substr($this->buf, 0, $size, 'UTF-8');
            $this->buf = (string)\substr($this->buf, \strlen($part));
            return $this->out($part);
        }
        $part = (string)\substr($this->buf, 0, $size);
        $this->buf = (string)\substr($this->buf, $size);
        return new P\PyBytes($part);
    }

    public function read1($size = -1)
    {
        return $this->read($size < 0 ? 65536 : $size);
    }

    public function readline($size = -1)
    {
        return $this->out($this->line());
    }

    private $at = 0;       // lines given from the start of $buf: it is cut only now and then

    private function line(): string
    {
        $this->check();
        $from = 0;
        while (true) {
            $i = \strpos($this->buf, "\n", $from);
            if ($this->text && $this->newline !== "\n") {          // \r alone ends a line too
                $n = $i === false ? \strlen($this->buf) : $i;
                $r = \strcspn($this->buf, "\r", $from, $n - $from) + $from;
                if ($r < $n - ($i === false ? 1 : 0) && ($i === false || $r < $i - 1 || $this->buf[$r + 1] !== "\n")) {
                    $i = $this->buf[$r + 1] === "\n" ? $r + 1 : $r;
                }
            }
            if ($i !== false) {
                break;
            }
            $from = \max(0, \strlen($this->buf) - 1);
            if (!$this->more(65536)) {
                $i = \strlen($this->buf) - 1;
                break;
            }
        }
        $line = (string)\substr($this->buf, 0, $i + 1);
        $this->buf = (string)\substr($this->buf, $i + 1);
        return $line;
    }

    public function readlines()
    {
        return new P\PyList(\iterator_to_array($this->getIterator(), false));
    }

    public function getIterator(): \Traversable
    {
        while (($s = $this->line()) !== '') {
            yield $this->out($s);
        }
    }

    public function __next__()
    {
        $s = $this->line();
        if ($s === '') {
            throw new P\StopIteration_();
        }
        return $this->out($s);
    }

    public function write($data)
    {
        $this->check();
        if ($this->text) {
            if (!\is_string($data)) {
                throw new P\TypeError_('write() argument must be str, not ' . P\type_($data)->__name__);
            }
            $e = $this->encoding === null || P\codec($this->encoding) === 'utf-8-sig' ? 'utf-8' : $this->encoding;
            $this->put(P\str_encode($data, $e, $this->errors ?? 'strict')->b);
            return P\len_($data);
        }
        if (!($data instanceof P\PyBytes)) {
            throw new P\TypeError_("a bytes-like object is required, not '" . P\type_($data)->__name__ . "'");
        }
        $this->put($data->b);
        return \strlen($data->b);
    }

    public function writelines($lines)
    {
        foreach (P\iter($lines) as $l) {
            $this->write($l);
        }
    }

    protected function check()
    {
        if ($this->closed) {
            throw new P\ValueError_('I/O operation on closed file.');
        }
    }

    public function readable()
    {
        return true;
    }

    public function flush()
    {
    }

    public function close()
    {
        $this->closed = true;
        $this->buf = '';
    }

    public function __enter__()
    {
        return $this;
    }

    public function __exit__($type, $e, $tb)
    {
        $this->close();
        return false;
    }
}

/** A file of the disk, or any PHP stream. */
final class File extends Base
{
    public $h;

    public function __construct($handle, string $name, string $mode, bool $text, $encoding = null, $errors = null, $newline = null)
    {
        $this->h = $handle;
        $this->name = $name;
        $this->mode = $mode;
        $this->text = $text;
        $this->encoding = $encoding;
        $this->errors = $errors ?? 'strict';
        $this->newline = $newline;
    }

    protected function pull(int $n)
    {
        $s = @\fread($this->h, $n);
        if ($s === false) {
            throw failure($this->name);
        }
        return $s;
    }

    protected function put(string $bytes): void
    {
        $left = \strlen($bytes);
        $at = 0;
        while ($left > 0) {
            $n = @\fwrite($this->h, $at ? \substr($bytes, $at) : $bytes);
            if ($n === false || $n === 0) {
                throw new P\OSError_(28, 'No space left on device', $this->name);
            }
            $at += $n;
            $left -= $n;
        }
    }

    public function fileno()
    {
        return $this;
    }

    public function seek($offset, $whence = 0): int
    {
        if ($whence === 1) {
            $offset += $this->tell();
            $whence = 0;
        }
        \fseek($this->h, $offset, $whence);
        $this->buf = '';
        $this->ended = false;
        return \ftell($this->h);
    }

    public function tell(): int
    {
        return \ftell($this->h) - \strlen($this->buf);
    }

    public function truncate($size = null): int
    {
        \ftruncate($this->h, $size ?? $this->tell());
        return $size ?? $this->tell();
    }

    public function flush(): void
    {
        if (!@\fflush($this->h)) {
            throw new P\OSError_(28, 'No space left on device', $this->name);
        }
    }

    public function close(): void
    {
        if (!$this->closed) {
            if (isset(\TsPy\os\_G::$written[$this->name])) {
                \TsPy\os\_G::$written[$this->name] = \microtime(true);
            }
            parent::close();
            if (\is_resource($this->h)) {
                @\fclose($this->h);
            }
        }
    }

    public function isatty(): bool
    {
        return \function_exists('stream_isatty') && @\stream_isatty($this->h);
    }
}

function open($file, $mode = 'r', $buffering = -1, $encoding = null, $errors = null, $newline = null)
{
    if ($file instanceof File) {
        return new File($file->h, $file->name, $mode, \strpos($mode, 'b') === false, $encoding, $errors, $newline);
    }
    $path = P\str_($file);
    $text = \strpos($mode, 'b') === false;
    $m = \str_replace(['b', 't'], '', $mode);
    if (\strpos($path, "\0") !== false) {
        throw new P\ValueError_('embedded null byte');
    }
    if (@\is_dir($path)) {
        throw new P\IsADirectoryError_(21, 'Is a directory', $path);
    }
    if ($m[0] === 'x' && \file_exists($path)) {
        throw new P\FileExistsError_(17, 'File exists', $path);
    }
    $h = @\fopen($path, $m . 'b');
    if ($h === false) {
        throw $m[0] === 'r' || \is_dir(\dirname($path)) ? (\file_exists($path) || $m[0] === 'r' ? failure($path) : new P\PermissionError_(13, 'Permission denied', $path))
            : new P\FileNotFoundError_(2, 'No such file or directory', $path);
    }
    if ($m !== 'r') {
        \TsPy\os\_G::$written[$path] = \microtime(true);
    }
    return new File($h, $path, $mode, $text, $encoding, $errors, $newline);
}

class BytesIO extends Base
{
    protected $data;
    protected $pos = 0;

    public function __construct($initial = null)
    {
        $this->data = $initial === null ? '' : P\plain($initial);
    }

    protected function pull(int $n)
    {
        $s = (string)\substr($this->data, $this->pos, $n);
        $this->pos += \strlen($s);
        return $s;
    }

    protected function put(string $bytes)
    {
        $at = $this->pos - \strlen($this->buf);
        $this->buf = '';
        $this->ended = false;
        if ($at === \strlen($this->data)) {
            $this->data .= $bytes;
        } else {
            $this->data = \substr(\str_pad($this->data, $at, "\0"), 0, $at) . $bytes . \substr($this->data, $at + \strlen($bytes));
        }
        $this->pos = $at + \strlen($bytes);
    }

    public function seek($offset, $whence = 0)
    {
        $this->pos = $whence === 2 ? \strlen($this->data) + $offset : ($whence === 1 ? $this->tell() + $offset : $offset);
        $this->buf = '';
        $this->ended = false;
        return $this->pos;
    }

    public function tell()
    {
        return $this->pos - \strlen($this->buf);
    }

    public function truncate($size = null)
    {
        $this->data = \substr($this->data, 0, $size ?? $this->tell());
        return \strlen($this->data);
    }

    public function getvalue()
    {
        return $this->text ? $this->data : new P\PyBytes($this->data);
    }

    public function getbuffer()
    {
        return new P\PyBytes($this->data);
    }
}

final class StringIO extends BytesIO
{
    protected $text = true;
    protected $newline = "\n";

    public function __construct($initial = '', $newline = "\n")
    {
        parent::__construct($initial ?? '');
        $this->newline = $newline;
    }
}

/** Raw files written in Python give readinto(); buffered and text files are built on them. */
abstract class RawIOBase extends Base
{
    protected function pull(int $n)
    {
        $b = new P\PyBytearray(\str_repeat("\0", $n));
        $got = (int)$this->readinto($b);        // first: it fills $b
        return \substr($b->b, 0, $got);
    }
}

final class BufferedReader extends Base
{
    private $raw;

    public function __construct($raw, $buffer_size = 8192)
    {
        $this->raw = $raw;
    }

    protected function pull(int $n)
    {
        return $this->raw->read(\max($n, 65536))->b;
    }
}

final class TextIOWrapper extends Base
{
    private $raw;

    public function __construct($buffer, $encoding = null, $errors = null, $newline = null, $line_buffering = false, $write_through = false)
    {
        $this->raw = $buffer;
        $this->text = true;
        $this->encoding = $encoding;
        $this->errors = $errors ?? 'strict';
        $this->newline = $newline;
    }

    protected function pull(int $n)
    {
        return $this->raw->read($n)->b;
    }

    protected function put(string $bytes): void
    {
        $this->raw->write(new P\PyBytes($bytes));
    }

    public function close(): void
    {
        parent::close();
        $this->raw->close();
    }
}

namespace TsPy\os;

use TsPy as P;

final class _G
{
    public static $name;
    public static $sep;
    public static $altsep;
    public static $linesep = "\n";
    public static $pathsep = \PATH_SEPARATOR;
    public static $environ;
    /** When this process last wrote each file: PHP tells a file's time to the second only. */
    public static $written = [];
    public static $O_RDONLY = 0;
    public static $O_WRONLY = 1;
    public static $O_RDWR = 2;
    public static $O_CREAT = 64;
    public static $O_EXCL = 128;
    public static $O_TRUNC = 512;
    public static $O_APPEND = 1024;
    public static $O_BINARY = 0;
    public static $F_OK = 0;
    public static $R_OK = 4;
    public static $W_OK = 2;
    public static $X_OK = 1;
    public static $SEEK_SET = 0;
    public static $SEEK_CUR = 1;
    public static $SEEK_END = 2;
}
_G::$name = \DIRECTORY_SEPARATOR === '\\' ? 'nt' : 'posix';
_G::$sep = \DIRECTORY_SEPARATOR;
_G::$altsep = \DIRECTORY_SEPARATOR === '\\' ? '/' : null;
_G::$environ = new P\PyDict();
foreach (\getenv() ?: [] as $k => $v) {
    _G::$environ->offsetSet((string)$k, (string)$v);
}

abstract class PathLike {}

function fspath($path): string
{
    if (\is_string($path)) {
        return $path;
    }
    throw new P\TypeError_('expected str, bytes or os.PathLike object, not ' . P\type_($path)->__name__);
}

function fail(bool $ok, string $path, string $what = ''): void
{
    if (!$ok) {
        throw \TsPy\io\failure($path, $what);
    }
}

function open($path, $flags, $mode = 0777)
{
    $m = $flags & 1024 ? 'a' : ($flags & 128 ? 'x' : ($flags & 512 ? 'w' : ($flags & 64 ? 'c' : ($flags & 3 ? 'r+' : 'r'))));
    $old = \umask(0777 & ~$mode);           // created with these rights at once, not a moment later
    try {
        return \TsPy\io\open($path, $m . 'b');
    } finally {
        \umask($old);
    }
}

function fdopen($fd, $mode = 'r', $buffering = -1, $encoding = null, $errors = null, $newline = null)
{
    return \TsPy\io\open($fd, $mode, $buffering, $encoding, $errors, $newline);
}

function write($fd, $data): int
{
    return $fd->write($data);
}

function close($fd): void
{
    $fd->close();
}

function fsync($fd): void
{
    $fd->flush();
    if (\function_exists('fsync')) {
        @\fsync($fd->h);
    }
}

function makedirs($name, $mode = 0777, $exist_ok = false): void
{
    \clearstatcache(true, $name);
    if (@\is_dir($name)) {
        if (!$exist_ok) {
            throw new P\FileExistsError_(17, 'File exists', $name);
        }
        return;
    }
    if (!@\mkdir($name, $mode, true)) {
        \clearstatcache(true, $name);
        if (!@\is_dir($name)) {
            throw @\file_exists($name) ? new P\FileExistsError_(17, 'File exists', $name) : new P\PermissionError_(13, 'Permission denied', $name);
        }
    }
}

function mkdir($path, $mode = 0777): void
{
    if (@\file_exists($path)) {
        throw new P\FileExistsError_(17, 'File exists', $path);
    }
    if (!@\mkdir($path, $mode)) {
        throw @\is_dir(\dirname($path)) ? new P\PermissionError_(13, 'Permission denied', $path) : new P\FileNotFoundError_(2, 'No such file or directory', $path);
    }
}

function remove($path): void
{
    fail(@\unlink($path), $path);
}

function unlink($path): void
{
    remove($path);
}

function rmdir($path): void
{
    if (!@\rmdir($path)) {
        \clearstatcache(true, $path);
        throw @\is_dir($path) ? new P\OSError_(39, 'Directory not empty', $path) : \TsPy\io\failure($path);
    }
}

function utime($path, $times = null, $ns = null): void
{
    $t = $times !== null ? P\int_(P\idx($times, 1)) : ($ns !== null ? P\idx($ns, 1) / 1000000000 : \time());
    if (!@\touch(P\str_($path), (int)$t)) {
        throw \TsPy\io\failure(P\str_($path));
    }
    \clearstatcache();
}

function rename($src, $dst): void
{
    replace($src, $dst);
}

function replace($src, $dst): void
{
    for ($i = 0; !@\rename($src, $dst); $i++) {
        \clearstatcache();
        if (!@\file_exists($src) || $i >= 5 || \DIRECTORY_SEPARATOR === '/') {
            throw @\file_exists($src) ? new P\PermissionError_(13, 'Permission denied', $src) : new P\FileNotFoundError_(2, 'No such file or directory', $src);
        }
        \usleep(20000);        // Windows: someone has the file open for a moment
    }
    if (isset(_G::$written[$src])) {
        _G::$written[$dst] = _G::$written[$src];
        unset(_G::$written[$src]);
    }
    \clearstatcache();
}

function link($src, $dst): void
{
    if (@\file_exists($dst)) {
        throw new P\FileExistsError_(17, 'File exists', $dst);
    }
    if (!\function_exists('link') || !@\link($src, $dst)) {
        throw new P\OSError_(1, 'Operation not permitted', $dst);
    }
}

function chmod($path, $mode): void
{
    fail(@\chmod($path, $mode), $path);
}

function umask($mask): int
{
    return \umask($mask);
}

function access($path, $mode): bool
{
    \clearstatcache(true, $path);
    return @\file_exists($path) && (!($mode & 4) || @\is_readable($path)) && (!($mode & 2) || @\is_writable($path));
}

function listdir($path = '.')
{
    $a = @\scandir($path);
    if ($a === false) {
        throw @\file_exists($path) && !@\is_dir($path) ? new P\NotADirectoryError_(20, 'Not a directory', $path) : \TsPy\io\failure($path, 'dir');
    }
    return new P\PyList(\array_values(\array_diff($a, ['.', '..'])));
}

function walk($top, $topdown = true, $onerror = null, $followlinks = false)
{
    $names = @\scandir($top);
    if ($names === false) {
        return;
    }
    $dirs = $files = [];
    foreach (\array_diff($names, ['.', '..']) as $n) {
        if (@\is_dir($top . \DIRECTORY_SEPARATOR . $n)) {
            $dirs[] = $n;
        } else {
            $files[] = $n;
        }
    }
    $d = new P\PyList($dirs);
    if ($topdown) {
        yield new P\PyTuple([$top, $d, new P\PyList($files)]);
    }
    foreach ($d->a as $n) {
        $p = path\join($top, $n);
        if ($followlinks || !\is_link($p)) {
            foreach (walk($p, $topdown, $onerror, $followlinks) as $x) {
                yield $x;
            }
        }
    }
    if (!$topdown) {
        yield new P\PyTuple([$top, $d, new P\PyList($files)]);
    }
}

final class stat_result
{
    public $st_mode;
    public $st_size;
    public $st_mtime;
    public $st_mtime_ns;
    public $st_uid;
    public $st_ino;
    public $st_nlink;

    public function __construct(array $s)
    {
        $this->st_mode = $s['mode'];
        $this->st_size = $s['size'];
        $this->st_mtime = (float)$s['mtime'];
        $this->st_mtime_ns = $s['mtime'] * 1000000000;
        $this->st_uid = $s['uid'];
        $this->st_ino = $s['ino'];
        $this->st_nlink = $s['nlink'];
    }
}

function stat($path)
{
    $path = P\str_($path);
    \clearstatcache(true, $path);
    $s = @\stat($path);
    if ($s === false) {
        throw \TsPy\io\failure($path, 'dir');
    }
    $r = new stat_result($s);
    $t = _G::$written[$path] ?? null;
    if ($t !== null && (int)$t === $s['mtime']) {
        $r->st_mtime = $t;
        $r->st_mtime_ns = (int)($t * 1e9);
    }
    return $r;
}

function lstat($path)
{
    \clearstatcache(true, $path);
    $s = @\lstat($path);
    if ($s === false) {
        throw \TsPy\io\failure($path, 'dir');
    }
    return new stat_result($s);
}

function fstat($fd)
{
    return new stat_result(\fstat($fd->h));
}

function getpid(): int
{
    return (int)@\getmypid();
}

function getcwd(): string
{
    return (string)@\getcwd();
}

function getenv($key, $default = null)
{
    return _G::$environ->get($key, $default);
}

function urandom($n)
{
    return new P\PyBytes(\random_bytes($n));
}

function cpu_count(): int
{
    return 1;
}

namespace TsPy\os\path;

use TsPy as P;

const WINDOWS = \DIRECTORY_SEPARATOR === '\\';

function join($a, ...$parts): string
{
    foreach ($parts as $p) {
        if ($p !== '' && ($p[0] === '/' || (WINDOWS && ($p[0] === '\\' || isabs($p))))) {
            $a = $p;
        } elseif ($a === '' || \substr($a, -1) === '/' || (WINDOWS && \in_array(\substr($a, -1), ['\\', ':'], true))) {
            $a .= $p;
        } else {
            $a .= \DIRECTORY_SEPARATOR . $p;
        }
    }
    return $a;
}

function isabs($p): bool
{
    return WINDOWS ? (bool)\preg_match('~^(?:[A-Za-z]:)?[\\\\/]~', $p) : $p !== '' && $p[0] === '/';
}

function exists($p): bool
{
    $p = P\str_($p);
    \clearstatcache(true, $p);
    return $p !== '' && \strpos($p, "\0") === false && @\file_exists($p);
}

function lexists($p): bool
{
    return exists($p) || @\is_link($p);
}

function isfile($p): bool
{
    \clearstatcache(true, $p);
    return \strpos($p, "\0") === false && @\is_file($p);
}

function isdir($p): bool
{
    \clearstatcache(true, $p);
    return \strpos($p, "\0") === false && @\is_dir($p);
}

function islink($p): bool
{
    return @\is_link($p);
}

function getsize($p): int
{
    return \TsPy\os\stat($p)->st_size;
}

function getmtime($p): float
{
    return \TsPy\os\stat($p)->st_mtime;
}

/** [drive and root, the rest] */
function root(string $p): array
{
    \preg_match(WINDOWS ? '~^(?:[A-Za-z]:)?[\\\\/]*~' : '~^/*~', $p, $m);
    return [$m[0], \substr($p, \strlen($m[0]))];
}

function normpath($p): string
{
    if ($p === '') {
        return '.';
    }
    list($r, $rest) = root($p);
    $out = [];
    foreach (\preg_split(WINDOWS ? '~[\\\\/]+~' : '~/+~', $rest) as $x) {
        if ($x === '..' && $out && \end($out) !== '..') {
            \array_pop($out);
        } elseif ($x !== '' && $x !== '.' && !($x === '..' && $r !== '')) {
            $out[] = $x;
        }
    }
    if (WINDOWS) {
        $r = \str_replace('/', '\\', $r);
        $r = \preg_replace('~\\\\+$~', '\\', $r);
    } else {
        $r = $r === '' ? '' : '/';
    }
    return $r . \implode(\DIRECTORY_SEPARATOR, $out) ?: '.';
}

function abspath($p): string
{
    return normpath(isabs($p) ? $p : join(\TsPy\os\getcwd(), $p));
}

function realpath($p): string
{
    $r = @\realpath($p);
    if ($r !== false) {
        return $r;
    }
    $p = abspath($p);                  // what exists is resolved, the rest is added
    $up = dirname($p);
    return $up === $p ? $p : join(realpath($up), basename($p));
}

function cut(string $p): int
{
    $i = \strrpos($p, '/');
    $i = $i === false ? 0 : $i + 1;
    if (WINDOWS) {
        $j = \strrpos($p, '\\');
        $i = \max($i, $j === false ? 0 : $j + 1, \preg_match('/^[A-Za-z]:/', $p) ? 2 : 0);
    }
    return $i;
}

function dirname($p): string
{
    $i = cut($p);
    $head = \substr($p, 0, $i);
    $bare = \rtrim($head, WINDOWS ? '\\/' : '/');
    return $bare === '' || (WINDOWS && \preg_match('/^[A-Za-z]:$/', $bare)) ? (string)$head : $bare;
}

function basename($p): string
{
    return (string)\substr($p, cut($p));
}

function split($p)
{
    return new P\PyTuple([dirname($p), basename($p)]);
}

function splitext($p)
{
    $b = basename($p);
    $i = \strrpos($b, '.');
    if ($i === false || \strspn($b, '.') === $i + 1 || \strspn($b, '.') > $i) {
        return new P\PyTuple([$p, '']);
    }
    return new P\PyTuple([\substr($p, 0, \strlen($p) - \strlen($b) + $i), \substr($b, $i)]);
}

function expanduser($p): string
{
    if ($p === '' || $p[0] !== '~' || (isset($p[1]) && $p[1] !== '/' && $p[1] !== '\\')) {
        return $p;
    }
    $e = \TsPy\os\_G::$environ;
    $home = $e->get('HOME') ?? $e->get('USERPROFILE');
    return $home === null ? $p : \rtrim($home, '/\\') . \substr($p, 1);
}

function normcase($p): string
{
    return WINDOWS ? \strtolower(\str_replace('/', '\\', $p)) : $p;
}

function relpath($p, $start = '.'): string
{
    $a = abspath($start);
    $b = abspath($p);
    list($ra, $xa) = root($a);
    list($rb, $xb) = root($b);
    if (normcase($ra) !== normcase($rb)) {
        throw new P\ValueError_('path is on mount ' . P\repr_($rb) . ', start on mount ' . P\repr_($ra));
    }
    $xa = $xa === '' ? [] : \explode(\DIRECTORY_SEPARATOR, $xa);
    $xb = $xb === '' ? [] : \explode(\DIRECTORY_SEPARATOR, $xb);
    $i = 0;
    while ($i < \min(\count($xa), \count($xb)) && normcase($xa[$i]) === normcase($xb[$i])) {
        $i++;
    }
    return \implode(\DIRECTORY_SEPARATOR, \array_merge(\array_fill(0, \count($xa) - $i, '..'), \array_slice($xb, $i))) ?: '.';
}

function commonpath($paths): string
{
    $all = \array_map(function ($p) {
        return \explode(\DIRECTORY_SEPARATOR, normpath($p));
    }, P\arr($paths));
    $out = [];
    foreach ($all[0] as $i => $x) {
        foreach ($all as $p) {
            if (!isset($p[$i]) || normcase($p[$i]) !== normcase($x)) {
                return \implode(\DIRECTORY_SEPARATOR, $out) ?: ($i ? \DIRECTORY_SEPARATOR : '');
            }
        }
        $out[] = $x;
    }
    return \implode(\DIRECTORY_SEPARATOR, $out);
}

namespace TsPy\posixpath;

function basename($p): string
{
    return (string)\substr($p, (int)(\strrpos('/' . $p, '/')));
}

function dirname($p): string
{
    $i = \strrpos($p, '/');
    return $i === false ? '' : (\rtrim(\substr($p, 0, $i + 1), '/') ?: '/');
}

function join($a, ...$parts): string
{
    foreach ($parts as $p) {
        $a = $p !== '' && $p[0] === '/' ? $p : ($a === '' || \substr($a, -1) === '/' ? $a . $p : $a . '/' . $p);
    }
    return $a;
}

namespace TsPy\stat;

function S_IMODE($mode): int
{
    return $mode & 07777;
}

function S_ISDIR($mode): bool
{
    return ($mode & 0170000) === 0040000;
}

function S_ISREG($mode): bool
{
    return ($mode & 0170000) === 0100000;
}

namespace TsPy\shutil;

use TsPy as P;

final class Usage
{
    public $total;
    public $used;
    public $free;

    public function __construct($total, $free)
    {
        $this->total = $total;
        $this->free = $free;
        $this->used = $total - $free;
    }
}

function disk_usage($path)
{
    $free = \function_exists('disk_free_space') ? @\disk_free_space($path) : false;      // some hosts turn it off
    if ($free === false) {
        throw new P\OSError_(38, 'Function not implemented', $path);
    }
    $total = \function_exists('disk_total_space') ? @\disk_total_space($path) : false;
    return new Usage((int)$total, (int)$free);
}

function copyfile($src, $dst)
{
    if (!@\copy($src, $dst)) {
        throw @\file_exists($src) ? new P\PermissionError_(13, 'Permission denied', $dst) : new P\FileNotFoundError_(2, 'No such file or directory', $src);
    }
    return $dst;
}

function copy($src, $dst)
{
    return copy2($src, $dst);
}

function copy2($src, $dst)
{
    if (@\is_dir($dst)) {
        $dst = \TsPy\os\path\join($dst, \TsPy\os\path\basename($src));
    }
    copyfile($src, $dst);
    @\touch($dst, (int)@\filemtime($src));
    @\chmod($dst, (int)@\fileperms($src) & 07777);
    return $dst;
}

function copyfileobj($src, $dst, $length = 1048576): void
{
    while (P\t($b = $src->read($length ?: 1048576))) {
        $dst->write($b);
    }
}

function copytree($src, $dst, $symlinks = false)
{
    \TsPy\os\makedirs($dst);
    foreach (\TsPy\os\listdir($src)->a as $n) {
        $from = $src . \DIRECTORY_SEPARATOR . $n;
        $to = $dst . \DIRECTORY_SEPARATOR . $n;
        if (\is_link($from) && $symlinks) {
            @\symlink((string)\readlink($from), $to);
        } elseif (\is_dir($from)) {
            copytree($from, $to, $symlinks);
        } else {
            copy2($from, $to);
        }
    }
    return $dst;
}

function rmtree($path, $ignore_errors = false): void
{
    try {
        if (\is_link($path) || !\is_dir($path)) {
            throw \TsPy\io\failure($path, 'dir');
        }
        foreach (\TsPy\os\listdir($path)->a as $n) {
            $p = $path . \DIRECTORY_SEPARATOR . $n;
            if (\is_dir($p) && !\is_link($p)) {
                rmtree($p, $ignore_errors);
            } else {
                @\chmod($p, 0600);
                \TsPy\os\remove($p);
            }
        }
        \TsPy\os\rmdir($path);
    } catch (P\OSError_ $e) {
        if (!$ignore_errors) {
            throw $e;
        }
    }
}

function move($src, $dst)
{
    \TsPy\os\replace($src, $dst);
    return $dst;
}

namespace TsPy\fnmatch;

function fnmatchcase($name, $pat): bool
{
    return \fnmatch($pat, $name, \FNM_NOESCAPE);
}

namespace TsPy\glob;

use TsPy as P;

function glob($pathname, $recursive = false)
{
    $dir = \TsPy\os\path\dirname($pathname);
    $pat = \TsPy\os\path\basename($pathname);
    $dirs = \strpbrk($dir, '*?[') === false ? [$dir] : (@\is_dir($dir) ? [$dir] : glob($dir)->a);
    $out = [];
    foreach ($dirs as $d) {
        if (\strpbrk($pat, '*?[') === false) {
            if (@\file_exists(\TsPy\os\path\join($d, $pat))) {
                $out[] = \TsPy\os\path\join($d, $pat);
            }
            continue;
        }
        foreach (@\scandir($d === '' ? '.' : $d) ?: [] as $n) {
            if ($n[0] !== '.' && \fnmatch($pat, $n, \FNM_NOESCAPE)) {
                $out[] = \TsPy\os\path\join($d, $n);
            }
        }
    }
    return new P\PyList($out);
}

namespace TsPy\tempfile;

use TsPy as P;

function mkstemp($suffix = null, $prefix = null, $dir = null, $text = false)
{
    for ($i = 0; $i < 100; $i++) {
        $path = \TsPy\os\path\join($dir ?? \sys_get_temp_dir(), ($prefix ?? 'tmp') . \bin2hex(\random_bytes(5)) . ($suffix ?? ''));
        try {
            return new P\PyTuple([\TsPy\os\open($path, 1 | 64 | 128, 0600), $path]);
        } catch (P\FileExistsError_ $e) {
            continue;
        }
    }
    throw new P\FileExistsError_(17, 'No usable temporary file name found');
}

function gettempdir(): string
{
    return \sys_get_temp_dir();
}

function mkdtemp($suffix = null, $prefix = null, $dir = null): string
{
    $path = \TsPy\os\path\join($dir ?? \sys_get_temp_dir(), ($prefix ?? 'tmp') . \bin2hex(\random_bytes(5)) . ($suffix ?? ''));
    \TsPy\os\mkdir($path, 0700);
    return $path;
}

namespace TsPy\fcntl;

use TsPy as P;

final class _G
{
    public static $LOCK_SH = 1;
    public static $LOCK_EX = 2;
    public static $LOCK_NB = 4;
    public static $LOCK_UN = 8;
}

function flock($fd, $op): void
{
    if ($op & 8) {
        \flock($fd->h, \LOCK_UN);
        return;
    }
    if (!@\flock($fd->h, ($op & 2 ? \LOCK_EX : \LOCK_SH) | ($op & 4 ? \LOCK_NB : 0))) {
        throw new P\BlockingIOError_(11, 'Resource temporarily unavailable');
    }
}

namespace TsPy\msvcrt;

final class _G
{
    public static $LK_UNLCK = 0;
    public static $LK_LOCK = 1;
    public static $LK_NBLCK = 2;
}

function locking($fd, $mode, $nbytes): void
{
    \TsPy\fcntl\flock($fd, $mode === 0 ? 8 : 6);
}

namespace TsPy\mmap;

use TsPy as P;

final class _G
{
    public static $ACCESS_READ = 1;
}

/** A read-only file looked at by place, a few blocks at a time: databases of 60 MB never enter PHP's memory. */
final class mmap implements \ArrayAccess, \Countable
{
    const BLOCK = 8192;
    private $h;
    private $n;
    private $blocks = [];

    public function __construct($fd, $length = 0, $access = 1)
    {
        $this->h = @\fopen($fd->name, 'rb');
        if ($this->h === false) {
            throw \TsPy\io\failure($fd->name);
        }
        $this->n = (int)\fstat($this->h)['size'];
    }

    public function count(): int
    {
        return $this->n;
    }

    private function block(int $i): string
    {
        if (isset($this->blocks[$i])) {
            return $this->blocks[$i];
        }
        if (\count($this->blocks) >= 256) {           // 2 MB
            $this->blocks = \array_slice($this->blocks, 128, null, true);
        }
        \fseek($this->h, $i * self::BLOCK);
        return $this->blocks[$i] = (string)\fread($this->h, self::BLOCK);
    }

    public function bytes(int $at, int $n): string
    {
        $i = \intdiv($at, self::BLOCK);
        $o = $at - $i * self::BLOCK;
        if ($o + $n <= self::BLOCK) {
            return (string)\substr($this->block($i), $o, $n);
        }
        if ($n > 4 * self::BLOCK) {
            \fseek($this->h, $at);
            $s = '';
            while (\strlen($s) < $n && ($x = \fread($this->h, \min(1 << 20, $n - \strlen($s)))) !== false && $x !== '') {
                $s .= $x;
            }
            return $s;
        }
        $s = \substr($this->block($i), $o);
        while (\strlen($s) < $n && ($x = $this->block(++$i)) !== '') {
            $s .= $x;
        }
        return \substr($s, 0, $n);
    }

    #[\ReturnTypeWillChange]
    public function offsetGet($i)
    {
        $i = $i < 0 ? $i + $this->n : $i;
        if ($i < 0 || $i >= $this->n) {
            throw new P\IndexError_('mmap index out of range');
        }
        return \ord($this->block(\intdiv($i, self::BLOCK))[$i % self::BLOCK]);
    }

    public function offsetSet($i, $v): void
    {
        throw new P\TypeError_("mmap can't modify a readonly memory map.");
    }

    public function offsetExists($i): bool
    {
        return $i >= 0 && $i < $this->n;
    }

    public function offsetUnset($i): void
    {
        throw new P\TypeError_("mmap can't modify a readonly memory map.");
    }

    public function _slice($a, $b)
    {
        list($at, $n) = P\bounds($this->n, $a, $b);
        return new P\PyBytes($n ? $this->bytes($at, $n) : '');
    }

    public function rfind($sub, $start = null, $end = null): int
    {
        list($at, $n) = P\bounds($this->n, $start, $end);
        $i = \strrpos($this->bytes($at, $n), $sub->b);
        return $i === false ? -1 : $at + $i;
    }

    public function find($sub, $start = null, $end = null): int
    {
        list($at, $n) = P\bounds($this->n, $start, $end);
        $i = \strpos($this->bytes($at, $n), $sub->b);
        return $i === false ? -1 : $at + $i;
    }

    public function close(): void
    {
        $this->blocks = [];
        if (\is_resource($this->h)) {
            \fclose($this->h);
        }
    }
}
