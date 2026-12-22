<?php
/**
 * Tidesight's PHP edition: every request of the website's folder comes here (index.php, .htaccess).
 *
 * The tracker's requests (/collect, /chunk, /p.gif, /config.js) go to the PHP connector (server/php), which is quick
 * and loads nothing else; the dashboard, share pages and API go to the web app translated from Python (Engine.php).
 * There is nothing to set up: the first request writes tidesight.toml and the data folder, and the jobs run by
 * themselves, right after a visitor's or the dashboard's request was answered. A cron job is optional.
 */

namespace Tidesight\App;

const JOBS_EVERY = 60;          // seconds between two runs of the jobs
const CONFIG_TEMPLATE = <<<'TOML'
# Tidesight's configuration. Everything is optional: people and properties are added in the dashboard.
# All the settings, with what they do: https://github.com/tidesight-analytics/tidesight/blob/main/docs/configuration.md

[server]
data_dir = "data"               # where the databases are: this folder must never be readable from the web
static_dir = "tidesight/tracker/build"
dashboard_dir = "tidesight/dashboard"
log_file = "data/tidesight.log"
min_free_disk_mb = 100

[enrich]
geo_dir = "data/geo"

TOML;

final class Front
{
    /** @var string the folder of the website: index.php, tidesight.toml, data/ */
    private $home;
    /** @var string */
    private $config;
    /** @var string */
    private $data;
    /** @var string what comes before the path in this site's addresses: /stats, /index.php */
    private $before = '';

    public function __construct(string $home)
    {
        $this->home = rtrim(str_replace('\\', '/', $home), '/');
        $given = defined('TIDESIGHT_TOML') ? (string)constant('TIDESIGHT_TOML') : (string)($_SERVER['TIDESIGHT_TOML'] ?? '');
        $this->config = $given !== '' ? $given : $this->home . '/tidesight.toml';
        // Where the data are, without reading the whole configuration: this runs for every hit.
        $dir = preg_match('/^\s*data_dir\s*=\s*"([^"]+)"/m', (string)@file_get_contents($this->config), $m) ? $m[1] : 'data';
        $this->data = preg_match('#^(/|[A-Za-z]:|\\\\)#', $dir) ? $dir : dirname($this->config) . '/' . $dir;
    }

    public function handle(): void
    {
        require_once __DIR__ . '/Engine.php';
        list($path, $query, $this->before) = $this->route();
        if (in_array($path, ['/collect', '/chunk', '/p.gif', '/config.js', '/config.json'], true) || strncmp($path, '/ts', 3) === 0) {
            $json = $this->resolved();
            if ($json !== null) {
                $this->collect($json, $path, $query);
                return;
            }
        }
        $missing = Engine::missing();
        if ($missing) {
            $this->stop('Tidesight cannot run here yet', 'This website\'s PHP lacks ' . implode(', ', $missing)
                . '. Hosts let you choose the PHP version and its extensions in their control panel.');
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
                $this->stop('Tidesight could not answer', $e instanceof SetupError ? $e->getMessage() : 'The reason is in the PHP error log.');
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
        $base = rtrim(dirname($script), '/');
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

    /** The resolved configuration the connector reads. Its name changes with the folder: a moved site makes its own. */
    private function json(): string
    {
        return $this->data . '/tidesight-' . substr(md5($this->config), 0, 8) . '.json';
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
        define('TIDESIGHT_CONFIG', $json);
        $_SERVER['PATH_INFO'] = $path;
        $_SERVER['QUERY_STRING'] = $query;
        require_once __DIR__ . '/collector/tidesight.php';
        \Tidesight\run(__DIR__);
        if ($path === '/collect') {
            $this->jobs(true);
        }
    }

    /** The first request makes the configuration and the data folder, which stays out of the web's reach. */
    private function prepare(): void
    {
        $data = $this->data;
        if (!is_file($this->config)) {
            if (!is_dir($data) && !@mkdir($data, 0700)) {
                throw new SetupError('Tidesight cannot write in its folder (' . $this->home . '): give PHP the right to write there, then reload this page.');
            }
            foreach (['.htaccess' => "Require all denied\n", 'index.php' => "<?php\n"] as $name => $text) {
                if (!is_file($data . '/' . $name)) {
                    file_put_contents($data . '/' . $name, $text);
                }
            }
            if (@file_put_contents($this->config, CONFIG_TEMPLATE) === false) {
                throw new SetupError('Tidesight cannot write ' . $this->config . ': give PHP the right to write there, then reload this page.');
            }
            chmod($this->config, 0600);
        }
        if ($this->resolved() === null && !$this->exposed()) {
            Engine::resolve($this->config, $this->json());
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
            Engine::later($this->data, 'jobs', JOBS_EVERY, $this->before . '/jobs', $patient, [$this, 'work']);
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
