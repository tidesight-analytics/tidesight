<?php
/**
 * Python's sqlite3 on PHP's two SQLite extensions. Connections that write use the SQLite3 class, which binds floats as
 * floats. Read-only ones use PDO, because SQLite3 runs the first step of every SELECT twice: a report's
 * GROUP BY would cost double. Either one alone is enough.
 */
namespace TsPy\sqlite3;

use TsPy as P;

class Error extends P\Exception_ {}
class InterfaceError extends Error {}
class DatabaseError extends Error {}
class OperationalError extends DatabaseError {}
class IntegrityError extends DatabaseError {}
class DataError extends DatabaseError {}
class InternalError extends DatabaseError {}
class ProgrammingError extends DatabaseError {}

final class _G
{
    public static $sqlite_version = '';
    public static $PARSE_DECLTYPES = 1;
    public static $driver = null;      // "sqlite3" or "pdo", to force one (tests)
}

function failure(int $code, string $message)
{
    switch ($code & 0xff) {
        case 2: case 12: return new InternalError($message);
        case 7: return new P\MemoryError_($message);
        case 1: case 3: case 4: case 5: case 6: case 8: case 9: case 10: case 13: case 14: case 15: case 16: case 17:
            return new OperationalError($message);
        case 18: return new DataError($message);
        case 19: case 20: return new IntegrityError($message);
        case 21: return new ProgrammingError($message);
    }
    return new DatabaseError($message);
}

function Binary($x)
{
    return $x instanceof P\PyBytes ? $x : P\bytes_($x);
}

function connect($database, $timeout = 5.0, $detect_types = 0, $isolation_level = '', $check_same_thread = true, $factory = null,
                 $cached_statements = 128, $uri = false)
{
    $readonly = false;
    if ($uri && \strncmp($database, 'file:', 5) === 0) {
        list($database, $query) = \array_pad(\explode('?', \substr($database, 5), 2), 2, '');
        \parse_str($query, $options);
        $readonly = ($options['mode'] ?? '') === 'ro';
        $database = \rawurldecode($database);
    }
    return new Connection($database, $readonly, $timeout, $isolation_level);
}

final class Row implements \ArrayAccess, \Countable, \IteratorAggregate
{
    public $v;
    public $c;          // column name => place

    public function __construct(array $v, array $c)
    {
        $this->v = $v;
        $this->c = $c;
    }

    #[\ReturnTypeWillChange]
    public function offsetGet($k)
    {
        if (isset($this->c[$k]) && \is_string($k)) {
            return $this->v[$this->c[$k]];
        }
        if (\is_int($k)) {
            $i = $k < 0 ? $k + \count($this->v) : $k;
            if (!\array_key_exists($i, $this->v)) {
                throw new P\IndexError_('Index out of range');
            }
            return $this->v[$i];
        }
        foreach ($this->c as $name => $i) {
            if (\strcasecmp((string)$name, $k) === 0) {
                return $this->v[$i];
            }
        }
        throw new P\IndexError_('No item with that key');
    }

    public function offsetSet($k, $v): void
    {
        throw new P\TypeError_("'sqlite3.Row' object does not support item assignment");
    }

    public function offsetExists($k): bool
    {
        return isset($this->c[$k]);
    }

    public function offsetUnset($k): void
    {
        throw new P\TypeError_("'sqlite3.Row' object doesn't support item deletion");
    }

    public function count(): int
    {
        return \count($this->v);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->v);
    }

    public function keys()
    {
        return new P\PyList(\array_map('strval', \array_keys($this->c)));
    }

    public function _eq($o): bool
    {
        return $o instanceof Row && $this->c === $o->c && P\eq_arrays($this->v, $o->v);
    }
}

/** The SQLite3 class. */
final class ClassDriver
{
    public $db;

    public function __construct(string $path, bool $readonly, float $timeout)
    {
        try {
            $this->db = new \SQLite3($path, $readonly ? \SQLITE3_OPEN_READONLY : \SQLITE3_OPEN_READWRITE | \SQLITE3_OPEN_CREATE);
        } catch (\Throwable $e) {
            throw new OperationalError('unable to open database file');
        }
        $this->db->enableExceptions(true);       // warnings are deprecated since PHP 8.3
        $this->db->busyTimeout((int)($timeout * 1000));
    }

    private function fail()
    {
        throw failure($this->db->lastErrorCode(), $this->db->lastErrorMsg());
    }

    public function exec(string $sql): void
    {
        try {
            $this->db->exec($sql);
        } catch (\Exception $e) {
            $this->fail();
        }
    }

    public function prepare(string $sql)
    {
        try {
            return $this->db->prepare($sql) ?: $this->fail();
        } catch (OperationalError $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->fail();
        }
    }

    public function run($s, array $params, string $sql)
    {
        $s->clear();
        foreach ($params as $k => $v) {
            $k = \is_int($k) ? $k + 1 : ':' . $k;
            if (\is_string($v)) {
                $s->bindValue($k, $v, \SQLITE3_TEXT);
            } elseif (\is_int($v) || \is_bool($v)) {
                $s->bindValue($k, (int)$v, \SQLITE3_INTEGER);
            } elseif ($v === null || (\is_float($v) && \is_nan($v))) {
                $s->bindValue($k, null, \SQLITE3_NULL);
            } elseif (\is_float($v)) {
                $s->bindValue($k, $v, \SQLITE3_FLOAT);
            } elseif ($v instanceof P\PyBytes) {
                $s->bindValue($k, $v->b, \SQLITE3_BLOB);
            } else {
                throw new InterfaceError('Error binding parameter ' . $k . ': type \'' . P\type_($v)->__name__ . "' is not supported");
            }
        }
        try {
            $r = $s->execute();
        } catch (\Exception $e) {
            $r = false;
        }
        if ($r === false) {
            $e = failure($this->db->lastErrorCode(), $this->db->lastErrorMsg());
            $this->done($s, null);
            throw $e;
        }
        return $r;
    }

    public function names($s, $r): array
    {
        $out = [];
        for ($i = 0, $n = $r->numColumns(); $i < $n; $i++) {
            $out[] = $r->columnName($i);
        }
        return $out;
    }

    public function fetch($s, $r, string $sql)
    {
        try {
            $row = $r->fetchArray(\SQLITE3_NUM);
        } catch (\Exception $e) {
            $this->fail();
        }
        if ($row === false) {
            $code = $this->db->lastErrorCode();
            if ($code !== 0 && $code !== 100 && $code !== 101) {
                $this->fail();
            }
            return null;
        }
        foreach ($row as $i => $v) {
            if (\is_string($v) && $r->columnType($i) === \SQLITE3_BLOB) {
                $row[$i] = new P\PyBytes($v);
            }
        }
        return $row;
    }

    public function done($s, $r): void
    {
        try {
            $s->reset();
        } catch (\Exception $e) {
            return;             // it repeats the error of the statement's last step, already reported
        }
    }

    public function changes($s): int
    {
        return $this->db->changes();
    }

    public function last(): int
    {
        return $this->db->lastInsertRowID();
    }

    public function close(): void
    {
        $this->db->close();
    }
}

/** PDO. Blobs and texts both come as strings: columns not declared as text are asked for their type. */
final class PdoDriver
{
    private $db;
    private $unsure = [];

    public function __construct(string $path, bool $readonly, float $timeout)
    {
        try {
            $this->db = new \PDO('sqlite:' . $path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, 1000 => $readonly ? 1 : 6]);
        } catch (\Throwable $e) {
            throw new OperationalError('unable to open database file');
        }
        $this->db->exec('PRAGMA busy_timeout = ' . (int)($timeout * 1000));
    }

    private function fail(\PDOException $e)
    {
        throw failure((int)($e->errorInfo[1] ?? 1), (string)($e->errorInfo[2] ?? $e->getMessage()));
    }

    public function exec(string $sql): void
    {
        try {
            $this->db->exec($sql);
        } catch (\PDOException $e) {
            $this->fail($e);
        }
    }

    public function prepare(string $sql)
    {
        try {
            return $this->db->prepare($sql);
        } catch (\PDOException $e) {
            $this->fail($e);
        }
    }

    public function run($s, array $params, string $sql)
    {
        try {
            foreach ($params as $k => $v) {
                if (\is_float($v) && !\is_nan($v)) {       // PDO has no float: written into the text of the statement
                    $s = $this->db->prepare(self::with_floats($sql, $params));
                    $params = \array_values(\array_filter($params, function ($x) {
                        return !\is_float($x) || \is_nan($x);
                    }));
                    break;
                }
            }
            foreach ($params as $k => $v) {
                $k = \is_int($k) ? $k + 1 : ':' . $k;
                if (\is_string($v)) {
                    $s->bindValue($k, $v, \PDO::PARAM_STR);
                } elseif (\is_int($v) || \is_bool($v)) {
                    $s->bindValue($k, (int)$v, \PDO::PARAM_INT);
                } elseif ($v === null || \is_float($v)) {
                    $s->bindValue($k, null, \PDO::PARAM_NULL);
                } elseif ($v instanceof P\PyBytes) {
                    $s->bindValue($k, $v->b, \PDO::PARAM_LOB);
                } else {
                    throw new InterfaceError('Error binding parameter ' . $k . ': type \'' . P\type_($v)->__name__ . "' is not supported");
                }
            }
            $s->execute();
            return $s;
        } catch (\PDOException $e) {
            $this->fail($e);
        }
    }

    private static function with_floats(string $sql, array $params): string
    {
        $i = 0;
        return \preg_replace_callback('/\'(?:[^\']|\'\')*\'|"[^"]*"|--[^\n]*|\?/', function ($m) use ($params, &$i) {
            if ($m[0] !== '?') {
                return $m[0];
            }
            $v = $params[$i++] ?? null;
            return \is_float($v) && !\is_nan($v) ? (\is_infinite($v) ? ($v > 0 ? '9e999' : '-9e999') : '(' . P\frepr($v) . ')') : '?';
        }, $sql);
    }

    public function names($s, $r): array
    {
        $out = [];
        for ($i = 0, $n = $r->columnCount(); $i < $n; $i++) {
            $m = $r->getColumnMeta($i);
            $out[] = $m['name'];
            $this->unsure[$r->queryString][$i] = !isset($m['sqlite:decl_type']) || \stripos($m['sqlite:decl_type'], 'BLOB') !== false;
        }
        return $out;
    }

    public function fetch($s, $r, string $sql)
    {
        try {
            $row = $r->fetch(\PDO::FETCH_NUM);
        } catch (\PDOException $e) {
            $this->fail($e);
        }
        if ($row === false) {
            return null;
        }
        $unsure = $this->unsure[$r->queryString] ?? [];
        foreach ($row as $i => $v) {
            if (\PHP_VERSION_ID < 80100 && \is_string($v) && \is_numeric($v)) { // PDO gives numbers as strings there
                $type = $r->getColumnMeta($i)['native_type'] ?? '';
                if ($type === 'integer' || $type === 'double') {
                    $row[$i] = $type === 'integer' ? (int)$v : (float)$v;
                    continue;
                }
            }
            if (\is_string($v) && ($unsure[$i] ?? true)) {
                $m = $r->getColumnMeta($i);
                if ($m && \in_array('blob', $m['flags'], true)) {
                    $row[$i] = new P\PyBytes($v);
                }
            }
        }
        return $row;
    }

    public function done($s, $r): void
    {
        $r->closeCursor();
    }

    public function changes($s): int
    {
        return $s->rowCount();
    }

    public function last(): int
    {
        return (int)$this->db->lastInsertId();
    }

    public function close(): void
    {
        $this->db = null;
    }
}

final class Connection
{
    public $row_factory = null;
    public $isolation_level;
    public $text_factory = null;
    public $in_transaction = false;
    public $total_changes = 0;
    public $path;
    public $_d;
    public $_pool = [];
    public $_names = [];

    public function __construct(string $path, bool $readonly, $timeout, $isolation_level)
    {
        $this->path = $path;
        $this->isolation_level = $isolation_level;
        $class = \class_exists('SQLite3', false);
        $pdo = \class_exists('PDO', false) && \in_array('sqlite', \PDO::getAvailableDrivers(), true);
        // Before 8.1 (a host that went back to it: requires.php), PDO gives numbers as strings, and rounds some: only without the other.
        $use = _G::$driver ?? ($pdo && (!$class || $readonly && \PHP_VERSION_ID >= 80100) ? 'pdo' : 'sqlite3');
        if ($readonly && !\file_exists($path)) {
            throw new OperationalError('unable to open database file');
        }
        $this->_d = $use === 'pdo' ? new PdoDriver($path, $readonly, (float)$timeout) : new ClassDriver($path, $readonly, (float)$timeout);
    }

    public function _open()
    {
        if ($this->_d === null) {
            throw new ProgrammingError('Cannot operate on a closed database.');
        }
        return $this->_d;
    }

    public function execute($sql, $parameters = null)
    {
        return (new Cursor($this))->execute($sql, $parameters);
    }

    public function executemany($sql, $rows)
    {
        return (new Cursor($this))->executemany($sql, $rows);
    }

    public function executescript($sql): void
    {
        $this->commit();
        $this->_open()->exec($sql);
    }

    public function cursor()
    {
        return new Cursor($this);
    }

    public function commit(): void
    {
        if ($this->in_transaction) {
            $this->execute('COMMIT');
        }
    }

    public function rollback(): void
    {
        if ($this->in_transaction) {
            $this->execute('ROLLBACK');
        }
    }

    /** SQLite ends a transaction by itself on some errors: ask it, by trying to begin one. */
    public function _after_error(): void
    {
        if (!$this->in_transaction) {
            return;
        }
        try {
            $this->_d->exec('BEGIN');
            $this->_d->exec('ROLLBACK');
            $this->in_transaction = false;
        } catch (\Throwable $e) {
            return;
        }
    }

    public function backup($target, $pages = -1, $progress = null, $name = 'main', $sleep = 0.25): void
    {
        if (!\class_exists('SQLite3', false)) {
            $target->close();
            P\std('shutil');
            @\unlink($target->path);
            $this->_open()->exec("VACUUM INTO '" . \str_replace("'", "''", $target->path) . "'");
            return;
        }
        $from = $this->_open() instanceof ClassDriver ? $this->_d->db : new \SQLite3($this->path, \SQLITE3_OPEN_READONLY);
        $from->busyTimeout(60000);
        $to = $target->_open() instanceof ClassDriver ? $target->_d->db : new \SQLite3($target->path);
        if (!@$from->backup($to)) {
            throw failure($from->lastErrorCode() ?: 1, $from->lastErrorMsg());
        }
    }

    public function create_function($name, $narg, $func, $deterministic = false): void
    {
        $this->_open()->db->createFunction($name, $func, $narg);
    }

    public function close(): void
    {
        $this->_pool = [];
        if ($this->_d !== null) {
            $this->_d->close();
            $this->_d = null;
        }
        $this->in_transaction = false;
    }

    public function __enter__()
    {
        return $this;
    }

    public function __exit__($type, $e, $tb)
    {
        if ($e === null) {
            $this->commit();
        } else {
            $this->rollback();
        }
        return false;
    }
}

final class Cursor implements \IteratorAggregate
{
    public $connection;
    public $rowcount = -1;
    public $lastrowid = null;
    private $s = null;
    private $r = null;
    private $sql;
    private $names = [];
    private $places = [];

    public function __construct(Connection $c)
    {
        $this->connection = $c;
    }

    public function __destruct()
    {
        $this->release();
    }

    /** The statement goes back to its connection, to be used again. */
    private function release(): void
    {
        if ($this->s !== null) {
            $c = $this->connection;
            if ($c->_d !== null) {
                $c->_d->done($this->s, $this->r);
                if (\count($c->_pool) < 128) {
                    $c->_pool[$this->sql] = $this->s;
                }
            }
            $this->s = $this->r = null;
        }
    }

    public function execute($sql, $parameters = null)
    {
        $this->release();
        $c = $this->connection;
        $d = $c->_open();
        \preg_match('/^(?:\s+|--[^\n]*\n)*([A-Za-z]+)(?:\s+(TO)\b)?/', $sql, $m);
        $verb = \strtoupper($m[1] ?? '');
        $writes = $verb === 'INSERT' || $verb === 'UPDATE' || $verb === 'DELETE' || $verb === 'REPLACE';
        if ($writes && $c->isolation_level !== null && !$c->in_transaction) {
            $c->execute('BEGIN');
        }
        $params = [];
        if ($parameters instanceof P\PyDict) {
            foreach (P\kv($parameters) as $k => $v) {
                $params[(string)$k] = $v;
            }
        } elseif ($parameters !== null) {
            $params = P\arr($parameters);
        }
        try {
            if (!$params && ($verb === 'BEGIN' || $verb === 'COMMIT' || $verb === 'END' || $verb === 'ROLLBACK')) {
                $d->exec($sql);
                $c->in_transaction = $verb === 'BEGIN' || isset($m[2]);
                return $this;
            }
            if (isset($c->_pool[$sql])) {
                $s = $c->_pool[$sql];
                unset($c->_pool[$sql]);
            } else {
                $s = $d->prepare($sql);
            }
            $r = $d->run($s, $params, $sql);
        } catch (P\BaseException_ $e) {
            $c->_after_error();
            throw $e;
        }
        $this->sql = $sql;
        if (isset($c->_names[$sql]) && $verb !== 'PRAGMA') {
            list($this->names, $this->places) = $c->_names[$sql];
        } else {
            $this->names = $d->names($s, $r);
            $this->places = \array_flip(\array_unique($this->names));
            if (\count($c->_names) > 500) {
                $c->_names = [];
            }
            $c->_names[$sql] = [$this->names, $this->places];
        }
        $this->s = $s;
        $this->r = $r;
        $this->rowcount = -1;
        if ($writes) {
            $this->rowcount = $d->changes($r === $s ? $r : $s);
            $c->total_changes += $this->rowcount;
            if ($verb === 'INSERT' || $verb === 'REPLACE') {
                $this->lastrowid = $d->last();
            }
        }
        if (!$this->names) {
            $this->release();
        }
        return $this;
    }

    public function executemany($sql, $rows)
    {
        $n = 0;
        foreach (P\iter($rows) as $row) {
            $this->execute($sql, $row);
            $n += \max(0, $this->rowcount);
        }
        $this->rowcount = $n;
        return $this;
    }

    private function next_row()
    {
        if ($this->s === null) {
            return null;
        }
        $v = $this->connection->_open()->fetch($this->s, $this->r, $this->sql);
        if ($v === null) {
            $this->release();
            return null;
        }
        $f = $this->connection->row_factory;
        if ($f === null) {
            return new P\PyTuple($v);
        }
        if ($f instanceof P\PyClass && $f->php === Row::class) {
            return new Row($v, $this->places);
        }
        return $f($this, new P\PyTuple($v));
    }

    public function fetchone()
    {
        return $this->next_row();
    }

    public function fetchmany($size = 1)
    {
        $out = [];
        while ($size-- > 0 && ($row = $this->next_row()) !== null) {
            $out[] = $row;
        }
        return new P\PyList($out);
    }

    public function fetchall()
    {
        $out = [];
        while (($row = $this->next_row()) !== null) {
            $out[] = $row;
        }
        return new P\PyList($out);
    }

    public function getIterator(): \Traversable
    {
        while (($row = $this->next_row()) !== null) {
            yield $row;
        }
    }

    public function __next__()
    {
        $row = $this->next_row();
        if ($row === null) {
            throw new P\StopIteration_();
        }
        return $row;
    }

    public function __get($name)
    {
        if ($name === 'description') {
            return $this->names ? new P\PyTuple(\array_map(function ($n) {
                return new P\PyTuple([$n, null, null, null, null, null, null]);
            }, $this->names)) : null;
        }
        return P\missing_attr($this, $name);
    }

    public function close(): void
    {
        $this->release();
    }
}

_G::$sqlite_version = \class_exists('SQLite3', false) ? \SQLite3::version()['versionString'] : (new \PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn();
