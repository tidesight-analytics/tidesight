<?php
/** Tidesight itself, called from WordPress: its API, and its jobs. */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

use Tidesight\App\Engine;

final class Stats
{
    /** @var WebApp|null */
    private static $app = null;
    /** @var string */
    private static $of = '';

    public static function engine(): void
    {
        require_once dirname(TIDESIGHT_FILE) . '/Engine.php';
    }

    /** What this host's PHP lacks, in words. Empty: nothing. */
    public static function missing(): array
    {
        self::engine();
        return Engine::missing();
    }

    public static function ready(): bool
    {
        return Store::get('site') !== '' && is_file(Store::config()) && !self::missing();
    }

    /** Calls $work with Tidesight loaded. What goes wrong is logged, shown in Site Health, and answered with null. */
    public static function run(callable $work)
    {
        self::engine();
        try {
            Engine::load(dirname(TIDESIGHT_FILE));
            if (is_multisite()) {
                \TsPy\std('urllib.request');
                \TsPy\urllib\request\_G::$transport = [self::class, 'send'];
            }
            return Engine::run($work);
        } catch (\Throwable $e) {
            $text = get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
            error_log('Tidesight: ' . $text);
            set_transient('tidesight_error', ['at' => time(), 'text' => $text], WEEK_IN_SECONDS);
            return null;
        }
    }

    /**
     * Whether a site of a network may call this address. Those who run one site do not reach into the server's own network: what
     * WordPress refuses is refused, unless an administrator of the network imported from there.
     */
    public static function allowed(string $url): bool
    {
        return in_array(strtolower((string)wp_parse_url($url, PHP_URL_HOST)), (array)Store::get('trusted'), true) || (bool)wp_http_validate_url($url);
    }

    /** In a network, every request Tidesight sends, to where it is redirected too. */
    public static function send(string $method, string $url, array $headers, $body, $timeout, $sink)
    {
        return self::allowed($url) ? \TsPy\urllib\request\send($method, $url, $headers, $body, $timeout, $sink) : 'this address cannot be used here';
    }

    /**
     * One request to Tidesight's API for $user: [status, headers, body as an iterable of strings], or null. To call inside
     * run(), as long as the body is being read.
     */
    public static function request(string $method, string $endpoint, string $query, ?string $body, string $user, bool $admin): array
    {
        $config = Store::config();
        if (self::$app === null || self::$of !== $config) {
            Engine::modules(['tidesight.wsgi']);
            self::$app = Engine::app($config, WebApp::class);
            self::$of = $config;
        }
        if ($endpoint === 'history') {
            Import::offer();
        }
        self::$app->who = $user;
        self::$app->manages = $admin;
        $server = ['HTTP_X_TIDESIGHT' => '1', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'), 'SERVER_NAME' => 'wordpress', 'SERVER_PORT' => is_ssl() ? '443' : '80',
            'HTTP_HOST' => (string)wp_parse_url(home_url(), PHP_URL_HOST), 'HTTPS' => is_ssl() ? 'on' : ''];
        $answer = Engine::ask(self::$app, $method, '/dashboard/api/' . $endpoint, $query, $server, $body);
        if ($method !== 'GET' && $answer[0] < 400) {
            Engine::resolve($config, Engine::json($config)); // a property changed: the tracker hears of it
        }
        return $answer;
    }

    /** The API for the plugin itself: the decoded answer, or null (also when it refuses: self::$refused says why). */
    public static function ask(string $method, string $endpoint, array $params = [], ?array $body = null): ?array
    {
        self::$refused = '';
        return self::run(function () use ($method, $endpoint, $params, $body) {
            $query = [];
            foreach ($params as $k => $v) {
                $query[] = rawurlencode($k) . '=' . rawurlencode(is_array($v) ? (string)wp_json_encode($v) : (string)$v);
            }
            list($status, , $chunks) = self::request($method, $endpoint, implode('&', $query), $body === null ? '' : (string)wp_json_encode($body), 'WordPress', true);
            $text = '';
            foreach ($chunks as $c) {
                $text .= $c;
            }
            $data = json_decode($text, true);
            if ($status >= 400) {
                self::$refused = is_array($data) && isset($data['error']) ? (string)$data['error'] : 'HTTP ' . $status;
                return null;
            }
            return is_array($data) ? $data : null;
        });
    }

    /** @var string */
    public static $refused = '';

    /** A question about this website's property, for the last $days days. */
    public static function about(string $endpoint, int $days = 30, array $params = []): ?array
    {
        $today = current_datetime();
        return self::ask('GET', $endpoint, $params + ['site' => Store::get('site'), 'to' => $today->format('Y-m-d'),
            'from' => $today->modify('-' . max(0, $days - 1) . ' days')->format('Y-m-d')]);
    }

    /** What the jobs do, for about $seconds, if it is time; once the answer has gone where PHP can do that. */
    public static function work(float $seconds = 0): ?array
    {
        self::engine();
        if ($seconds <= 0) {
            $door = Setup::api(true);
            Engine::later(Store::data(), 'jobs', 60, $door . 'jobs', false, function (float $s) {
                self::work($s);
            });
            return null;
        }
        return self::run(function () use ($seconds) {
            Import::offer();
            return Engine::work(Store::config(), $seconds, Engine::json(Store::config()));
        });
    }

    /**
     * What the dashboard's page may load (wsgi.content_security_policy()): recordings and page snapshots are sent by visitors,
     * and must not make an administrator's browser call another server. Kept until the properties change.
     */
    public static function policy(): string
    {
        self::engine();
        $made = @filemtime(Engine::json(Store::config())) . '-' . Store::version();
        $kept = get_transient('tidesight_policy');
        if (!is_array($kept) || $kept[0] !== $made) {
            $text = self::run(function () {
                Engine::modules(['tidesight.wsgi']);
                return (string)\Tidesight\wsgi\content_security_policy(Engine::config(Store::config()));
            });
            $kept = [$made, $text === null ? "default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; object-src 'none'" : (string)preg_replace('/;\s*frame-ancestors[^;]*/', '', $text)];
            set_transient('tidesight_policy', $kept, WEEK_IN_SECONDS);
        }
        return $kept[1];
    }

    /** When the jobs last ran (a time), or 0. */
    public static function worked(): int
    {
        return (int)@filemtime(Store::data() . '/.jobs-last');
    }
}
