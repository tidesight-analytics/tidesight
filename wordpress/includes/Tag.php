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
        add_action('wp_head', [self::class, 'head'], 1);
        self::exceptions();
    }

    public static function wanted(): bool
    {
        $wanted = Store::get('site') !== '' && !is_preview() && !is_customize_preview() && !is_feed() && !is_embed() && !is_robots() && (isset($_GET[self::ONCE]) || !self::skipped()) // phpcs:ignore WordPress.Security
            && !(function_exists('amp_is_request') && amp_is_request());
        return (bool)apply_filters('tidesight_track', $wanted);
    }

    /** Whether the person signed in here is one of those whose visits do not count. */
    public static function skipped(): bool
    {
        $user = wp_get_current_user();
        return $user->exists() && (array_intersect((array)$user->roles, (array)Store::get('skip')) || is_super_admin($user->ID) && in_array('administrator', (array)Store::get('skip'), true));
    }

    public static function head(): void
    {
        $config = ['site' => Store::get('site'), 'api' => Setup::api(), 'files' => Setup::files()];
        if (Store::get('cookies') !== 'always') {
            $config['cookieless'] = 1;
        }
        if (is_404()) {
            echo '<meta name="ts:status" content="404">', "\n";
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
        self::script($js, []);
        self::script('', ['src' => Setup::script() . '?ver=' . rawurlencode(Store::version()), 'async' => true]);
        if (Store::get('forms') && self::has_forms()) {
            self::script('', ['src' => (strpos(Setup::files(), (string)Store::get('name')) !== false ? Setup::files() . '/events.js' : Setup::local(plugins_url('assets/events.js', TIDESIGHT_FILE)))
                . '?ver=' . rawurlencode(Store::version()), 'defer' => true]);
        }
    }

    private static function script(string $js, array $attributes): void
    {
        $attributes = self::LEAVE + $attributes;
        echo $js === '' ? wp_get_script_tag($attributes) : wp_get_inline_script_tag($js, $attributes); // phpcs:ignore WordPress.Security.EscapeOutput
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
