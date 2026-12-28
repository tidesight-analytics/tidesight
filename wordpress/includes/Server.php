<?php
/** What the web server says of the request ($_SERVER). Whatever needs it takes it from here, checked. It works without WordPress too (receive.php). */

namespace Tidesight\WP;

defined('TIDESIGHT_DOOR') || defined('ABSPATH') || exit;

final class Server
{
    /** Besides the request's headers: what the collector works with, and what it notes of a visit. */
    const NAMES = ['REQUEST_METHOD', 'REQUEST_URI', 'QUERY_STRING', 'CONTENT_TYPE', 'CONTENT_LENGTH', 'REMOTE_ADDR', 'REMOTE_PORT', 'SERVER_ADDR', 'LOCAL_ADDR',
        'SERVER_NAME', 'SERVER_PORT', 'SERVER_PROTOCOL', 'SERVER_SOFTWARE', 'REQUEST_SCHEME', 'HTTPS', 'SSL_PROTOCOL', 'SSL_CIPHER', 'HTTP2', 'H2PUSH'];

    /** NAMES and the headers that are there. */
    public static function all(): array
    {
        $all = [];
        foreach (array_keys($_SERVER) as $name) {
            if (in_array($name, self::NAMES, true) || preg_match('/^HTTP_[A-Z0-9_]+$/D', (string)$name)) {
                $all[$name] = self::get($name);
            }
        }
        if (isset($_SERVER['PHP_AUTH_USER']) && !isset($all['HTTP_AUTHORIZATION'])) { // that there was one is noted, never what it was
            $all['HTTP_AUTHORIZATION'] = '-';
        }
        return $all;
    }

    /**
     * One of them, checked for what it is; '' when it is missing or wrong. sanitize_text_field() is not for addresses and headers: it
     * takes the %20 out of them, and the statistics would show pages that do not exist. They are only looked at, or stored with
     * prepared statements, and the dashboard shows them as text.
     */
    public static function get(string $name): string
    {
        $v = $_SERVER[$name] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- right below
        $v = is_scalar($v) ? (string)$v : '';
        $v = function_exists('did_action') && did_action('plugins_loaded') ? wp_unslash($v) : $v; // WordPress adds the slashes after that
        switch ($name) {
            case 'REQUEST_METHOD':
                return preg_replace('/[^A-Z]/', '', strtoupper($v)) ?: 'GET';
            case 'REMOTE_ADDR':
            case 'SERVER_ADDR':
            case 'LOCAL_ADDR':
                return (string)filter_var(preg_replace('/^(\d+\.\d+\.\d+\.\d+):\d+$/D', '$1', $v), FILTER_VALIDATE_IP); // some proxies add the port
            case 'REMOTE_PORT':
            case 'SERVER_PORT':
            case 'CONTENT_LENGTH':
                return $v === '' ? '' : (string)abs((int)$v);
            case 'HTTPS':
            case 'REQUEST_SCHEME':
                return (string)preg_replace('/[^a-z0-9]/', '', strtolower($v));
            case 'REQUEST_URI':
            case 'QUERY_STRING':
            case 'HTTP_REFERER':
            case 'HTTP_ORIGIN':
                return (string)preg_replace('/[\x00-\x20\x7F"<>]/', '', $v); // browsers send none of these in an address
            default:
                return trim((string)preg_replace('/[\x00-\x1F\x7F]/', '', $v));
        }
    }
}
