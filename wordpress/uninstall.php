<?php
/** Runs when the plugin is deleted. The statistics go only where the settings say so: otherwise a reinstalled Tidesight finds them again. */

defined('WP_UNINSTALL_PLUGIN') || exit;

$tidesight_clean = function () {
    global $wpdb;
    $s = get_option('tidesight');
    $name = is_array($s) ? (string)($s['name'] ?? '') : '';
    $up = (string)wp_upload_dir(null, false)['basedir'];
    $up = strpos($up, '://') === false ? $up : WP_CONTENT_DIR . '/uploads';
    $remove = function (string $dir) use (&$remove) {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $f) {
            $path = $dir . '/' . $f;
            is_dir($path) && !is_link($path) ? $remove($path) : wp_delete_file($path);
        }
        @rmdir($dir);
    };
    if (preg_match('/^site-data-[0-9a-f]+$/', $name)) {
        if (is_file(ABSPATH . $name . '.php')) {
            wp_delete_file(ABSPATH . $name . '.php');
        }
        if (is_dir($up . '/' . $name)) {
            $remove($up . '/' . $name);
        }
    }
    if (!empty($s['erase'])) {
        foreach ([$up . '/' . ($s['dir'] ?? ''), (string)($s['at'] ?? '')] as $dir) {
            if (preg_match('/^\.ht\.[0-9a-f]{32}$/', basename($dir)) && is_dir($dir)) {
                $remove($dir);
            }
        }
        delete_option('tidesight');
    }
    foreach (['tidesight_paths', 'tidesight_reported', 'tidesight_silent', 'tidesight_lock'] as $o) {
        delete_option($o);
    }
    foreach (['error', 'welcome', 'synced', 'private', 'trouble'] as $t) {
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
