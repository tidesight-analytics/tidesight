<?php
/** Runs when the plugin is deleted. The statistics go only where the settings say so: otherwise a reinstalled Tidesight finds them again. */

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/includes/Store.php';
use Tidesight\WP\Store as TidesightStore;

$tidesight_clean = function () {
    global $wpdb;
    TidesightStore::forget();
    $s = TidesightStore::all();
    TidesightStore::tidy(); // what version 1.4.1 wrote elsewhere
    if ($s['erase']) {
        foreach (array_unique(array_merge([(string)$s['at']], TidesightStore::folders())) as $dir) {
            // This website's, wherever its database was then; and one that names no website any more, if it is the one it used. Never those
            // of the website this one is a copy of.
            $whose = preg_match('/^\.ht\.[0-9a-f]{32}$/D', basename($dir)) ? TidesightStore::owner($dir) : '';
            if ($whose === 'this' || $whose === 'nobody' && basename($dir) === $s['dir']) {
                TidesightStore::tidy(basename($dir));
                TidesightStore::remove($dir);
            }
        }
        if (is_dir(TidesightStore::folder()) && !array_diff(scandir(TidesightStore::folder()) ?: [], ['.', '..', 'index.php'])) {
            TidesightStore::remove(TidesightStore::folder());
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
    foreach (['error', 'welcome', 'synced', 'private', 'trouble', 'move', 'door', 'policy'] as $t) {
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
