<?php
/** gzip, zlib, zip and tar, on PHP's zlib extension only (the zip extension is often missing). */
namespace TsPy\zlib;

use TsPy as P;

class error extends P\Exception_ {}

final class _G
{
    public static $MAX_WBITS = 15;
}

function compress($data, $level = -1)
{
    return new P\PyBytes(\gzcompress($data->b, $level));
}

function decompress($data, $wbits = 15)
{
    $d = decompressobj($wbits);
    $out = $d->decompress($data);
    if (!$d->eof) {
        throw new error('Error -5 while decompressing data: incomplete or truncated stream');
    }
    return $out;
}

function crc32($data, $value = 0): int
{
    return \crc32($data->b);
}

function decompressobj($wbits = 15)
{
    return new Decompress($wbits);
}

/** Decompression that never makes much more than asked: a few KB of input can hold gigabytes. */
final class Decompress
{
    public $eof = false;
    public $unconsumed_tail;
    public $unused_data;
    private $z;
    private $more = '';

    public function __construct($wbits)
    {
        $this->z = \inflate_init($wbits < 0 ? \ZLIB_ENCODING_RAW : ($wbits > 15 ? \ZLIB_ENCODING_GZIP : \ZLIB_ENCODING_DEFLATE));
        $this->unconsumed_tail = new P\PyBytes();
        $this->unused_data = new P\PyBytes();
    }

    public function decompress($data, $max_length = 0)
    {
        $in = $data->b;
        $out = $this->more;
        $this->more = '';
        $at = 0;
        $n = \strlen($in);
        while ($at < $n && !$this->eof && ($max_length <= 0 || \strlen($out) < $max_length)) {
            $s = @\inflate_add($this->z, \substr($in, $at, 1024), \ZLIB_SYNC_FLUSH);
            if ($s === false) {
                throw new error('Error -3 while decompressing data: incorrect data');
            }
            $out .= $s;
            $at += 1024;
            $this->eof = \inflate_get_status($this->z) === \ZLIB_STREAM_END;
        }
        if ($this->eof) {
            $used = \inflate_get_read_len($this->z);
            $this->unused_data = new P\PyBytes($used < $n ? (string)\substr($in, $used) : '');
        }
        $this->unconsumed_tail = new P\PyBytes($at < $n && !$this->eof ? \substr($in, $at) : '');
        if ($max_length > 0 && \strlen($out) > $max_length) {
            $this->more = \substr($out, $max_length);
            $out = \substr($out, 0, $max_length);
        }
        return new P\PyBytes($out);
    }

    public function flush()
    {
        $s = $this->more;
        $this->more = '';
        return new P\PyBytes($s);
    }
}

namespace TsPy\gzip;

use TsPy as P;

class BadGzipFile extends P\OSError_ {}

function compress($data, $compresslevel = 9, $mtime = null)
{
    return new P\PyBytes(\gzencode($data->b, $compresslevel));
}

function decompress($data)
{
    $s = @\gzdecode($data->b);
    if ($s === false) {
        throw new BadGzipFile('Not a gzipped file');
    }
    return new P\PyBytes($s);
}

function open($filename, $mode = 'rb', $compresslevel = 9, $encoding = null, $errors = null, $newline = null)
{
    $write = $mode[0] === 'w';
    $h = @\gzopen($filename, $write ? 'wb' . $compresslevel : 'rb');
    if ($h === false) {
        throw \TsPy\io\failure($filename);
    }
    return new \TsPy\io\File($h, $filename, $mode, \strpos($mode, 't') !== false, $encoding, $errors, $newline);
}

/** Reading through another file: a download, for instance. */
final class GzipFile extends \TsPy\io\Base
{
    private $src;
    private $z = null;
    private $left = '';

    public function __construct($filename = null, $mode = null, $compresslevel = 9, $fileobj = null, $mtime = null)
    {
        $this->src = $fileobj ?? \TsPy\io\open($filename, 'rb');
    }

    protected function pull(int $n)
    {
        while (true) {
            $in = $this->left !== '' ? $this->left : $this->src->read(16384)->b;
            $this->left = '';
            if ($in === '') {
                if ($this->z !== null) {
                    throw new P\EOFError_('Compressed file ended before the end-of-stream marker was reached');
                }
                return '';
            }
            if ($this->z === null) {
                if (\ltrim($in, "\0") === '') {
                    continue;                     // padding after the last member
                }
                $this->z = \inflate_init(\ZLIB_ENCODING_GZIP);
            }
            $before = \inflate_get_read_len($this->z);
            $s = @\inflate_add($this->z, $in, \ZLIB_SYNC_FLUSH);
            if ($s === false) {
                throw new BadGzipFile('Not a gzipped file');
            }
            if (\inflate_get_status($this->z) === \ZLIB_STREAM_END) {
                $this->left = (string)\substr($in, \inflate_get_read_len($this->z) - $before);
                $this->z = null;
            }
            if ($s !== '') {
                return $s;
            }
        }
    }
}

namespace TsPy\zipfile;

use TsPy as P;

class BadZipFile extends P\Exception_ {}

final class _G
{
    public static $ZIP_STORED = 0;
    public static $ZIP_DEFLATED = 8;
}

final class ZipInfo
{
    public $filename;
    public $date_time;
    public $compress_type = 0;
    public $external_attr = 0;
    public $file_size = 0;
    public $compress_size = 0;
    public $CRC = 0;
    public $_at = 0;

    public function __construct($filename = 'NoName', $date_time = null)
    {
        $this->filename = $filename;
        $this->date_time = $date_time ?? new P\PyTuple([1980, 1, 1, 0, 0, 0]);
    }

    public function is_dir(): bool
    {
        return \substr($this->filename, -1) === '/';
    }
}

final class ZipFile
{
    private $f;
    private $own;
    private $mode;
    private $method;
    private $list = [];
    private $central = '';
    private $size = 0;

    public function __construct($file, $mode = 'r', $compression = 0)
    {
        $this->mode = $mode;
        $this->method = $compression;
        $this->own = \is_string($file);
        $this->f = $this->own ? \TsPy\io\open($file, $mode === 'r' ? 'rb' : 'wb') : $file;
        if ($mode === 'r') {
            try {
                $this->index();
            } catch (BadZipFile $e) {
                $this->close();
                throw $e;
            }
        }
    }

    private function index(): void
    {
        $size = $this->f->seek(0, 2);
        $from = \max(0, $size - 65557);
        $this->f->seek($from);
        $tail = $this->f->read()->b;
        $i = \strrpos($tail, "PK\5\6");
        if ($i === false || \strlen($tail) < $i + 22) {
            throw new BadZipFile('File is not a zip file');
        }
        $e = \unpack('vdisk/vstart/vhere/vtotal/Vsize/Voffset', \substr($tail, $i + 4, 16));
        if ($e['offset'] === 0xffffffff || $e['total'] === 0xffff) {
            throw new BadZipFile('zip64 archives are not supported');
        }
        $this->f->seek($e['offset']);
        $c = $this->f->read($e['size'])->b;
        $at = 0;
        for ($k = 0; $k < $e['total']; $k++) {
            if (\substr($c, $at, 4) !== "PK\1\2" || \strlen($c) < $at + 46) {
                throw new BadZipFile('Bad magic number for central directory');
            }
            $h = \unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vname/vextra/vcomment/vdisk/viattr/Veattr/Voffset', \substr($c, $at + 4, 42));
            $name = \substr($c, $at + 46, $h['name']);
            $z = new ZipInfo($h['flags'] & 0x800 || P\ascii($name) ? $name : \mb_convert_encoding($name, 'UTF-8', 'CP850'));
            $z->compress_type = $h['method'];
            $z->file_size = $h['size'];
            $z->compress_size = $h['csize'];
            $z->CRC = $h['crc'];
            $z->external_attr = $h['eattr'];
            $z->_at = $h['offset'];
            $this->list[] = $z;
            $at += 46 + $h['name'] + $h['extra'] + $h['comment'];
        }
    }

    public function infolist()
    {
        return new P\PyList($this->list);
    }

    public function namelist()
    {
        return new P\PyList(\array_map(function ($z) {
            return $z->filename;
        }, $this->list));
    }

    public function getinfo($name)
    {
        foreach ($this->list as $z) {
            if ($z->filename === $name) {
                return $z;
            }
        }
        throw new P\KeyError_("There is no item named " . P\repr_($name) . ' in the archive');
    }

    public function open($name, $mode = 'r')
    {
        $z = $name instanceof ZipInfo ? $name : $this->getinfo($name);
        $this->f->seek($z->_at);
        $h = $this->f->read(30)->b;
        if (\substr($h, 0, 4) !== "PK\3\4") {
            throw new BadZipFile('Bad magic number for file header');
        }
        $n = \unpack('vname/vextra', \substr($h, 26, 4));
        if ($z->compress_type !== 0 && $z->compress_type !== 8) {
            throw new P\NotImplementedError_('That compression method is not supported');
        }
        return new Member($this->f, $z->_at + 30 + $n['name'] + $n['extra'], $z);
    }

    public function read($name)
    {
        return $this->open($name)->read();
    }

    public function writestr($info, $data): void
    {
        $z = $info instanceof ZipInfo ? $info : new ZipInfo($info);
        if (!($info instanceof ZipInfo)) {
            $z->compress_type = $this->method;
        }
        $raw = \is_string($data) ? $data : $data->b;
        $d = $z->date_time->a;
        $time = $d[3] << 11 | $d[4] << 5 | $d[5] >> 1;
        $date = ($d[0] - 1980) << 9 | $d[1] << 5 | $d[2];
        $body = $z->compress_type === 8 ? \gzdeflate($raw) : $raw;
        $flags = P\ascii($z->filename) ? 0 : 0x800;
        $common = \pack('vvvvvVVVvv', 20, $flags, $z->compress_type, $time, $date, \crc32($raw), \strlen($body), \strlen($raw), \strlen($z->filename), 0);
        $this->f->write(new P\PyBytes("PK\3\4" . $common . $z->filename . $body));
        $this->central .= "PK\1\2" . \pack('v', 0x0314) . $common . \pack('vvvVV', 0, 0, 0, $z->external_attr ?: 0600 << 16, $this->size) . $z->filename;
        $this->size += 30 + \strlen($z->filename) + \strlen($body);
        $this->list[] = $z;
    }

    public function close(): void
    {
        if ($this->f === null) {
            return;
        }
        if ($this->mode !== 'r') {
            $n = \count($this->list);
            $this->f->write(new P\PyBytes($this->central . "PK\5\6" . \pack('vvvvVVv', 0, 0, $n, $n, \strlen($this->central), $this->size, 0)));
        }
        if ($this->own) {
            $this->f->close();
        }
        $this->f = null;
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

/** One file of an archive, unpacked as it is read. */
final class Member extends \TsPy\io\Base
{
    private $src;
    private $pos;
    private $left;
    private $z = null;

    public function __construct($src, int $at, ZipInfo $info)
    {
        $this->src = $src;
        $this->pos = $at;
        $this->left = $info->compress_size;
        $this->name = $info->filename;
        if ($info->compress_type === 8) {
            $this->z = \inflate_init(\ZLIB_ENCODING_RAW);
        }
    }

    protected function pull(int $n)
    {
        while ($this->left > 0) {
            $this->src->seek($this->pos);
            $in = $this->src->read(\min(16384, $this->left))->b;
            if ($in === '') {
                throw new P\EOFError_();
            }
            $this->pos += \strlen($in);
            $this->left -= \strlen($in);
            if ($this->z === null) {
                return $in;
            }
            $s = @\inflate_add($this->z, $in, \ZLIB_SYNC_FLUSH);
            if ($s === false) {
                throw new BadZipFile('Bad compressed data for file ' . P\repr_($this->name));
            }
            if ($s !== '') {
                return $s;
            }
        }
        return '';
    }
}

namespace TsPy\tarfile;

use TsPy as P;

class TarError extends P\Exception_ {}
class ReadError extends TarError {}

function open($name = null, $mode = 'r', $fileobj = null)
{
    $f = $fileobj ?? \TsPy\io\open($name, 'rb');
    return new TarFile(\strpos($mode, 'gz') === false ? $f : new \TsPy\gzip\GzipFile(null, 'rb', 9, $f));
}

final class TarInfo
{
    public $name;
    public $size;
    public $type;

    public function isfile(): bool
    {
        return $this->type === '0' || $this->type === "\0";
    }

    public function isreg(): bool
    {
        return $this->isfile();
    }

    public function isdir(): bool
    {
        return $this->type === '5';
    }
}

/** A tar read once, from start to end. */
final class TarFile implements \IteratorAggregate
{
    private $f;
    private $left = 0;       // bytes of the current member not read yet, padding included
    private $data = 0;

    public function __construct($f)
    {
        $this->f = $f;
    }

    private function skip(): void
    {
        while ($this->left > 0) {
            $n = \strlen($this->f->read(\min(1 << 20, $this->left))->b);
            if ($n === 0) {
                throw new ReadError('unexpected end of data');
            }
            $this->left -= $n;
        }
    }

    public function getIterator(): \Traversable
    {
        $long = null;
        while (true) {
            $this->skip();
            $h = $this->f->read(512)->b;
            if ($h === '' || \trim($h, "\0") === '') {
                return;
            }
            if (\strlen($h) < 512) {
                throw new ReadError('truncated header');
            }
            $m = new TarInfo();
            $m->name = \rtrim(\substr($h, 0, 100), "\0");
            $m->size = (int)\octdec(\trim(\substr($h, 124, 12), " \0"));
            $m->type = $h[156];
            if (\substr($h, 257, 5) === 'ustar' && ($prefix = \rtrim(\substr($h, 345, 155), "\0")) !== '' && \substr($h, 257, 8) !== "ustar  \0") {
                $m->name = $prefix . '/' . $m->name;
            }
            $this->data = $m->size;
            $this->left = \intdiv($m->size + 511, 512) * 512;
            if ($m->type === 'L' || $m->type === 'x' || $m->type === 'g') {       // a long name for the next member
                $s = $this->f->read($m->size)->b;
                $this->left -= $m->size;
                if ($m->type === 'L') {
                    $long = \rtrim($s, "\0");
                } elseif ($m->type === 'x' && \preg_match('/\d+ path=([^\n]*)\n/', $s, $p)) {
                    $long = $p[1];
                }
                continue;
            }
            $m->name = $long ?? $m->name;
            $long = null;
            yield $m;
        }
    }

    public function _read(int $n): string
    {
        $s = $this->data > 0 ? $this->f->read(\min($n, $this->data))->b : '';
        $this->data -= \strlen($s);
        $this->left -= \strlen($s);
        return $s;
    }

    public function extractfile($member)
    {
        return $member->isfile() ? new Extracted($this) : null;
    }

    public function close(): void
    {
    }

    public function __enter__()
    {
        return $this;
    }

    public function __exit__($type, $e, $tb)
    {
        return false;
    }
}

final class Extracted extends \TsPy\io\Base
{
    private $t;

    public function __construct(TarFile $t)
    {
        $this->t = $t;
    }

    protected function pull(int $n)
    {
        return $this->t->_read($n);
    }
}
