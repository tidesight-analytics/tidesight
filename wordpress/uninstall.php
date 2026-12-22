<?php
/** Runs when the plugin is deleted. The statistics go only where the settings say so: otherwise a reinstalled Tidesight finds them again. */

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/includes/Store.php';
use Tidesight\WP\Store as TidesightStore;

$tidesight_clean = function () {
    global $wpdb;
    TidesightStore::forget();
    $s = TidesightStore::all();
    $name = $s['name'];
    $up = TidesightStore::uploads();
    $remove = function (string $dir) use (&$remove) {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $f) {
            $path = $dir . '/' . $f;
            is_dir($path) && !is_link($path) ? $remove($path) : wp_delete_file($path);
        }
        @rmdir($dir);
    };
    if ($name !== '' && $s['dir'] !== '') {
        if (is_file(ABSPATH . $name . '.php') && strpos((string)file_get_contents(ABSPATH . $name . '.php'), $s['dir']) !== false) {
            wp_delete_file(ABSPATH . $name . '.php');
        }
        if (is_dir($up . '/' . $name) && TidesightStore::owner($up . '/' . $s['dir']) !== 'other') {
            $remove($up . '/' . $name);
        }
    }
    if ($s['erase']) {
        foreach ([$up . '/' . $s['dir'], (string)$s['at']] as $dir) { // never those of the website this one is a copy of
            if (preg_match('/^\.ht\.[0-9a-f]{32}$/D', basename($dir)) && is_dir($dir) && in_array(TidesightStore::owner($dir), ['this', 'nobody'], true)) {
                $remove($dir);
            }
        }
        delete_option('tidesight');
    }
    foreach (['tidesight_paths', 'tidesight_reported', 'tidesight_silent', 'tidesight_lock'] as $o) {
        delete_option($o);
    }
    foreach (['error', 'welcome', 'synced', 'private', 'trouble', 'door', 'policy'] as $t) {
        delete_transient('tidesight_' . $t);
    }
    $wpdb->delete($wpdb->postmeta, ['meta_key' => '_tidesight_views']); // phpcs:ignore WordPress.DB
    wp_clear_scheduled_hook('tidesight_hourly');
    wp_clear_scheduled_hook('tidesight_import');
    wp_clear_scheduled_hook('tidesight_prepare');
};

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $tidesight_blog) {
        switch_to_blog($tidesight_blog);
        $tidesight_clean();
        restore_current_blog();
    }
} else {
    $tidesight_clean();
}
