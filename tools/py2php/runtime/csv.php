<?php
/** Python's csv, with its default dialect. */
namespace TsPy\csv;

use TsPy as P;

class Error extends P\Exception_ {}

final class _G
{
    public static $limit = 131072;
    public static $QUOTE_MINIMAL = 0;
}

function field_size_limit($new = null): int
{
    $old = _G::$limit;
    _G::$limit = $new ?? $old;
    return $old;
}

function writer($csvfile, $dialect = 'excel', $delimiter = ',', $lineterminator = "\r\n")
{
    return new Writer($csvfile, $delimiter, $lineterminator);
}

function reader($csvfile, $dialect = 'excel', $delimiter = ',')
{
    return new P\PyIter(rows($csvfile, $delimiter));
}

final class Writer
{
    private $f;
    private $sep;
    private $end;

    public function __construct($f, string $sep, string $end)
    {
        $this->f = $f;
        $this->sep = $sep;
        $this->end = $end;
    }

    public function writerow($row)
    {
        $out = [];
        foreach (P\iter($row) as $v) {
            $s = $v === null ? '' : P\str_($v);
            $out[] = \strpbrk($s, $this->sep . "\"\r\n") === false ? $s : '"' . \str_replace('"', '""', $s) . '"';
        }
        return $this->f->write($out === [''] ? '""' . $this->end : \implode($this->sep, $out) . $this->end);
    }

    public function writerows($rows): void
    {
        foreach (P\iter($rows) as $r) {
            $this->writerow($r);
        }
    }
}

function rows($file, string $sep)
{
    $row = [];
    $field = '';
    $state = 0;          // 0 start of a field, 1 in a plain field, 2 in quotes, 3 a quote inside quotes
    foreach (P\iter($file) as $line) {
        $i = 0;
        $n = \strlen($line);
        while ($i < $n) {
            if ($state === 2) {
                $j = \strcspn($line, '"', $i);
                $field .= \substr($line, $i, $j);
                $i += $j;
                if ($i < $n) {
                    $state = 3;
                    $i++;
                }
                continue;
            }
            $c = $line[$i];
            if ($state === 3 && $c === '"') {
                $field .= '"';
                $state = 2;
                $i++;
            } elseif ($state === 0 && $c === '"') {
                $state = 2;
                $i++;
            } elseif ($c === $sep) {
                $row[] = $field;
                $field = '';
                $state = 0;
                $i++;
            } elseif ($c === "\n" || $c === "\r") {
                break;
            } else {
                $j = \strcspn($line, $sep . "\r\n", $i);
                $field .= \substr($line, $i, $j);
                $i += $j;
                $state = 1;
            }
            if (\strlen($field) > _G::$limit) {
                throw new Error('field larger than field limit (' . _G::$limit . ')');
            }
        }
        if ($state === 2) {
            continue;                       // the field goes on, on the next line
        }
        if ($row || $field !== '' || $state !== 0) {
            $row[] = $field;
        }
        yield new P\PyList($row);
        $row = [];
        $field = '';
        $state = 0;
    }
    if ($state === 2) {
        $row[] = $field;
        yield new P\PyList($row);
    }
}

final class DictReader implements \IteratorAggregate
{
    public $line_num = 0;
    private $rows;
    private $names;

    public function __construct($f, $fieldnames = null, $restkey = null, $restval = null)
    {
        $this->rows = reader($f);
        $this->names = $fieldnames;
    }

    public function __get($name)
    {
        if ($name === 'fieldnames') {
            if ($this->names === null) {
                $this->names = $this->rows->next_(null);
            }
            return $this->names;
        }
        return P\missing_attr($this, $name);
    }

    public function getIterator(): \Traversable
    {
        $names = $this->__get('fieldnames');
        if ($names === null) {
            return;
        }
        foreach ($this->rows as $r) {
            if (!$r->a) {
                continue;
            }
            $d = new P\PyDict();
            foreach ($names->a as $i => $n) {
                $d->offsetSet($n, $r->a[$i] ?? null);
            }
            if (\count($r->a) > \count($names->a)) {
                $d->offsetSet(null, new P\PyList(\array_slice($r->a, \count($names->a))));
            }
            yield $d;
        }
    }
}
