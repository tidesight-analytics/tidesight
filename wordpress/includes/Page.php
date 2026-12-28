<?php
/** Tidesight in wp-admin: the dashboard, its API, and the plugin's settings. */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

final class Page
{
    /** @var string */
    private static $hook = '';
    /** @var string */
    private static $form = '';

    public static function start(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_init', [self::class, 'settings']);
        add_action('admin_notices', [self::class, 'notices']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        add_action('wp_ajax_tidesight', [self::class, 'api']);
        add_action('wp_ajax_tidesight_nonce', [self::class, 'nonce']);
        add_action('wp_ajax_tidesight_tool', [self::class, 'tool']);
        add_action('admin_init', [self::class, 'privacy']);
        add_filter('plugin_action_links_' . plugin_basename(TIDESIGHT_FILE), [self::class, 'links']);
    }

    public static function url(string $hash = ''): string
    {
        return admin_url('admin.php?page=tidesight') . ($hash !== '' ? '#/' . $hash : '');
    }

    public static function menu(): void
    {
        $icon = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><g fill="none" stroke="#a7aaad" stroke-width="1.7" stroke-linecap="round">'
            . '<path d="M2 11.5c2-1.8 4-1.8 6 0s4 1.8 6 0 3-1.6 4 0"/><path d="M3.5 15.5c1.7-1.4 3.4-1.4 5 0s3.4 1.4 5 0 2.4-1.2 3.4 0"/></g><circle cx="10" cy="5" r="2.6" fill="#a7aaad"/></svg>');
        self::$hook = (string)add_menu_page(__('Statistics', 'tidesight'), 'Tidesight', 'tidesight_view', 'tidesight', [self::class, 'dashboard'], $icon);
        add_submenu_page('tidesight', __('Statistics', 'tidesight'), __('Statistics', 'tidesight'), 'tidesight_view', 'tidesight', [self::class, 'dashboard']);
        self::$form = (string)add_submenu_page('tidesight', __('Tidesight settings', 'tidesight'), __('Settings', 'tidesight'), 'tidesight_manage', 'tidesight-settings', [self::class, 'form']);
    }

    public static function links(array $links): array
    {
        $ours = ['<a href="' . esc_url(self::url()) . '">' . esc_html__('Statistics', 'tidesight') . '</a>'];
        if (current_user_can('tidesight_manage')) {
            $ours[] = '<a href="' . esc_url(admin_url('admin.php?page=tidesight-settings')) . '">' . esc_html__('Settings', 'tidesight') . '</a>';
        }
        return array_merge($ours, $links);
    }

    // -- the dashboard -----------------------------------------------------------------------------------------------

    /** What the scripts of assets/ need to reach the API (assets/api.js). */
    public static function access(): array
    {
        return ['ajax' => admin_url('admin-ajax.php', 'relative'), 'nonce' => wp_create_nonce('tidesight'), 'site' => Store::get('site'), 'page' => self::url(),
            'tracking' => true, 'version' => Store::version()];
    }

    public static function assets(string $hook): void
    {
        if ($hook === self::$form) {
            wp_enqueue_style('tidesight-settings', plugins_url('assets/settings.css', TIDESIGHT_FILE), [], Store::version());
            wp_enqueue_script('tidesight-settings', plugins_url('assets/settings.js', TIDESIGHT_FILE), [], Store::version(), true);
        }
        if ($hook !== self::$hook) {
            return;
        }
        if (!Stats::ready()) {
            Setup::prepare(true);
        }
        wp_enqueue_style('tidesight-page', plugins_url('assets/page.css', TIDESIGHT_FILE), [], Store::version());
        wp_enqueue_script('tidesight-api', plugins_url('assets/api.js', TIDESIGHT_FILE), [], Store::version(), false);
        wp_add_inline_script('tidesight-api', self::around(), 'before');
        wp_enqueue_script('tidesight-page', plugins_url('assets/page.js', TIDESIGHT_FILE), ['tidesight-api'], Store::version(), true);
    }

    /** What the page and its frame need. In the page's head, before the frame: when one comes back to the page, the browser fills the frame at once. */
    private static function around(): string
    {
        return 'window.tidesightAccess=' . wp_json_encode(self::access() + [
            'api' => Setup::api(), 'script' => Setup::script(), 'home' => home_url('/'), 'try' => add_query_arg(Tag::ONCE, 1, home_url('/')), 'settings' => current_user_can('tidesight_manage') ? admin_url('admin.php?page=tidesight-settings') : '', 'consent' => Store::get('cookies') === 'consent', 'placeless' => !Store::get('geo'), 'name' => Store::get('name'), 'manage' => current_user_can('tidesight_manage'), 'policy' => Stats::ready() ? Stats::policy() : '',
            'text' => [
                'waiting' => Tag::skipped() ? __('Waiting for the first visit. Open your website with this button, and your visit counts, this once. After that, yours do not count while you are signed in.', 'tidesight')
                    : __('Waiting for the first visit: open your website, or let the next visitor do it.', 'tidesight'),
                'open' => __('Open my website', 'tidesight'),
                'cached' => __('Visitors still get pages from before Tidesight, kept by a cache. Empty your website\'s cache once (your cache plugin or your host\'s panel has the button), then check again.', 'tidesight'),
                'blocked' => __('Your website does not receive visits: something in front of it refuses them (a security plugin, or your host\'s firewall). Site Health says more.', 'tidesight'),
                'again' => __('Check again', 'tidesight'),
                'health' => __('Site Health', 'tidesight'),
                'expired' => __('You are signed out of WordPress. Once you have signed in again, this page goes on by itself.', 'tidesight'),
            ], 'health' => admin_url('site-health.php'),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ';';
    }

    public static function dashboard(): void
    {
        if (!Stats::ready()) { // assets() tried
            $error = get_transient('tidesight_error');
            echo '<div class="wrap"><h1>Tidesight</h1><div class="notice notice-error"><p>', esc_html(Stats::missing() ? Setup::lacks() : (string)($error['text'] ?? '')), '</p></div></div>';
            return;
        }
        // The dashboard's own page, in a frame: its styles and WordPress's never meet. Same address, so it is one page to the browser.
        $src = Setup::local(plugins_url('dashboard/wordpress.html', TIDESIGHT_FILE)) . '?ver=' . rawurlencode(Store::version());
        echo '<h1 class="screen-reader-text">', esc_html__('Statistics', 'tidesight'), '</h1><div id="tidesight-state" hidden></div>',
            '<iframe id="tidesight" title="', esc_attr__('Statistics', 'tidesight'), '" data-src="', esc_url($src), '" allow="clipboard-write; fullscreen"></iframe>';
    }

    /** A link to a report, opened while signed out: what comes after its # never reaches the server, so the form takes it along. */
    public static function signin(): void
    {
        if (strpos(sanitize_text_field(wp_unslash($_REQUEST['redirect_to'] ?? '')), 'page=tidesight') !== false) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WordPress's own field, only looked at
            wp_print_inline_script_tag("(() => { const to = document.querySelector('input[name=\"redirect_to\"]'); if (to && location.hash.startsWith('#/') && !to.value.includes('#')) to.value += location.hash; })();");
        }
    }

    // -- the API -----------------------------------------------------------------------------------------------------

    /**
     * Tidesight's API for the people WordPress lets in: admin-ajax.php?action=tidesight&r=<endpoint?query>[&m=<method>].
     * The question and the body travel in base64url, as JSON Web Tokens do, and the status in a header next to a plain 200. A filter
     * such as "page contains select" has the look of an attack to ModSecurity, which would refuse the report to the administrator who
     * asks for it; and some servers put pages of their own in place of an answer that is not a 200. Who may ask what is settled
     * before anything is decoded, and Tidesight's API checks each value after.
     */
    public static function api(): void
    {
        nocache_headers();
        if (!current_user_can('tidesight_view')) {
            self::reply(403, ['error' => __('You may not see the statistics of this website.', 'tidesight')]);
        }
        $nonce = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_TIDESIGHT_NONCE'] ?? $_GET['_wpnonce'] ?? ''));
        if (!wp_verify_nonce($nonce, 'tidesight')) {
            self::reply(403, ['error' => __('This page is too old: reload it.', 'tidesight'), 'nonce' => true]);
        }
        $r = explode('?', self::unpack(sanitize_text_field(wp_unslash($_GET['r'] ?? ''))), 2);
        $method = Server::get('REQUEST_METHOD') === 'POST' ? strtoupper(sanitize_key($_GET['m'] ?? 'POST')) : 'GET';
        if (!preg_match('/^[a-z_]+$/D', $r[0]) || !in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            self::reply(404, ['error' => 'unknown endpoint']);
        }
        $body = $method === 'GET' ? '' : ($_FILES // checked by Engine::ask(), with is_uploaded_file()
            ? null : self::unpack(sanitize_text_field(wp_unslash($_POST['b'] ?? ''))));
        if ($r[0] === 'history' && $body && is_multisite()) { // said now rather than when the import calls it (Stats::send())
            $url = json_decode($body, true)['url'] ?? '';
            $url = is_string($url) && $url !== '' && strpos($url, '://') === false ? 'https://' . $url : $url;
            if ($url !== '' && is_super_admin()) {
                Store::set(['trusted' => array_slice(array_unique(array_merge((array)Store::get('trusted'), [Setup::origin((string)$url)])), -20)]);
            } elseif ($url !== '' && !Stats::allowed((string)$url)) {
                self::reply(400, ['error' => __('This address cannot be used here: only the network\'s administrators can import from the server\'s own network.', 'tidesight')]);
            }
        }
        $done = Stats::run(function () use ($method, $r, $body) { // no body: a file, another tool's export
            $answer = Stats::request($method, $r[0], $r[1] ?? '', $body, wp_get_current_user()->user_login, current_user_can('tidesight_manage'));
            while (ob_get_level() > 0) { // what other plugins printed, and buffers that would hold a long export in memory
                ob_end_clean();
            }
            header('X-Tidesight-Status: ' . $answer[0]);
            $answer[0] = 200;
            \Tidesight\App\Engine::send($answer);
            return true;
        });
        if ($done === null) {
            self::reply(500, ['error' => __('Tidesight met an error: Site Health shows it.', 'tidesight')]);
        }
        if ($method === 'PUT' && $r[0] === 'property' && strpos((string)$body, '"cookieless"') !== false) {
            Setup::follow();
        }
        if ($method !== 'GET') {
            Stats::soon(); // an import, a search engine just connected: other servers are to be asked
        }
        Stats::work();
        exit;
    }

    private static function unpack(string $s): string
    {
        return (string)base64_decode(strtr($s, '-_', '+/'), true); // '' when it is anything else
    }

    private static function reply(int $status, array $data): void
    {
        header('X-Tidesight-Status: ' . $status);
        header('Content-Type: application/json; charset=utf-8');
        echo wp_json_encode($data);
        exit;
    }

    /**
     * A page left open for more than a day asks for a new nonce, as WordPress's own pages do (wp_ajax_rest_nonce()): it cannot send
     * one, as its own has expired. The session and the capability answer for it, and nothing changes.
     */
    public static function nonce(): void
    {
        nocache_headers();
        self::reply(200, ['nonce' => current_user_can('tidesight_view') ? wp_create_nonce('tidesight') : '']);
    }

    /** Buttons of the settings page, and what the dashboard page finds out about how visits arrive (assets/page.js). */
    public static function tool(): void
    {
        check_ajax_referer('tidesight');
        if (!current_user_can('tidesight_manage')) {
            self::reply(403, ['error' => __('Only administrators can do this.', 'tidesight')]);
        }
        switch (sanitize_key($_POST['do'] ?? '')) {
            case 'route': // the browser found that receive.php does not answer, and that WordPress does
                Store::set(['door' => '', 'refused' => true]);
                self::reply(200, ['cleared' => Caches::clear()]);
                break;
            case 'caches':
                self::reply(200, ['cleared' => Caches::clear()]);
                break;
            case 'import': // the browser waits for it, and asks again until the import is over
                Import::go();
                self::reply(200, []);
                break;
            case 'report':
                $to = wp_get_current_user()->user_email;
                self::reply(200, ['said' => Report::send(Store::get('report') === 'monthly' ? 'monthly' : 'weekly', $to)
                    /* translators: %s: an email address */
                    ? sprintf(__('Sent to %s.', 'tidesight'), $to) : __('WordPress could not send it: ask your host how this website sends emails.', 'tidesight')]);
        }
        self::reply(404, ['error' => 'unknown tool']);
    }

    // -- messages ----------------------------------------------------------------------------------------------------

    public static function notices(): void
    {
        if (!current_user_can('tidesight_manage')) {
            return;
        }
        $screen = get_current_screen();
        $here = $screen && in_array($screen->id, ['plugins', 'dashboard'], true) || $screen && strpos($screen->id, 'tidesight') !== false;
        if (!$here) {
            return;
        }
        if (get_transient('tidesight_welcome') && $screen->id === 'plugins') {
            delete_transient('tidesight_welcome');
            echo '<div class="notice notice-success is-dismissible"><p>', wp_kses_post(sprintf(
                /* translators: %1$s, %2$s: the links' addresses */
                __('Tidesight is counting your visitors, without cookies. Your own visits do not count while you are signed in. <a href="%1$s">Open the statistics</a> or <a href="%2$s">look at the settings</a>.', 'tidesight'),
                esc_url(self::url()), esc_url(admin_url('admin.php?page=tidesight-settings'))
            ));
            foreach (Import::offers() as $f) {
                echo ' ', wp_kses_post(sprintf(
                    /* translators: %1$s: a plugin's name; %2$s: a day; %3$s: a link's address */
                    __('%1$s has figures since %2$s: <a href="%3$s">bring them in</a>.', 'tidesight'),
                    esc_html($f['label']), esc_html(wp_date(get_option('date_format'), strtotime($f['first_day'] . ' 12:00 UTC'))), esc_url(self::url('property?site=' . rawurlencode(Store::get('site')) . '&tab=history'))
                ));
            }
            echo '</p></div>';
        }
        $trouble = Health::trouble();
        if ($trouble !== '') {
            echo '<div class="notice notice-error"><p><strong>Tidesight:</strong> ', esc_html($trouble), ' <a href="', esc_url(admin_url('site-health.php')), '">',
                esc_html__('Site Health', 'tidesight'), '</a></p></div>';
        }
    }

    // -- settings ----------------------------------------------------------------------------------------------------

    public static function settings(): void
    {
        register_setting('tidesight', Store::OPTION, ['type' => 'array', 'sanitize_callback' => [self::class, 'clean']]);
        add_filter('option_page_capability_tidesight', function () {
            return 'tidesight_manage';
        });
    }

    /**
     * The form's values over the current ones; what is not on the form stays. On a network, those who run one site must not
     * reach the names of files and folders this way: only Store::set() writes them.
     */
    public static function clean($in): array
    {
        $now = Store::all();
        if (Store::$saving) {
            return is_array($in) ? array_intersect_key($in + $now, Store::DEFAULTS) : $now;
        }
        if (!is_array($in) || empty($in['form'])) {
            return $now;
        }
        $roles = array_keys(wp_roles()->roles);
        $new = $now;
        foreach (['geo', 'bar', 'widget', 'column', 'box', 'forms', 'shop', 'erase'] as $k) {
            $new[$k] = !empty($in[$k]);
        }
        foreach (['view', 'skip'] as $k) {
            $new[$k] = array_values(array_intersect($roles, array_map('strval', (array)($in[$k] ?? []))));
        }
        $new['cookies'] = in_array($in['cookies'] ?? '', ['never', 'consent', 'always'], true) ? $in['cookies'] : $now['cookies'];
        $new['report'] = in_array($in['report'] ?? '', ['never', 'weekly', 'monthly'], true) ? $in['report'] : $now['report'];
        $to = preg_split('/[\s,;]+/', (string)($in['report_to'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $wrong = array_filter($to, function (string $a): bool {
            return !is_email($a);
        });
        if ($wrong) {
            set_transient('tidesight_typed_' . get_current_user_id(), implode(', ', $to), MINUTE_IN_SECONDS);
            /* translators: %s: what was typed */
            add_settings_error('tidesight', 'report_to', sprintf(__('This is not an email address: %s. Correct it below and save again: until then, the report goes where it went. Everything else is saved.', 'tidesight'), esc_html(implode(' ', $wrong))));
        } else {
            $new['report_to'] = implode(', ', $to);
        }
        add_action('update_option_' . Store::OPTION, function ($old, $saved) {
            Store::forget();
            Setup::configure();
            if ($saved['geo'] && empty($old['geo'])) {
                Stats::soon();
            }
            if (($old['cookies'] ?? '') !== $saved['cookies']) {
                Stats::ask('PUT', 'property', ['site' => $saved['site']], ['privacy' => ['cookieless' => $saved['cookies'] !== 'always']]);
            }
            if (array_intersect_key($old, ['cookies' => 1, 'forms' => 1]) != array_intersect_key($saved, ['cookies' => 1, 'forms' => 1])) {
                Caches::clear();
            }
        }, 10, 2);
        return $new;
    }

    public static function form(): void
    {
        $s = Store::all();
        $name = Store::OPTION;
        $check = function (string $key, string $label, string $help = '') use ($s, $name) {
            printf('<p><label><input type="checkbox" name="%s[%s]" value="1" %s> %s</label>%s</p>', esc_attr($name), esc_attr($key), checked(!empty($s[$key]), true, false),
                esc_html($label), $help !== '' ? '<span class="description">' . wp_kses_post($help) . '</span>' : '');
        };
        $radio = function (string $key, array $choices) use ($s, $name) {
            foreach ($choices as $value => $c) {
                printf('<p><label><input type="radio" name="%s[%s]" value="%s" %s> %s</label>%s</p>', esc_attr($name), esc_attr($key), esc_attr($value), checked($s[$key], $value, false),
                    esc_html($c[0]), isset($c[1]) ? '<span class="description">' . esc_html($c[1]) . '</span>' : '');
            }
        };
        $roles = function (string $key, bool $fixed) use ($s, $name) {
            foreach (wp_roles()->get_names() as $role => $label) {
                $admin = $fixed && $role === 'administrator';
                printf('<label class="tidesight-role"><input type="checkbox" name="%s[%s][]" value="%s" %s %s> %s</label>', esc_attr($name), esc_attr($key), esc_attr($role),
                    checked($admin || in_array($role, (array)$s[$key], true), true, false), $admin ? 'disabled' : '', esc_html(translate_user_role($label)));
            }
        };
        $row = function (string $title, callable $body) {
            echo '<tr><th scope="row">', esc_html($title), '</th><td>';
            $body();
            echo '</td></tr>';
        };
        echo '<div class="wrap tidesight-form"><h1>', esc_html__('Tidesight settings', 'tidesight'), '</h1><p>', wp_kses_post(sprintf(
            /* translators: %s: a link's address */
            __('What Tidesight does in WordPress. What it records, goals, search engines, imports from other tools and public pages are set <a href="%s">in the dashboard</a>.', 'tidesight'),
            esc_url(self::url('property?site=' . rawurlencode($s['site'])))
        )), '</p>';
        settings_errors(); // WordPress shows "Settings saved" by itself only under its own Settings menu
        echo '<form action="options.php" method="post">';
        settings_fields('tidesight');
        echo '<input type="hidden" name="', esc_attr($name), '[form]" value="1"><table class="form-table" role="presentation">';
        $row(__('Cookies', 'tidesight'), function () use ($radio) {
            $radio('cookies', [
                'never' => [__('Never', 'tidesight'), __('Nothing is kept in visitors\' browsers. Someone who comes back another day counts as a new visitor.', 'tidesight')],
                'consent' => [__('Once a visitor accepts statistics in your consent banner', 'tidesight'), __('Everybody is counted; those who accept are recognised when they come back. Works with banners that support the WP Consent API (Complianz, CookieYes, Cookiebot…).', 'tidesight')
                    . (function_exists('wp_has_consent') ? '' : ' ' . __('No such banner is active here now: until one is, this works like Never.', 'tidesight'))],
                'always' => [__('Always', 'tidesight'), __('The most precise. In many countries, visitors must be asked first.', 'tidesight')],
            ]);
        });
        $row(__('Do not count', 'tidesight'), function () use ($roles) {
            $roles('skip', false);
            echo '<p class="description">', esc_html__('Visits of people signed in with these roles.', 'tidesight'), '</p>';
        });
        $row(__('Who sees the statistics', 'tidesight'), function () use ($roles) {
            $roles('view', true);
            echo '<p class="description">', esc_html__('Only administrators change settings.', 'tidesight'), '</p>';
        });
        $row(__('Countries and cities', 'tidesight'), function () use ($check) {
            $check('geo', __('Find out where visitors come from', 'tidesight'), __('Your server then downloads free location databases, about 60 MB, every two weeks: GeoLite2 by MaxMind from <a href="https://github.com/sapics/ip-location-db" target="_blank" rel="noopener">ip-location-db</a> on GitHub, and <a href="https://db-ip.com" target="_blank" rel="noopener">IP Geolocation by DB-IP</a> from db-ip.com. Addresses are looked up on your own server; no visitor data goes anywhere.', 'tidesight'));
        });
        $row(__('In WordPress', 'tidesight'), function () use ($check) {
            $check('bar', __('The current page\'s visits in the toolbar, on the website', 'tidesight'));
            $check('widget', __('A summary on the WordPress dashboard', 'tidesight'));
            $check('column', __('A Views column in the lists of posts and pages', 'tidesight'));
            $check('box', __('A post\'s visits next to its editor', 'tidesight'));
        });
        $row(__('Events', 'tidesight'), function () use ($check) {
            $check('forms', __('Messages sent with form plugins', 'tidesight'), __('Contact Form 7, WPForms, Gravity Forms, Elementor, Fluent Forms, Ninja Forms, Formidable, Forminator: event <code>generate_lead</code>.', 'tidesight'));
            $check('shop', __('WooCommerce: products added to the cart, checkouts and orders with their amount', 'tidesight'), __('Events <code>add_to_cart</code>, <code>begin_checkout</code>, <code>purchase</code>. No names or addresses.', 'tidesight'));
        });
        $row(__('Report by email', 'tidesight'), function () use ($radio, $s, $name) {
            $radio('report', ['never' => [__('Never', 'tidesight')], 'weekly' => [__('Every Monday', 'tidesight')], 'monthly' => [__('On the first of the month', 'tidesight')]]);
            $typed = get_transient('tidesight_typed_' . get_current_user_id()); // a wrong address stays, to be corrected
            delete_transient('tidesight_typed_' . get_current_user_id());
            printf('<p><label>%s <input type="text" class="regular-text" name="%s[report_to]" value="%s" placeholder="%s"></label></p>', esc_html__('To:', 'tidesight'), esc_attr($name),
                esc_attr($typed !== false ? $typed : $s['report_to']), esc_attr((string)get_option('admin_email')));
            echo '<p class="description">', esc_html__('It also tells you when visits stop arriving.', 'tidesight'), '</p>';
            echo '<p><button type="button" class="button" id="tidesight-send" data-nonce="', esc_attr(wp_create_nonce('tidesight')), '">', esc_html__('Send one to me now', 'tidesight'), '</button> <span id="tidesight-sent" role="status"></span></p>';
        });
        $row(__('When the plugin is deleted', 'tidesight'), function () use ($check) {
            $check('erase', __('Delete the statistics too', 'tidesight'), __('Otherwise they stay, and are there again if you reinstall Tidesight.', 'tidesight'));
        });
        echo '</table>';
        submit_button();
        echo '</form></div>';
    }

    public static function privacy(): void
    {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }
        $kept = Store::get('cookies') === 'never'
            ? __('It keeps nothing in your browser: no cookies, no identifiers.', 'tidesight')
            : (Store::get('cookies') === 'consent' ? __('If you accept statistics, it keeps a random identifier in your browser (ts_vid, for up to 400 days, and ts_ses), to recognise your next visits; you can take your agreement back at any time. Otherwise it keeps nothing there.', 'tidesight')
                : __('It keeps a random identifier in your browser (ts_vid, for up to 400 days, and ts_ses), to recognise your next visits.', 'tidesight'));
        wp_add_privacy_policy_content('Tidesight', wp_kses_post('<p>' . __('We count visits with Tidesight, which runs on this website\'s own server: what it records is sent to no other company. It records the pages you view, the site you came from, your browser, device and screen size, your approximate location, and what you do on a page (clicks, scrolling, time spent, errors). IP addresses are shortened before they are stored, unless this website\'s owner chose otherwise.', 'tidesight') . ' ' . $kept . '</p>'));
    }
}
