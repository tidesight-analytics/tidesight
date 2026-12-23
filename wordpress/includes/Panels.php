<?php
/** Statistics where people already are: WordPress's dashboard, the toolbar on the website, next to a post's editor. */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

final class Panels
{
    public static function start(): void
    {
        add_action('wp_dashboard_setup', [self::class, 'widget']);
        add_action('add_meta_boxes', [self::class, 'box'], 10, 2);
        add_action('admin_enqueue_scripts', function (string $hook) {
            if (($hook === 'index.php' && Store::get('widget') || in_array($hook, ['post.php', 'post-new.php'], true) && Store::get('box')) && self::may()) {
                self::assets();
            }
        });
        add_action('enqueue_block_editor_assets', function () {
            if (Store::get('box') && self::may() && ($GLOBALS['pagenow'] ?? '') !== 'widgets.php') {
                self::assets();
                wp_enqueue_script('tidesight-editor', plugins_url('assets/editor.js', TIDESIGHT_FILE), ['tidesight-panels', 'wp-plugins', 'wp-element', 'wp-data', 'wp-editor'], Store::version(), true);
            }
        });
    }

    private static function may(): bool
    {
        return current_user_can('tidesight_view') && Store::get('site') !== '';
    }

    /** assets/panels.js fills every element with data-tidesight, once the page is there. */
    public static function assets(): void
    {
        if (wp_script_is('tidesight-panels')) {
            return;
        }
        wp_enqueue_style('tidesight-panels', plugins_url('assets/panels.css', TIDESIGHT_FILE), [], Store::version());
        wp_enqueue_script('tidesight-api', plugins_url('assets/api.js', TIDESIGHT_FILE), [], Store::version(), true);
        wp_enqueue_script('tidesight-panels', plugins_url('assets/panels.js', TIDESIGHT_FILE), ['tidesight-api'], Store::version(), true);
        wp_add_inline_script('tidesight-panels', 'window.tidesightAccess=' . wp_json_encode(Page::access() + [
            'titles' => (object)(($GLOBALS['pagenow'] ?? '') === 'index.php' && is_admin() ? Posts::titles() : []), 'today' => current_datetime()->format('Y-m-d'), 'locale' => str_replace('_', '-', get_user_locale()),
            'text' => [
                'visitors' => __('Visitors', 'tidesight'), 'views' => __('Views', 'tidesight'), 'time' => __('Time per visit', 'tidesight'), 'pages' => __('Pages', 'tidesight'),
                'sources' => __('Sources', 'tidesight'), 'now' => __('here now', 'tidesight'), 'today' => __('Visitors today', 'tidesight'), 'yesterday' => __('Yesterday', 'tidesight'), 'direct' => __('Direct', 'tidesight'), 'all' => __('All statistics', 'tidesight'), 'days' => __('Last 30 days', 'tidesight'),
                'before' => __('than the 30 days before', 'tidesight'), 'none' => __('No visits yet.', 'tidesight'), 'viewsOf' => [__('view in 30 days', 'tidesight'), __('views in 30 days', 'tidesight')], 'title' => __('Statistics', 'tidesight'),
                'reading' => __('Time on the page', 'tidesight'), 'scroll' => __('Read down to', 'tidesight'), 'page' => __('This page\'s statistics', 'tidesight'), 'failed' => __('The statistics did not answer.', 'tidesight'),
                'expired' => __('You are signed out of WordPress.', 'tidesight'),
            ],
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ';', 'before');
    }

    public static function widget(): void
    {
        if (Store::get('widget') && self::may()) {
            wp_add_dashboard_widget('tidesight', __('Statistics', 'tidesight'), function () {
                echo '<div data-tidesight="summary"></div>';
            }, null, null, 'normal', 'high');
        }
    }

    /** For the classic editor. In the block editor, a box of this kind would turn off editing with others at the same time. */
    public static function box(string $type, $post): void
    {
        if (Store::get('box') && self::may() && $post instanceof \WP_Post && $post->post_status === 'publish' && is_post_type_viewable($type)) {
            add_meta_box('tidesight', __('Statistics', 'tidesight'), function (\WP_Post $post) {
                echo '<div data-tidesight="page" data-path="', esc_attr(Posts::path($post)), '"></div>';
            }, $type, 'side', 'low', ['__back_compat_meta_box' => true]);
        }
    }

    public static function bar(\WP_Admin_Bar $bar): void
    {
        if (is_admin() || !Store::get('bar') || !self::may() || is_404() || is_search() || is_customize_preview() || is_preview()) {
            return;
        }
        self::assets();
        $path = (string)wp_parse_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '/')), PHP_URL_PATH);
        $bar->add_node(['id' => 'tidesight', 'title' => '<span class="ab-icon" aria-hidden="true"></span><span class="ab-label" id="tidesight-bar">' . esc_html__('Statistics', 'tidesight') . '</span>',
            'href' => Page::url()]);
        $bar->add_node(['id' => 'tidesight-page', 'parent' => 'tidesight', 'title' => '<span data-tidesight="page" data-path="' . esc_attr($path) . '" data-bar="tidesight-bar"></span>',
            'meta' => ['class' => 'tidesight-pane']]);
    }
}
