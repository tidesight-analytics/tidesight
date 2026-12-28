<?php
/**
 * Tidesight's PHP edition: every request of the website's folder comes here (index.php, .htaccess).
 *
 * The tracker's requests (/collect, /chunk, /p.gif, /config.js) go to the PHP connector (server/php), which is quick
 * and loads nothing else; the dashboard, share pages and API go to the web app translated from Python (Engine.php).
 * There is nothing to set up: the first request makes the data folder with tidesight.toml in it, if PHP is recent enough for a
 * new installation (collector/requires.php: one that is there already goes on with an older PHP), and the jobs run by
 * themselves, right after a visitor's or the dashboard's request was answered. A cron job is optional.
 *
 * The data folder is data-<16 random digits>, in the website's folder: where the web server ignores .htaccess (nginx),
 * nobody can ask for a file of a folder whose name they cannot know.
 */

namespace Tidesight\App;

const JOBS_EVERY = 60;          // seconds between two runs of the jobs
const CONFIG_TEMPLATE = <<<'TOML'
# Tidesight's configuration. Everything is optional: people and properties are added in the dashboard.
# All the settings, with what they do: https://github.com/tidesight-analytics/tidesight/blob/main/docs/configuration.md

[server]
data_dir = "."                  # where the databases are, from this file's folder: never readable from the web
log_file = "tidesight.log"
min_free_disk_mb = 100
firewall = true                 # many hosts have one: what the website's pages send is made to pass

TOML;

final class Front
{
    /** @var string the folder of the website: index.php, tidesight/, data-…/ */
    private $home;
    /** @var string */
    private $config;
    /** @var string */
    private $data;
    /** @var string what comes before the path in this site's addresses: /stats, /index.php */
    private $before = '';
    /** @var string why the data cannot be found: everything stops, rather than begin anew */
    private $problem = '';

    public function __construct(string $home)
    {
        $this->home = rtrim(str_replace('\\', '/', $home), '/');
        $this->find();
    }

    /**
     * Where the configuration and the data are: the file TIDESIGHT_TOML names, else tidesight.toml beside index.php (data
     * moved elsewhere, or another edition's), else the one of data-…/, whose name is made up until there is one.
     */
    private function find(): void
    {
        $given = defined('TIDESIGHT_TOML') ? (string)constant('TIDESIGHT_TOML') : (string)($_SERVER['TIDESIGHT_TOML'] ?? '');
        $this->config = $given !== '' ? $given : $this->home . '/tidesight.toml';
        if ($given === '' && !is_file($this->config)) {
            $names = function_exists('scandir') ? @scandir($this->home) : false;
            if ($names === false) { // a new folder at each request, otherwise
                $this->problem = 'This website\'s PHP does not let Tidesight list the files of its own folder (scandir). Ask your host to allow it, or put a '
                    . 'tidesight.toml beside index.php: "Keep the data elsewhere", in Tidesight\'s instructions for PHP, says how.';
                $names = [];
            }
            $folders = array_values(preg_grep('/^data-[0-9a-f]{16}$/', $names));
            $ready = array_values(array_filter($folders, function (string $name): bool {
                return is_file($this->home . '/' . $name . '/tidesight.toml');
            }));
            if (count($ready) > 1) { // an earlier installation's was put back: the one people sign in to, else the one last written
                $rank = [];
                foreach ($ready as $name) {
                    $in = $this->home . '/' . $name . '/';
                    $rank[$name] = [is_file($in . 'users.json'), max((int)@filemtime($in . 'events.db'), (int)@filemtime($in . 'events.db-wal'), (int)@filemtime($in . 'tidesight.toml'))];
                }
                arsort($rank);
                $ready = array_keys($rank);
            }
            $this->data = $this->home . '/' . ($ready[0] ?? $folders[0] ?? 'data-' . bin2hex(random_bytes(8)));
            $this->config = $this->data . '/tidesight.toml';
        }
        // Where the data are, without reading the whole configuration: this runs for every hit.
        $named = preg_match('/^\s*data_dir\s*=\s*(?|"([^"]+)"|\'([^\']+)\')/m', (string)@file_get_contents($this->config), $m) === 1;
        $dir = $named ? $m[1] : ($given !== '' || is_file($this->config) ? 'data' : '.');
        if (preg_match('#^~(?=[/\\\\]|$)#', $dir)) { // the account's own folder
            $dir = rtrim((string)(getenv('HOME') ?: getenv('USERPROFILE')), '/\\') . substr($dir, 1);
        }
        $here = dirname($this->config);
        $this->data = preg_match('#^(/|[A-Za-z]:|\\\\)#', $dir) ? $dir : ($dir === '.' ? $here : $here . '/' . $dir);
        if ($named && !is_dir($this->data)) { // being moved, or mistyped: not a new, empty one
            $this->problem = 'The folder that tidesight.toml names for the data (data_dir) is not there. Correct its name, or put the folder in place (an empty one, for a new installation).';
        }
    }

    public function handle(): void
    {
        require_once __DIR__ . '/Engine.php';
        list($path, $query, $this->before) = $this->route();
        if (Engine::collects($path)) {
            $json = $this->resolved();
            if ($json !== null) {
                $this->collect($json, $path, $query);
                return;
            }
        }
        if ($this->problem !== '') {
            $this->stop('Tidesight cannot find its data', $this->problem);
            return;
        }
        $missing = Engine::missing();
        if ($missing) {
            $this->stop('Tidesight cannot run here yet', 'This website\'s PHP lacks ' . implode(', ', $missing)
                . '. Hosts let you choose the PHP version and its extensions in their control panel.');
            return;
        }
        if (\Tidesight\php_refused() !== '' && !is_file($this->data . '/users.json') && !is_file($this->data . '/events.db')) {
            $this->stop('Tidesight cannot be installed here yet', \Tidesight\php_refused());
            return;
        }
        if ($path === '/jobs') {
            Engine::worker($this->data, 'jobs', JOBS_EVERY, [$this, 'work']);
            return;
        }
        if ($path === '/' && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            header('Location: dashboard/', true, 302);
            return;
        }
        try {
            Engine::load(__DIR__);
            Engine::run(function () use ($path, $query) {
                $this->prepare();
                $this->app($path, $query, ['SCRIPT_NAME' => $this->before] + $_SERVER);
            });
        } catch (\Throwable $e) {
            error_log('Tidesight: ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            if (!headers_sent()) {
                $this->stop('Tidesight could not answer', $e instanceof SetupError ? $e->getMessage() : trim('The reason is in the PHP error log. ' . \Tidesight\php_suspect()));
            }
            return;
        }
        $this->jobs(false);
    }

    /** The path inside this folder, the query, and what comes before the path: from a rewritten address, index.php/path, or index.php?r=path. */
    private function route(): array
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $path = rawurldecode((string)preg_replace('#^[a-z][a-z0-9+.-]*://[^/]*|\?.*$#is', '', $uri));
        $query = (string)($_SERVER['QUERY_STRING'] ?? '');
        $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
        if (PHP_SAPI === 'cli-server' && substr($script, -10) !== '/index.php') {
            $script = '/index.php'; // php -S 127.0.0.1:8080 index.php: it gives the name of what was asked for
        }
        $base = rtrim(str_replace('\\', '/', dirname($script)), '/'); // Windows says \ for the top
        $before = $base;
        if (strncmp($path, $script, strlen($script)) === 0) {
            $path = (string)substr($path, strlen($script));
            $before = $script;
        } elseif ($base !== '' && strncmp($path, $base . '/', strlen($base) + 1) === 0) {
            $path = (string)substr($path, strlen($base));
        }
        if (($path === '' || $path === '/') && strncmp($query, 'r=', 2) === 0) {
            $parts = explode('&', $query, 2);
            $path = '/' . ltrim(rawurldecode(substr($parts[0], 2)), '/');
            $query = $parts[1] ?? '';
        }
        return [$path === '' ? '/' : $path, $query, $before];
    }

    /** The resolved configuration the connector reads. */
    private function json(): string
    {
        return Engine::json($this->config, $this->data);
    }

    private function resolved(): ?string
    {
        $json = $this->json();
        $made = @filemtime($json);
        return $made !== false && $made >= (int)@filemtime($this->config) && !$this->exposed() ? $json : null;
    }

    private function exposed(): bool
    {
        $state = @file_get_contents($this->data . '/web-check.json');
        return is_string($state) && strpos($state, '"exposed": true') !== false;
    }

    private function collect(string $json, string $path, string $query): void
    {
        Engine::collect($json, $path, $query, $_SERVER);
        if ($path === '/collect') {
            $this->jobs(true);
        }
    }

    /** The first request makes the configuration and the data folder, which stays out of the web's reach. */
    private function prepare(): void
    {
        if (!is_file($this->config)) {
            $lock = @fopen(__FILE__, 'r'); // browsers ask for several things at once: one of the requests makes the folder
            if ($lock) {
                flock($lock, LOCK_EX);
            }
            $this->find();
            if (!is_file($this->config)) {
                $this->make();
            }
            if ($lock) {
                fclose($lock);
            }
        }
        if ($this->resolved() === null && !$this->exposed()) {
            Engine::resolve($this->config, $this->json());
        }
    }

    private function make(): void
    {
        $data = $this->data;
        if (!is_dir($data) && !@mkdir($data, 0700)) {
            throw new SetupError('Tidesight cannot write in its folder (' . $this->home . '): give PHP the right to write there, then reload this page.');
        }
        foreach (['.htaccess' => "Require all denied\n", 'index.php' => "<?php\n"] as $name => $text) {
            if (!is_file($data . '/' . $name)) {
                file_put_contents($data . '/' . $name, $text);
            }
        }
        $text = dirname($this->config) === $data ? CONFIG_TEMPLATE
            : str_replace(['"."  ', '"tidesight.log"'], ['"data"', '"data/tidesight.log"'], CONFIG_TEMPLATE); // TIDESIGHT_TOML
        if (Engine::network($data)) {
            $text .= "journal_mode = \"delete\"         # a disk shared over a network\n";
        }
        $new = $this->config . '.new'; // whole or not at all: what finds it takes it for the configuration
        if (@file_put_contents($new, $text) !== strlen($text) || !chmod($new, 0600) || !@rename($new, $this->config)) {
            throw new SetupError('Tidesight cannot write in ' . ($data === dirname($this->config) ? 'its folder (' . $this->home . ')' : dirname($this->config)) . ': give PHP the right to write there, then reload this page.');
        }
    }

    private function app(string $path, string $query, array $server): void
    {
        $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $answer = Engine::ask(Engine::app($this->config), $method, $path, $query, $server, null);
        if ($path === '/dashboard/api/setup' && $answer[0] === 200) {
            $this->address();               // whoever has the setup code came by the right address: remember it
        }
        Engine::send($answer);
        if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) && $answer[0] < 400) {
            Engine::resolve($this->config, $this->json());     // a property changed: the tracker hears of it
        }
    }

    /** [server] public_url, for the tracking code and the outside check of the data folder, unless it is set. */
    private function address(): void
    {
        $toml = (string)file_get_contents($this->config);
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        if (preg_match('/^\s*public_url\s*=/m', $toml) || !preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/', $host)) {
            return;
        }
        $base = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
        $url = (Engine::https($_SERVER) || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https' ? 'https' : 'http') . '://' . $host . $base . '/';
        file_put_contents($this->config, preg_replace('/^\[server\]\n/m', "[server]\npublic_url = \"" . $url . "\"\n", $toml, 1));
    }

    /** What a cron job would do, once a minute, while nobody waits. */
    private function jobs(bool $patient): void
    {
        if (is_file($this->config)) {
            Engine::later($this->data, 'jobs', JOBS_EVERY, function (): bool {
                return Engine::knock($this->before . '/jobs', $_SERVER);
            }, $patient, [$this, 'work']);
        }
    }

    public function work(float $seconds): void
    {
        try {
            Engine::load(__DIR__);
            Engine::run(function () use ($seconds) {
                Engine::work($this->config, $seconds, $this->json());
            });
        } catch (\Throwable $e) {
            error_log('Tidesight jobs: ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
        }
    }

    private function stop(string $title, string $text): void
    {
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        $e = function ($s) {
            return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        };
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>', $e($title),
            '</title><style>body{font:16px/1.6 system-ui,sans-serif;max-width:34rem;margin:15vh auto;padding:0 1.5rem;color:#1b2733}h1{font-size:1.35rem}</style><h1>',
            $e($title), '</h1><p>', $e($text), '</p></html>';
    }
}

final class SetupError extends \RuntimeException
{
}
