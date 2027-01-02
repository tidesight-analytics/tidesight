<?php
/**
 * Tidesight without Python: the web app and the jobs, translated from server/python by tools/py2php, called from PHP.
 * The PHP edition (index.php next to this file) and the WordPress plugin (wordpress/) are both built on it.
 *
 *     Engine::load('/path/to/tidesight');                         // the folder with engine/, dashboard/, tracker/
 *     Engine::run(function () use ($config) {
 *         $answer = Engine::ask(Engine::app($config), 'GET', '/dashboard/api/sites');
 *         Engine::work($config, 20);                              // what `jobs.py cron` does, for 20 seconds
 *     });
 *
 * Everything runs inside Engine::run(): it sets PHP up for the translated code, and gives the settings back after.
 */

namespace Tidesight\App;

use TsPy as P;

final class Engine
{
    /** @var string|null */
    private static $root = null;

    /** The folder Tidesight is in: engine/ (translated code and its runtime), dashboard/ and tracker/build/. */
    public static function load(string $root): void
    {
        if (self::$root !== null) {
            return;
        }
        require_once $root . '/engine/runtime/core.php';
        P\Loader::$core = $root . '/engine/core';
        self::$root = $root;
    }

    /** What this PHP lacks to run Tidesight, in words for its owner. Empty: nothing. (Its version: collector/requires.php.) */
    public static function missing(): array
    {
        $out = [];
        if (PHP_INT_SIZE < 8) {
            $out[] = 'a 64-bit PHP';
        }
        foreach (['mbstring' => 'mbstring', 'json' => 'json', 'hash' => 'hash', 'zlib' => 'zlib', 'pcre' => 'pcre'] as $ext => $name) {
            if (!extension_loaded($ext)) {
                $out[] = 'the PHP extension ' . $name;
            }
        }
        if (!extension_loaded('sqlite3') && !extension_loaded('pdo_sqlite')) {
            $out[] = 'the PHP extension sqlite3 or pdo_sqlite';
        } elseif (version_compare(self::sqlite(), '3.24.0', '<')) {
            $out[] = 'SQLite 3.24 or later (this is ' . self::sqlite() . ')';
        }
        return $out;
    }

    public static function sqlite(): string
    {
        if (extension_loaded('sqlite3')) {
            return \SQLite3::version()['versionString'];
        }
        if (extension_loaded('pdo_sqlite')) {
            return (string)(new \PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn();
        }
        return '0';
    }

    /** Calls $work with PHP set up for the translated code. */
    public static function run(callable $work)
    {
        P\enter();
        try {
            return $work();
        } finally {
            P\leave();
        }
    }

    /** The web app (tidesight/wsgi.py), or a class made from it. */
    public static function app(string $config, string $class = '\\Tidesight\\wsgi\\App', bool $auth = true)
    {
        self::modules(['tidesight.wsgi', 'tidesight.config']);
        return new $class(new \Tidesight\config\ConfigHolder($config), $auth);
    }

    public static function config(string $config)
    {
        self::modules(['tidesight.config']);
        return \Tidesight\config\load($config);
    }

    /** Loads translated modules, and tells them where the dashboard and the tracker are. */
    public static function modules(array $names): void
    {
        foreach ($names as $name) {
            P\need($name);
        }
        if (isset(P\Loader::$done['tidesight.states'])) {
            \Tidesight\states\_G::$STARTED_BY = 'visits'; // nobody has to set up a scheduled task
        }
        if (isset(P\Loader::$done['tidesight.auth'])) {
            \Tidesight\auth\_G::$MEMORY_LASTS = false;
        }
        if (isset(P\Loader::$done['tidesight.users'])) {
            \Tidesight\users\_G::$SETUP_WHERE = 'in the folder whose name starts with “data-”, which your host\'s file manager shows';
        }
        if (isset(P\Loader::$done['tidesight.history'])) {
            \Tidesight\history\_G::$COMMAND_LINE = false;
            \Tidesight\history\_G::$MAX_UPLOAD = min(\Tidesight\history\_G::$MAX_UPLOAD, self::bytes((string)ini_get('post_max_size')) ?: PHP_INT_MAX,
                ini_get('enable_post_data_reading') ? self::bytes((string)ini_get('upload_max_filesize')) ?: PHP_INT_MAX : PHP_INT_MAX);
        }
        foreach (['wsgi' => '_REPO_ROOT', 'collect' => '_REPO_ROOT', 'webcheck' => 'CODE_DIR'] as $module => $variable) {
            if (isset(P\Loader::$done['tidesight.' . $module])) {
                $g = '\\Tidesight\\' . $module . '\\_G';
                $g::$$variable = self::$root;
            }
        }
        if (isset(P\Loader::$done['tidesight.webcheck'])) {
            \Tidesight\webcheck\_G::$HELP = 'docs/install-php.md';
        }
    }

    /** A size of php.ini in bytes: 64M. 0 when there is no limit. */
    private static function bytes(string $s): int
    {
        return (int)$s << (['k' => 10, 'm' => 20, 'g' => 30][strtolower(substr(trim($s), -1))] ?? 0);
    }

    /**
     * One request to the app: [status, [[name, value], ...], the body as an iterable of strings].
     * $server: more of what the web server says (as in $_SERVER); $body: a string, or null for this request's own.
     */
    public static function ask($app, string $method, string $path, string $query = '', array $server = [], ?string $body = ''): array
    {
        P\std('io');
        P\std('sys');
        if (strpos($path, '/history') !== false) {
            self::modules(['tidesight.history']);
        }
        $env = [];
        foreach ($server as $k => $v) {
            if (is_string($v) && (strncmp($k, 'HTTP_', 5) === 0 || in_array($k, self::FROM_SERVER, true))) {
                $env[$k] = self::latin1($v);
            }
        }
        if (strpos($path, '/api/') !== false) {
            unset($env['HTTP_ACCEPT_ENCODING']);    // the host's PHP or web server may compress the answer: never twice
        }
        $env = array_merge($env, [
            'REQUEST_METHOD' => $method, 'PATH_INFO' => self::latin1($path), 'QUERY_STRING' => self::latin1($query),
            'wsgi.version' => new P\PyTuple([1, 0]), 'wsgi.url_scheme' => self::https($server) ? 'https' : 'http',
            'wsgi.input' => is_string($body) ? new \TsPy\io\BytesIO(new P\PyBytes($body)) : \TsPy\io\open('php://input', 'rb'),
            'wsgi.errors' => \TsPy\sys\_G::$stderr, 'wsgi.multithread' => false, 'wsgi.multiprocess' => true, 'wsgi.run_once' => true,
        ]);
        $file = $body === null ? reset($_FILES) : false;    // whoever calls this has checked who asks (in WordPress, Page::api()). PHP took a wrapped file (wsgi.unwrap()) out of the body already
        if (is_string($body)) {
            $env['CONTENT_LENGTH'] = (string)strlen($body);
        } elseif ($file && is_string($file['tmp_name']) && is_uploaded_file($file['tmp_name'])) {
            $env = array_merge($env, ['wsgi.input' => \TsPy\io\open($file['tmp_name'], 'rb'), 'CONTENT_LENGTH' => (string)filesize($file['tmp_name']), 'CONTENT_TYPE' => 'application/zip']);
        }
        $answer = ['500 Internal Server Error', []];
        $chunks = $app(P\d($env), function ($status, $headers, $exc = null) use (&$answer) {
            $answer = [$status, $headers];
        });
        $out = [];
        foreach (P\iter($answer[1]) as $h) {
            $out[] = P\unpack($h, 2);
        }
        return [(int)$answer[0], $out, (function () use ($chunks) {
            foreach (P\iter($chunks) as $c) {
                yield $c->b;
            }
        })()];
    }

    const FROM_SERVER = ['CONTENT_TYPE', 'CONTENT_LENGTH', 'REMOTE_ADDR', 'SERVER_NAME', 'SERVER_PORT', 'SERVER_PROTOCOL', 'SCRIPT_NAME',
        'DOCUMENT_ROOT', 'SCRIPT_FILENAME', 'HTTPS'];

    /** The resolved configuration that goes with $config. Its name changes with the folder: a site that moved makes its own. */
    public static function json(string $config, string $folder = ''): string
    {
        return ($folder !== '' ? $folder : dirname($config)) . '/tidesight-' . substr(md5(str_replace('\\', '/', $config)), 0, 8) . '.json';
    }

    /** One of the tracker's requests (/collect, /chunk, /p.gif, /config.js, /ts.js…), answered by the PHP connector (server/php). $server: $_SERVER. */
    public static function collect(string $json, string $path, string $query, array $server): void
    {
        define('TIDESIGHT_CONFIG', $json);
        define('TIDESIGHT_EDITION', true); // the connector takes the path from PATH_INFO, and leaves to us which PHP a new installation needs
        require_once __DIR__ . '/collector/tidesight.php';
        \Tidesight\run(__DIR__, ['PATH_INFO' => $path, 'QUERY_STRING' => $query] + $server);
    }

    /** Whether $path is one the connector answers. */
    public static function collects(string $path): bool
    {
        return in_array($path, ['/collect', '/chunk', '/p.gif', '/config.js', '/config.json'], true) || strncmp($path, '/ts', 3) === 0;
    }

    /** Sends an answer of ask() to the browser. */
    public static function send(array $answer): void
    {
        list($status, $headers, $body) = $answer;
        http_response_code($status);
        $seen = [];
        foreach ($headers as $h) {
            $name = strtolower($h[0]);
            header($h[0] . ': ' . $h[1], !isset($seen[$name]));
            $seen[$name] = true;
        }
        foreach ($body as $part) {
            echo $part; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a whole answer (JSON, CSV, a page the app escaped), of the type its header says
            if (strlen($part) > 65536) {
                flush();
            }
        }
    }

    /**
     * What `jobs.py cron` does (visits from the raw events, reports, imports), within about $seconds.
     * Safe to call at any time and from several processes: one at a time works, the others return at once.
     * $offline: without the jobs that ask other servers.
     */
    public static function work(string $config, float $seconds, string $json = '', bool $offline = false): array
    {
        self::modules(['tidesight.jobs', 'tidesight.enrich.pipeline']);
        \Tidesight\enrich\pipeline\_G::$REBUILDS_IN_SLICES = true;     // hosts stop PHP after a while
        $done = \Tidesight\jobs\cmd_cron(\Tidesight\config\load($config), (object)['max_seconds' => $seconds, 'offline' => $offline]);
        if ($json !== '') {
            self::resolve($config, $json);
        }
        return json_decode(\TsPy\json\dumps($done, false, true, true, true, null, null, null, '\\TsPy\\str_'), true) ?: [];
    }

    /**
     * Writes the resolved configuration, which the PHP connector reads, when it changed. The connector refuses to work
     * with its data inside the website's folder; here that is allowed, because the caller checks that nobody can
     * download it (webcheck.py, and Front::exposed()).
     */
    public static function resolve(string $config, string $json): void
    {
        self::modules(['tidesight.config']);
        P\std('json');
        $doc = \Tidesight\config\load($config)->resolved();
        $doc->d['server']->offsetSet('allow_data_in_web_root', true);
        if ((string)$doc->d['server']->offsetGet('static_dir') === '') { // the connector serves /ts.js from nowhere unless told
            $doc->d['server']->offsetSet('static_dir', self::$root . '/tracker/build');
        }
        $text = \TsPy\json\dumps($doc, false, true, true, true, null, 2, null, null, true) . "\n";
        if (@file_get_contents($json) === $text) {
            @touch($json);
            return;
        }
        $tmp = $json . '.' . getmypid() . '.tmp';
        if (file_put_contents($tmp, $text) !== strlen($text)) {
            throw new \RuntimeException('cannot write ' . $tmp);
        }
        chmod($tmp, 0600);
        rename($tmp, $json);
    }

    /**
     * Whether a folder is on a disk that computers share over a network, where SQLite's write-ahead log is not safe
     * ([server] journal_mode). False when the system does not say.
     */
    public static function network(string $dir, string $mounts = '/proc/self/mounts'): bool
    {
        $dir = rtrim((string)realpath($dir), '/') . '/';
        $kind = '';
        $longest = -1;
        foreach (explode("\n", (string)@file_get_contents($mounts)) as $line) { // device, where, kind, …
            $m = explode(' ', $line);
            $at = rtrim(strtr($m[1] ?? '-', ['\\040' => ' ']), '/') . '/';
            if (isset($m[2]) && strlen($at) >= $longest && strncmp($dir, $at, strlen($at)) === 0) {
                list($longest, $kind) = [strlen($at), $m[2]];
            }
        }
        return (bool)preg_match('/^(nfs\d?|cifs|smb\w*|ceph|glusterfs|lustre|beegfs|gpfs|afs|9p|ocfs2|gfs2|fuse\.(glusterfs|ceph\S*|sshfs|s3fs|moosefs|mfs|juicefs))$/', $kind);
    }

    /** True once every $every seconds, for one process: whose turn it is to work. */
    public static function turn(string $folder, string $name, int $every): bool
    {
        $file = $folder . '/.' . $name . '-last';
        clearstatcache(true, $file);
        $now = time();
        if ($now - (int)@filemtime($file) < $every) {
            return false;
        }
        $h = @fopen($file, 'c');
        if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) {
            return $h === false;
        }
        clearstatcache(true, $file);
        $mine = $now - (int)@filemtime($file) >= $every || filesize($file) === 0;
        if ($mine) {
            ftruncate($h, 0);
            fwrite($h, (string)$now);
        }
        flock($h, LOCK_UN);
        fclose($h);
        return $mine;
    }

    /**
     * Calls $work(seconds it may take) when $every seconds have passed since it last ran, and keeps nobody waiting: once the
     * answer has gone where PHP can do that (PHP-FPM, LiteSpeed), otherwise in a request the site makes to itself, with $knock,
     * whose handler calls worker(). Where the site cannot reach itself either, $patient requests (a visitor's beacon,
     * which nobody watches) do a little of it themselves.
     */
    public static function later(string $folder, string $name, int $every, callable $knock, bool $patient, callable $work): void
    {
        $last = self::changed($folder . '/.' . $name . '-last');
        if (time() - $last < $every) {
            return;
        }
        if (self::release()) {
            if (self::turn($folder, $name, $every)) {
                $work(self::seconds());
            }
            return;
        }
        $asked = self::changed($folder . '/.' . $name . '-asked');
        if ($last >= $asked || time() - $asked > 3600) {
            @touch($folder . '/.' . $name . '-asked');
            if ($knock()) {
                return;
            }
        } elseif (time() - $asked < 30) {
            return;                 // on its way
        }
        if ($patient && self::turn($folder, $name, $every)) {
            $work(4.0);
        }
    }

    /** The other end of later(). It stops nobody: whoever calls it only makes the work happen on time. */
    public static function worker(string $folder, string $name, int $every, callable $work): void
    {
        @ignore_user_abort(true);
        header('Cache-Control: no-store');
        http_response_code(204);
        self::release();
        if (self::turn($folder, $name, $every)) {
            $work(self::seconds());
        }
    }

    /** How long a slice of work may take: hosts stop scripts after 30 seconds or more, and some count waiting too. */
    private static function seconds(): float
    {
        // <alone>
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        // </alone>
        $limit = (int)ini_get('max_execution_time');
        return $limit === 0 || $limit >= 60 ? 20.0 : max(4.0, $limit / 2);
    }

    // <alone>
    /** Starts a request to this site without waiting for its answer. It goes to the address this one came in by. $s: $_SERVER. */
    public static function knock(string $path, array $s): bool
    {
        $host = (string)($s['HTTP_HOST'] ?? '');
        if (!preg_match('/^[a-z0-9.:_\[\]-]+$/i', $host) || !function_exists('stream_socket_client')) {
            return false;
        }
        $addr = (string)(($s['SERVER_ADDR'] ?? '') ?: ($s['LOCAL_ADDR'] ?? '') ?: '127.0.0.1');
        $tls = self::https($s);
        $name = preg_replace('/:\d+$/', '', $host);
        $context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'peer_name' => $name, 'SNI_enabled' => true]]);
        $h = @stream_socket_client(($tls ? 'ssl://' : 'tcp://') . (strpos($addr, ':') !== false ? '[' . $addr . ']' : $addr)
            . ':' . (int)($s['SERVER_PORT'] ?? ($tls ? 443 : 80)), $errno, $error, 1.0, STREAM_CLIENT_CONNECT, $context);
        if ($h === false) {
            return false;
        }
        $line = 'POST ' . $path . " HTTP/1.1\r\nHost: " . $host . "\r\nUser-Agent: Tidesight\r\nContent-Length: 0\r\n"
            . ($tls ? "X-Forwarded-Proto: https\r\n" : '') . "Connection: close\r\n\r\n";
        $sent = @fwrite($h, $line) === strlen($line);
        // A web server in front may drop a request whose sender is gone before passing it on: stay a moment.
        stream_set_timeout($h, 0, 300000);
        $first = (string)@fgets($h, 64);
        fclose($h);
        return $sent && ($first === '' || strpos($first, ' 204') !== false);
    }
    // </alone>

    private static function changed(string $file): int
    {
        clearstatcache(true, $file);
        return (int)@filemtime($file);
    }

    /** Lets the visitor go, so that what follows costs them nothing. False: this server cannot (they wait). */
    public static function release(): bool
    {
        @ignore_user_abort(true);
        foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $f) {
            if (function_exists($f)) {
                $f();
                return true;
            }
        }
        return false;
    }

    public static function https(array $server): bool
    {
        return !empty($server['HTTPS']) && strtolower((string)$server['HTTPS']) !== 'off' || (string)($server['SERVER_PORT'] ?? '') === '443';
    }

    /** Header and path bytes as WSGI gives them: one character per byte. */
    private static function latin1(string $s): string
    {
        return preg_match('/[\x80-\xff]/', $s) ? mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1') : $s;
    }
}
