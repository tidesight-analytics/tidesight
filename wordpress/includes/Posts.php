<?php
/** Views per post: a sortable column in the lists, a counter and a list of popular posts for the website. */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

final class Posts
{
    const META = '_tidesight_views'; // pageviews in the last 30 days, brought up to date by sync()

    public static function start(): void
    {
        add_action('admin_init', function () {
            if (!Store::get('column') || !current_user_can('tidesight_view')) {
                return;
            }
            foreach (get_post_types(['public' => true]) as $type) {
                if ($type !== 'attachment') {
                    add_filter("manage_{$type}_posts_columns", [self::class, 'column']);
                    add_action("manage_{$type}_posts_custom_column", [self::class, 'cell'], 10, 2);
                    add_filter("manage_edit-{$type}_sortable_columns", function (array $c): array {
                        return $c + ['tidesight' => ['tidesight', true]];
                    });
                }
            }
            add_action('pre_get_posts', [self::class, 'sort']);
            add_action('load-edit.php', function () {
                self::sync(2);
            });
        });
    }

    public static function path(\WP_Post $post): string
    {
        return (string)(wp_parse_url((string)get_permalink($post), PHP_URL_PATH) ?: '/');
    }

    /** The titles of the most read posts, by their paths: people know their pages by these. */
    public static function titles(int $count = 60): array
    {
        $titles = [];
        foreach (get_posts(['post_type' => array_values(get_post_types(['public' => true])), 'numberposts' => $count, 'meta_key' => self::META, 'orderby' => 'meta_value_num', 'order' => 'DESC']) as $p) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- by the number that the Views column shows, for one page of wp-admin
            $title = trim(html_entity_decode(wp_strip_all_tags(get_the_title($p)), ENT_QUOTES, 'UTF-8'));
            if ($title !== '') {
                $titles[rawurldecode(self::path($p))] = $title;
            }
        }
        $titles[(string)(wp_parse_url(home_url('/'), PHP_URL_PATH) ?: '/')] = __('Home page', 'tidesight');
        return $titles;
    }

    public static function column(array $columns): array
    {
        $new = [];
        foreach ($columns as $k => $v) {
            if ($k === 'date') {
                $new['tidesight'] = esc_html__('Views (30 days)', 'tidesight');
            }
            $new[$k] = $v;
        }
        return $new + ['tidesight' => esc_html__('Views (30 days)', 'tidesight')];
    }

    public static function cell(string $column, int $id): void
    {
        if ($column !== 'tidesight') {
            return;
        }
        $post = get_post($id);
        if (!$post || $post->post_status !== 'publish') {
            echo '—';
            return;
        }
        $filters = wp_json_encode([['dim' => 'page', 'op' => 'is', 'values' => [self::path($post)]]], JSON_UNESCAPED_SLASHES);
        printf('<a href="%s">%s</a>', esc_url(Page::url('pages?site=' . rawurlencode((string)Store::get('site')) . '&period=30d&filters=' . rawurlencode($filters))), esc_html(number_format_i18n((int)get_post_meta($id, self::META, true))));
    }

    public static function sort(\WP_Query $q): void
    {
        if (is_admin() && $q->is_main_query() && $q->get('orderby') === 'tidesight') {
            // Posts nobody saw have no number: they come as zero. (WP_Query's own "or it does not exist" would take another
            // number of theirs instead, such as the time in _edit_lock.)
            add_filter('posts_orderby', function ($by, $of) use ($q) {
                global $wpdb;
                return $of !== $q ? $by : $wpdb->prepare("COALESCE((SELECT MAX(m.meta_value + 0) FROM {$wpdb->postmeta} m WHERE m.post_id = {$wpdb->posts}.ID AND m.meta_key = %s), 0)", self::META)
                    . (strtoupper((string)$q->get('order')) === 'ASC' ? ' ASC' : ' DESC') . ", {$wpdb->posts}.post_date DESC";
            }, 10, 2);
        }
    }

    /** Copies each post's views from Tidesight to WordPress, at most every 15 minutes, for about $seconds. */
    public static function sync(float $seconds): void
    {
        if (!Stats::ready() || get_transient('tidesight_synced')) {
            return;
        }
        set_transient('tidesight_synced', 1, 15 * MINUTE_IN_SECONDS);
        $until = microtime(true) + $seconds;
        $known = get_option('tidesight_paths');
        $known = is_array($known) ? $known : [];
        $views = [];
        $learnt = false;
        for ($offset = 0; $offset < 10000; $offset += 1000) {
            $page = Stats::about('breakdown', 30, ['dim' => 'page', 'sort' => 'pageviews', 'dir' => 'desc', 'limit' => 1000, 'offset' => $offset]);
            $rows = $page['rows'] ?? [];
            foreach ($rows as $r) {
                $path = rawurldecode((string)$r['value']);
                if (strlen($path) > 400) { // no post has such an address, and anyone can send thousands of them
                    continue;
                }
                if (!isset($known[$path])) {
                    if (microtime(true) > $until) {
                        delete_transient('tidesight_synced'); // the rest next time
                        break 2;
                    }
                    $known[$path] = url_to_postid(home_url(self::under($path)));
                    $learnt = true;
                }
                if ($known[$path] > 0) {
                    $views[$known[$path]] = ($views[$known[$path]] ?? 0) + (int)$r['pageviews'];
                }
            }
            if (count($rows) < 1000) {
                break;
            }
        }
        if ($learnt) {
            update_option('tidesight_paths', array_slice($known, -10000, null, true), false);
        }
        global $wpdb;
        $now = [];
        foreach ($wpdb->get_results($wpdb->prepare("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META)) as $m) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- every post's number at once, four times an hour at most
            $now[(int)$m->post_id] = (int)$m->meta_value;
        }
        foreach ($views as $id => $n) {
            if (($now[$id] ?? null) !== $n) {
                update_post_meta($id, self::META, $n);
            }
        }
        foreach (array_diff_key($now, $views) as $id => $n) {
            delete_post_meta($id, self::META);
        }
    }

    /** The path without the folder WordPress is in, which home_url() puts back. */
    private static function under(string $path): string
    {
        $base = rtrim((string)wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        return $base !== '' && strncmp($path, $base . '/', strlen($base) + 1) === 0 ? substr($path, strlen($base)) : $path;
    }

    /** A post has a new address (0: they all do): what was learnt about its paths is out of date. */
    public static function moved(int $id = 0): void
    {
        $known = get_option('tidesight_paths');
        if (!is_array($known)) {
            return;
        }
        $path = $id ? rawurldecode(self::path(get_post($id))) : '';
        $kept = $id ? array_filter($known, function ($to, $from) use ($id, $path) {
            return $to !== $id && $from !== $path;
        }, ARRAY_FILTER_USE_BOTH) : [];
        if (count($kept) !== count($known)) { // an import of thousands of posts writes nothing
            update_option('tidesight_paths', $kept, false);
            delete_transient('tidesight_synced');
        }
    }

    // -- on the website ----------------------------------------------------------------------------------------------

    public static function blocks(): void
    {
        add_shortcode('tidesight_views', [self::class, 'views']);
        add_shortcode('tidesight_popular', [self::class, 'popular']);
        add_action('permalink_structure_changed', function () {
            self::moved();
        });
        add_action('post_updated', function (int $id, \WP_Post $after, \WP_Post $before) {
            if ($after->post_name !== $before->post_name) {
                self::moved($id);
            }
        }, 10, 3);
        add_action('transition_post_status', function (string $new, string $old, \WP_Post $post) { // a scheduled post comes this way only
            if ($new !== $old && ($new === 'publish' || $old === 'publish')) {
                self::moved($post->ID);
            }
        }, 10, 3);
        register_block_type('tidesight/popular', [
            'api_version' => 3, 'title' => __('Popular posts', 'tidesight'), 'category' => 'widgets', 'icon' => 'chart-bar',
            'description' => __('The posts your visitors read most in the last 30 days.', 'tidesight'),
            'attributes' => ['count' => ['type' => 'integer', 'default' => 5], 'views' => ['type' => 'boolean', 'default' => false], 'type' => ['type' => 'string', 'default' => 'post']],
            'supports' => ['html' => false, 'align' => true, 'color' => true, 'typography' => ['fontSize' => true], 'spacing' => ['margin' => true, 'padding' => true]],
            'editor_script_handles' => ['tidesight-block'],
            'render_callback' => function (array $a): string {
                $list = self::popular(['count' => $a['count'], 'views' => $a['views'] ? 'yes' : 'no', 'type' => $a['type']]);
                return $list === '' ? '' : '<div ' . get_block_wrapper_attributes() . '>' . $list . '</div>';
            },
        ]);
    }

    public static function editor(): void
    {
        if (is_admin()) {
            $types = [];
            foreach (get_post_types(['public' => true], 'objects') as $t) {
                if ($t->name !== 'attachment') {
                    $types[] = [$t->name, $t->labels->name];
                }
            }
            wp_register_script('tidesight-block', plugins_url('assets/block.js', TIDESIGHT_FILE), ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n'], Store::version(), true);
            wp_add_inline_script('tidesight-block', 'window.tidesightTypes=' . wp_json_encode($types, JSON_HEX_TAG | JSON_HEX_AMP) . ';', 'before');
        }
    }

    /** [tidesight_views]: this post's views in the last 30 days. */
    public static function views($attributes): string
    {
        $a = shortcode_atts(['id' => get_the_ID()], $attributes, 'tidesight_views');
        return '<span class="tidesight-views">' . esc_html(number_format_i18n((int)get_post_meta((int)$a['id'], self::META, true))) . '</span>';
    }

    /** [tidesight_popular count="5" type="post" views="yes"]: the most read posts of the last 30 days. */
    public static function popular($attributes): string
    {
        $a = shortcode_atts(['count' => 5, 'type' => 'post', 'views' => 'no'], $attributes, 'tidesight_popular');
        $types = array_values(array_filter(array_map('trim', explode(',', (string)$a['type'])), 'is_post_type_viewable'));
        $posts = $types ? get_posts(['post_type' => $types, 'numberposts' => max(1, min(50, (int)$a['count'])), 'meta_key' => self::META, 'orderby' => 'meta_value_num', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- "most read" is that number: 50 posts at most
            'order' => 'DESC', 'has_password' => false]) : [];
        $out = '';
        foreach ($posts as $p) {
            $n = (int)get_post_meta($p->ID, self::META, true);
            $out .= '<li><a href="' . esc_url((string)get_permalink($p)) . '">' . esc_html(get_the_title($p)) . '</a>'
                . ($a['views'] === 'yes' ? ' <span class="tidesight-views">' . esc_html(sprintf(/* translators: %s: a number */ _n('%s view', '%s views', $n, 'tidesight'), number_format_i18n($n))) . '</span>' : '') . '</li>';
        }
        return $out === '' ? '' : '<ol class="tidesight-popular">' . $out . '</ol>';
    }
}
