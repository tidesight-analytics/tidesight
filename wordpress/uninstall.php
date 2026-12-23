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
        if (is_file(ABSPATH . $name . '.php') && TidesightStore::own_door(ABSPATH . $name . '.php')) {
            wp_delete_file(ABSPATH . $name . '.php');
        }
        if (is_dir($up . '/' . $name) && TidesightStore::owner($up . '/' . $s['dir']) !== 'other') {
            $remove($up . '/' . $name);
        }
    }
    if ($s['erase']) {
        $dirs = array_filter([$up . '/' . $s['dir'], (string)$s['at']], function (string $dir): bool { // never those of the website this one is a copy of
            return in_array(TidesightStore::owner($dir), ['this', 'nobody'], true);
        });
        foreach (scandir($up) ?: [] as $f) { // left by an earlier installation: this website's database was replaced since
            if (TidesightStore::owner($up . '/' . $f) === 'this') {
                $dirs[] = $up . '/' . $f;
            }
        }
        foreach (array_unique($dirs) as $dir) {
            if (!preg_match('/^\.ht\.[0-9a-f]{32}$/D', basename($dir)) || !is_dir($dir)) {
                continue;
            }
            foreach (glob(ABSPATH . 'site-data-*.php') ?: [] as $file) {
                if (TidesightStore::own_door($file, basename($dir))) {
                    wp_delete_file($file);
                    $scripts = $up . '/' . basename($file, '.php');
                    is_dir($scripts) && $remove($scripts);
                }
            }
            $remove($dir);
        }
        delete_option('tidesight');
        delete_post_meta_by_key('_tidesight_counted'); // orders already counted: WooCommerce keeps them among the posts, or in tables of its own
        $orders = $wpdb->prefix . 'wc_orders_meta';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($orders)))) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WooCommerce may be gone already
            $wpdb->delete($orders, ['meta_key' => '_tidesight_counted']); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- once, when the plugin is deleted
        }
    }
    foreach (['tidesight_paths', 'tidesight_reported', 'tidesight_silent', 'tidesight_lock'] as $o) {
        delete_option($o);
    }
    foreach (['error', 'welcome', 'synced', 'private', 'trouble', 'door', 'policy'] as $t) {
        delete_transient('tidesight_' . $t);
    }
    delete_post_meta_by_key('_tidesight_views');
    wp_clear_scheduled_hook('tidesight_hourly');
    wp_clear_scheduled_hook('tidesight_online');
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
