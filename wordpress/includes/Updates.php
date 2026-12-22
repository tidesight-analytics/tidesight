<?php
/**
 * New versions for copies installed from Tidesight's releases on GitHub: WordPress's own Updates page offers them, as it does
 * for every plugin, and its automatic updates apply. This file is not in the copy for wordpress.org.
 */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

final class Updates
{
    const LATEST = 'https://api.github.com/repos/tidesight-analytics/tidesight/releases/latest';

    public static function start(): void
    {
        add_filter('update_plugins_github.com', [self::class, 'look'], 10, 3);
        add_filter('plugins_api', [self::class, 'details'], 10, 3);
    }

    private static function latest(): ?array
    {
        $r = wp_remote_get(self::LATEST, ['timeout' => 10, 'headers' => ['Accept' => 'application/vnd.github+json'], 'user-agent' => 'Tidesight']);
        $d = is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200 ? null : json_decode(wp_remote_retrieve_body($r), true);
        foreach ((array)($d['assets'] ?? []) as $a) {
            if (($a['name'] ?? '') === 'tidesight-wordpress.zip') {
                return ['version' => ltrim((string)$d['tag_name'], 'v'), 'package' => (string)$a['browser_download_url'], 'url' => (string)$d['html_url'], 'notes' => (string)($d['body'] ?? ''), 'date' => (string)($d['published_at'] ?? '')];
            }
        }
        return null;
    }

    /** WordPress asks twice a day, with the "Update URI" of the plugin's header. */
    public static function look($update, array $plugin, string $file)
    {
        if ($file !== plugin_basename(TIDESIGHT_FILE)) {
            return $update;
        }
        $l = self::latest();
        return $l ? ['id' => $plugin['UpdateURI'], 'slug' => 'tidesight', 'version' => $l['version'], 'url' => $l['url'], 'package' => $l['package'], 'requires_php' => '7.4', 'icons' => ['svg' => plugins_url('dashboard/favicon.svg', TIDESIGHT_FILE)]] : $update;
    }

    /** "View details" of an update. */
    public static function details($result, string $action, $args)
    {
        if ($action !== 'plugin_information' || ($args->slug ?? '') !== 'tidesight' || !($l = self::latest())) {
            return $result;
        }
        return (object)['name' => 'Tidesight Analytics', 'slug' => 'tidesight', 'version' => $l['version'], 'author' => 'Erwin Mayer', 'homepage' => 'https://github.com/tidesight-analytics/tidesight', 'requires' => '6.0', 'requires_php' => '7.4',
            'last_updated' => $l['date'], 'download_link' => $l['package'], 'sections' => ['changelog' => wpautop(make_clickable(esc_html($l['notes'])))]];
    }
}
