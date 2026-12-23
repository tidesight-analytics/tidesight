<?php
/** The tracker, on the website's pages. */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

final class Tag
{
    /** Tells the plugins that delay, merge or move scripts to leave this one alone: it is small, and late is lost. */
    const LEAVE = ['data-cfasync' => 'false', 'data-no-optimize' => '1', 'data-no-defer' => '1', 'data-no-minify' => '1', 'data-noptimize' => '1',
        'data-no-delay-js' => true, 'nowprocket' => true, 'data-pagespeed-no-defer' => true, 'data-jetpack-boost' => 'ignore', 'data-wpmeteor-nooptimize' => 'true'];

    /** In an address of the website, opened from the statistics: this visit counts, whoever makes it. */
    const ONCE = 'count-this-visit';

    public static function start(): void
    {
        if (is_admin() || !self::wanted()) {
            return;
        }
        if (is_404()) {
            add_action('wp_head', function () {
                echo '<meta name="ts:status" content="404">', "\n";
            }, 1);
        }
        add_action('wp_enqueue_scripts', [self::class, 'scripts'], 1);
        add_filter('script_loader_tag', [self::class, 'leave'], 10, 2);
        add_filter('script_loader_src', [self::class, 'here'], 10, 2);
        self::exceptions();
    }

    public static function wanted(): bool
    {
        $wanted = Store::get('site') !== '' && !is_preview() && !is_customize_preview() && !is_feed() && !is_embed() && !is_robots() && (isset($_GET[self::ONCE]) || !self::skipped()) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a link anyone may follow: it changes nothing
            && !(function_exists('amp_is_request') && amp_is_request());
        return (bool)apply_filters('tidesight_track', $wanted);
    }

    /** Whether the person signed in here is one of those whose visits do not count. */
    public static function skipped(): bool
    {
        $user = wp_get_current_user();
        return $user->exists() && (array_intersect((array)$user->roles, (array)Store::get('skip')) || is_super_admin($user->ID) && in_array('administrator', (array)Store::get('skip'), true));
    }

    public static function scripts(): void
    {
        $config = ['site' => Store::get('site'), 'api' => Setup::api(), 'files' => Setup::files()];
        if (Store::get('cookies') !== 'always') {
            $config['cookieless'] = 1;
        }
        $js = 'window.tidesightConfig=' . wp_json_encode($config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)
            . ';window.tidesight=window.tidesight||function(){(tidesight.q=tidesight.q||[]).push(arguments)};';
        if (Store::get('cookies') === 'consent') {
            // A consent banner that speaks the WP Consent API: ids are kept once "statistics" is accepted, and go when it is refused again.
            // Without a banner that API answers yes to everything: then nobody was asked, and no id is kept.
            $js .= '(function(d,w){function s(){if(typeof wp_has_consent=="function"&&(w.wp_consent_type||w.wp_fallback_consent_type))tidesight("consent",!!wp_has_consent("statistics"))}'
                . 'function l(){setTimeout(s,50)}d.addEventListener("wp_listen_for_consent_change",l);d.addEventListener("wp_consent_type_defined",l);'
                . 'd.addEventListener("DOMContentLoaded",l);w.addEventListener("load",l)})(document,window);';
        }
        $js = (string)apply_filters('tidesight_inline', $js);
        wp_enqueue_script('tidesight', Setup::absolute(Setup::script()), [], Store::version(), ['strategy' => 'async', 'in_footer' => false]);
        wp_add_inline_script('tidesight', $js, 'before');
        if (Store::get('forms') && self::has_forms()) {
            wp_enqueue_script('tidesight-events', strpos(Setup::files(), (string)Store::get('name')) !== false ? Setup::absolute(Setup::files()) . '/events.js' : plugins_url('assets/events.js', TIDESIGHT_FILE),
                [], Store::version(), ['strategy' => 'defer', 'in_footer' => false]);
        }
    }

    /** Without the host again (Setup::local()): WordPress puts its own before an address that starts with a slash. */
    public static function here($src, $handle = '')
    {
        return $handle === 'tidesight' || $handle === 'tidesight-events' ? Setup::local((string)$src) : $src;
    }

    /** LEAVE, on these scripts and on the one before them. Whatever another plugin passes on is left as it is: no types here. */
    public static function leave($tag, $handle = '')
    {
        if (!is_string($tag) || $handle !== 'tidesight' && $handle !== 'tidesight-events') {
            return $tag;
        }
        $html = new \WP_HTML_Tag_Processor($tag);
        while ($html->next_tag('script')) {
            foreach (self::LEAVE as $name => $value) {
                $html->set_attribute($name, $value);
            }
        }
        return $html->get_updated_html();
    }

    /** Form plugins that send without leaving the page: their success is an event the page itself hears (assets/events.js). */
    private static function has_forms(): bool
    {
        return defined('WPCF7_VERSION') || defined('WPFORMS_VERSION') || class_exists('GFForms', false) || defined('ELEMENTOR_PRO_VERSION')
            || defined('FLUENTFORM') || class_exists('Ninja_Forms', false) || class_exists('FrmAppHelper', false) || defined('FORMINATOR_VERSION') || function_exists('WC');
    }

    /** The same request, for the optimizers that take a list instead of reading attributes. */
    private static function exceptions(): void
    {
        $add = function ($list) {
            $ours = [Store::get('name'), 'tidesightConfig'];
            return is_array($list) ? array_merge($list, $ours) : (is_string($list) ? $list . ($list === '' ? '' : ', ') . implode(', ', $ours) : $list);
        };
        foreach (['rocket_delay_js_exclusions', 'rocket_exclude_defer_js', 'rocket_defer_inline_exclusions', 'rocket_exclude_js', 'rocket_excluded_inline_js_content',
            'litespeed_optimize_js_excludes', 'litespeed_optm_js_defer_exc', 'litespeed_optm_gm_js_exc', 'sgo_javascript_combine_excluded_inline_content',
            'autoptimize_filter_js_exclude', 'wp-optimize-minify-default-exclusions', 'perfmatters_delay_js_exclusions', 'wphb_delay_js_exclusions',
            'debloat/delay_js_excludes'] as $filter) {
            add_filter($filter, $add);
        }
    }
}
