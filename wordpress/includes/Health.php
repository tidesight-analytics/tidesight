<?php
/** Tidesight in Tools > Site Health: is the data private, do visits arrive, does the work get done. */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

final class Health
{
    public static function tests(array $tests): array
    {
        $all = ['tidesight_works' => 'works', 'tidesight_private' => 'secret', 'tidesight_visits' => 'visits', 'tidesight_jobs' => 'jobs'];
        foreach ($all as $id => $method) {
            $tests['direct'][$id] = ['label' => 'Tidesight', 'test' => [self::class, $method]];
        }
        return $tests;
    }

    private static function answer(string $id, string $status, string $label, string $text, string $actions = ''): array
    {
        return ['label' => $label, 'status' => $status, 'badge' => ['label' => 'Tidesight', 'color' => 'blue'], 'description' => '<p>' . wp_kses_post($text) . '</p>', 'actions' => $actions, 'test' => $id];
    }

    public static function works(): array
    {
        if (Stats::missing()) {
            return self::answer('tidesight_works', 'critical', __('Tidesight cannot run', 'tidesight'), esc_html(Setup::lacks()));
        }
        if (!Stats::ready()) {
            $error = get_transient('tidesight_error');
            return self::answer('tidesight_works', 'critical', __('Tidesight is not set up', 'tidesight'), esc_html((string)($error['text'] ?? __('Deactivate and activate the plugin again.', 'tidesight'))));
        }
        $error = get_transient('tidesight_error');
        if (is_array($error) && time() - $error['at'] < DAY_IN_SECONDS) {
            /* translators: 1: how long ago, 2: an error message */
            return self::answer('tidesight_works', 'recommended', __('Tidesight met an error', 'tidesight'), sprintf(__('%1$s ago: <code>%2$s</code>. If it comes back, <a href="https://github.com/tidesight-analytics/tidesight/issues">tell us</a>.', 'tidesight'), human_time_diff($error['at']), esc_html($error['text'])));
        }
        return self::answer('tidesight_works', 'good', __('Tidesight is set up', 'tidesight'), __('Its engine runs on this server\'s PHP and SQLite.', 'tidesight'));
    }

    /** Asks for a file of the private folder, as anyone on the web could. true: refused; false: handed out; null: could not ask. */
    private static function refused(): ?bool
    {
        $known = get_transient('tidesight_private');
        if ($known === 'yes') {
            return true;
        }
        $r = wp_remote_get(wp_upload_dir(null, false)['baseurl'] . (Store::outside() ? '/' : '/tidesight/') . Store::get('dir') . '/private.txt', ['timeout' => 8, 'sslverify' => apply_filters('https_local_ssl_verify', false)]);
        if (is_wp_error($r)) {
            return null;
        }
        $private = strpos(wp_remote_retrieve_body($r), 'Whoever reads this') === false;
        set_transient('tidesight_private', $private ? 'yes' : 'no', $private ? DAY_IN_SECONDS : 60);
        return $private;
    }

    public static function secret(): array
    {
        $private = Store::get('dir') === '' ? null : self::refused();
        if ($private === false) {
            return self::answer('tidesight_private', 'critical', __('The statistics\' files can be downloaded', 'tidesight'), sprintf(
                /* translators: %s: lines of configuration */
                __('Your web server ignores the rule that keeps Tidesight\'s folder private. Its name is random, so nobody can guess it, but it should not depend on that. On nginx, add this to the site\'s configuration, or ask your host to: %s', 'tidesight'),
                '<br><code>location ~ /\.ht { deny all; }</code>'
            ));
        }
        return self::answer('tidesight_private', $private ? 'good' : 'recommended', $private ? __('The statistics\' files are private', 'tidesight') : __('Could not check that the statistics\' files are private', 'tidesight'),
            $private ? __('The web server refuses to hand them out.', 'tidesight') : __('This website cannot open its own pages, so the check could not run. Your host can say why.', 'tidesight'));
    }

    /** What is wrong with how visits arrive, when a website that had them every day gets none any more. */
    public static function silent(): string
    {
        $p = Stats::ready() ? Stats::ask('GET', 'property', ['site' => Store::get('site')]) : null;
        if (!$p || empty($p['last_hit'])) {
            return '';
        }
        $before = array_slice(array_column((array)($p['hits_series'] ?? []), 'hits'), -9, 7);
        $hours = (time() - $p['last_hit'] / 1000) / 3600;
        if ($hours < 24 || !$before || min($before) < 5) {
            return '';
        }
        /* translators: %s: how long ago */
        return sprintf(__('No visit has arrived for %s, on a website that had some every day. A cache, a security plugin or a change of theme may keep the counter off the pages.', 'tidesight'), human_time_diff((int)($p['last_hit'] / 1000)));
    }

    /** One line for the notice on Tidesight's pages, or ''. Quick: what was found is kept for ten minutes. */
    public static function trouble(): string
    {
        if (!Stats::ready()) {
            return Stats::missing() ? Setup::lacks() : (string)(get_transient('tidesight_error')['text'] ?? '');
        }
        $known = get_transient('tidesight_trouble');
        if ($known === false) {
            $known = self::refused() === false ? __('The statistics\' files can be downloaded from the web.', 'tidesight') : self::silent();
            set_transient('tidesight_trouble', $known, 10 * MINUTE_IN_SECONDS);
        }
        return $known;
    }

    public static function visits(): array
    {
        $silent = self::silent();
        if ($silent !== '') {
            return self::answer('tidesight_visits', 'critical', __('Visits stopped arriving', 'tidesight'), esc_html($silent));
        }
        if (Setup::answers() === false) {
            return self::answer('tidesight_visits', 'critical', __('Visits cannot arrive', 'tidesight'), sprintf(
                /* translators: %s: an address */
                __('The address visitors\' browsers write to, <code>%s</code>, does not answer. A security plugin or your host may refuse it: allow that address there.', 'tidesight'), esc_html(Setup::absolute(Setup::api()))
            ));
        }
        return self::answer('tidesight_visits', 'good', __('Visits arrive', 'tidesight'), Store::get('door') !== ''
            ? __('They are received by a small file of the plugin, without loading WordPress.', 'tidesight')
            : __('WordPress receives them itself, because the plugin\'s small file for it does not work on this server. Each visit then costs the server a little more.', 'tidesight'));
    }

    public static function jobs(): array
    {
        $last = Stats::worked();
        $p = Stats::ready() ? Stats::ask('GET', 'property', ['site' => Store::get('site')]) : null;
        $waiting = $p && !empty($p['last_hit']) && $p['last_hit'] / 1000 > $last + 900 && time() - $p['last_hit'] / 1000 > 900;
        if ($waiting) {
            return self::answer('tidesight_jobs', 'recommended', __('Reports are late', 'tidesight'), __('Visits arrive, but the work that makes reports of them has not run for a while. Opening the statistics starts it.', 'tidesight'));
        }
        /* translators: %s: how long ago */
        return self::answer('tidesight_jobs', 'good', __('Reports are up to date', 'tidesight'), $last ? sprintf(__('Last run %s ago.', 'tidesight'), human_time_diff($last)) : __('Nothing to do yet.', 'tidesight'));
    }

    public static function about(array $info): array
    {
        $size = 0;
        foreach (glob(Store::data() . '/*') ?: [] as $f) {
            $size += is_file($f) ? (int)filesize($f) : 0;
        }
        Stats::engine();
        $info['tidesight'] = ['label' => 'Tidesight', 'fields' => [
            'version' => ['label' => __('Version', 'tidesight'), 'value' => Store::version()],
            'sqlite' => ['label' => 'SQLite', 'value' => \Tidesight\App\Engine::sqlite()],
            'door' => ['label' => __('Visits received by', 'tidesight'), 'value' => Store::get('door') !== '' ? 'receive.php' : 'WordPress'],
            'cookies' => ['label' => __('Cookies', 'tidesight'), 'value' => (string)Store::get('cookies')],
            'size' => ['label' => __('Size of the statistics', 'tidesight'), 'value' => size_format($size) ?: '0'],
            'jobs' => ['label' => __('Last run of the jobs', 'tidesight'), 'value' => Stats::worked() ? gmdate('c', Stats::worked()) : '-'],
            'folder' => ['label' => __('Folder', 'tidesight'), 'value' => Store::data(), 'private' => true],
        ]];
        return $info;
    }
}
