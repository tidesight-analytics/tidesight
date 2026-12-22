<?php
/** What the plugin hooks into. Each class loads only when WordPress reaches it. */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

final class Plugin
{
    public static function start(): void
    {
        if (self::route()) {
            exit;
        }
        add_action('init', [self::class, 'init'], 5);
        add_action('wp', [Tag::class, 'start']);
        add_action('tidesight_hourly', [self::class, 'hourly']);
        add_action('tidesight_import', [Import::class, 'turn']);
        add_filter('user_has_cap', [self::class, 'capabilities'], 10, 4);
        add_action('switch_blog', [Store::class, 'forget']);
        add_action('update_option_blogname', [Setup::class, 'renamed'], 10, 2);
        add_action('admin_bar_menu', [Panels::class, 'bar'], 90);
        add_action('enqueue_block_assets', [Posts::class, 'editor']);
        add_action('wp_abilities_api_categories_init', [Abilities::class, 'category']);
        add_action('wp_abilities_api_init', [Abilities::class, 'register']);
        add_filter('wp_consent_api_registered_' . plugin_basename(TIDESIGHT_FILE), '__return_true');
        add_filter('site_status_tests', [Health::class, 'tests']);
        add_filter('debug_information', [Health::class, 'about']);
        add_action('login_footer', [Page::class, 'signin']);
        if (is_admin()) {
            Page::start();
            Panels::start();
            Posts::start();
        }
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('tidesight', Command::class);
        }
        if (is_file(__DIR__ . '/Updates.php')) { // not in the copy for wordpress.org, which updates plugins itself
            Updates::start();
        }
    }

    /**
     * Requests for Tidesight that WordPress receives, answered before it does anything for them: visits, where the small file
     * cannot be (?site-data-3f9c=collect), and /site-data-3f9c/…, the public pages and the tag for other websites.
     */
    private static function route(): bool
    {
        $name = Store::get('name');
        if ($name === '') {
            return false;
        }
        $query = (string)($_SERVER['QUERY_STRING'] ?? '');
        if (strncmp($query, $name . '=', strlen($name) + 1) === 0) {
            $q = explode('&', $query, 2);
            require_once dirname(TIDESIGHT_FILE) . '/hit.php';
            hit(Store::data(), rawurldecode(substr($q[0], strlen($name) + 1)), $q[1] ?? '', ($_SERVER['SCRIPT_NAME'] ?? '/index.php') . '?' . $name . '=');
            return true;
        }
        $path = (string)preg_replace('/\?.*$/s', '', (string)($_SERVER['REQUEST_URI'] ?? ''));
        $base = (string)wp_parse_url(home_url('/'), PHP_URL_PATH);
        if (!preg_match('#^' . preg_quote($base, '#') . '(?:index\.php/)?' . preg_quote($name, '#') . '(/.*)$#', $path, $m)) {
            return false;
        }
        return Pages::answer(rawurldecode($m[1]), $query);
    }

    public static function init(): void
    {
        if (Setup::due() && !wp_doing_ajax() && !wp_installing() && !defined('WP_UNINSTALL_PLUGIN')) {
            if (is_admin() || wp_doing_cron() || defined('WP_CLI')) {
                Setup::prepare();
            } elseif (!wp_next_scheduled('tidesight_prepare')) { // no visitor waits for it: WordPress starts its cron right after this
                wp_schedule_single_event(time(), 'tidesight_prepare');
            }
        }
        load_plugin_textdomain('tidesight', false, dirname(plugin_basename(TIDESIGHT_FILE)) . '/languages');
        Posts::blocks();
        Shop::start();
    }

    /**
     * tidesight_view: the statistics; tidesight_manage: their settings. They come from the plugin's settings, and are never
     * written in the site's roles, so nothing stays behind when the plugin goes.
     */
    public static function capabilities(array $all, array $asked, array $args, $user): array
    {
        if (array_intersect($asked, ['tidesight_view', 'tidesight_manage'])) {
            $manage = !empty($all['manage_options']);
            $all['tidesight_manage'] = $manage;
            $all['tidesight_view'] = $manage || (bool)array_intersect((array)$user->roles, (array)Store::get('view'));
        }
        return $all;
    }

    public static function hourly(): void
    {
        if (!Stats::ready()) {
            return;
        }
        Stats::work(20);
        Import::later();
        Setup::door_again();
        Report::turn();
        Posts::sync(10);
    }
}
