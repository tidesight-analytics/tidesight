<?php
/**
 * What makes the plugin work after a click on Activate: the private folder, the configuration, this website's property,
 * the file that receives the visits. prepare() does what is missing, and does it again when the site moves, changes its
 * address or gets a new version of the plugin.
 */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

use Tidesight\App\Engine;

final class Setup
{
    public static function activate($network = false): void
    {
        if (Stats::missing()) { // WordPress shows this in place of "Plugin activated", and nothing is half installed
            deactivate_plugins(plugin_basename(TIDESIGHT_FILE), true, (bool)$network);
            wp_die(esc_html(self::lacks()), esc_html__('Tidesight cannot run here yet', 'tidesight'), ['back_link' => true]);
        }
        self::prepare(true); // the other sites of a network do it at their next page
        Caches::clear();
        set_transient('tidesight_welcome', 1, HOUR_IN_SECONDS);
    }

    public static function lacks(): string
    {
        /* translators: %s: a list such as "the PHP extension mbstring, SQLite 3.24 or later" */
        return sprintf(__('This website\'s PHP lacks %s. Most hosts let you choose the PHP version and its extensions in their control panel; their support can also turn it on for you.', 'tidesight'), implode(', ', Stats::missing()));
    }

    public static function deactivate($network = false): void
    {
        foreach ($network && is_multisite() ? get_sites(['fields' => 'ids', 'number' => 0]) : [get_current_blog_id()] as $blog) {
            if ($network && is_multisite()) {
                switch_to_blog($blog);
            }
            foreach (['tidesight_hourly', 'tidesight_online', 'tidesight_prepare'] as $hook) {
                wp_clear_scheduled_hook($hook);
            }
            self::remove_door();
            Store::set(['version' => '']); // activating again puts it back
            if ($network && is_multisite()) {
                restore_current_blog();
            }
        }
        Caches::clear();
    }

    /**
     * Where the site's files are. When that changes, everything that holds a path is written again. The command line and the web
     * server may write the same folder in two ways: links and, on Windows, capitals do not count.
     */
    private static function place(): string
    {
        return md5(implode('|', array_map([Store::class, 'real'], [ABSPATH, WP_CONTENT_DIR, Store::uploads(), dirname(TIDESIGHT_FILE)])) . (is_multisite() ? '|network' : ''));
    }

    /** The site's addresses, as its settings give them: plugins for several languages change home_url() from page to page. */
    private static function hosts(): array
    {
        return array_values(array_unique(array_filter([self::origin((string)get_option('home')), self::origin((string)get_option('siteurl'))])));
    }

    public static function due(): bool
    {
        return Store::get('version') !== Store::version() || Store::get('place') !== self::place() || array_diff(self::hosts(), (array)Store::get('hosts'))
            || !in_array(Store::database(), (array)Store::get('databases'), true) || self::door_gone();
    }

    /** Someone tidied the website's folder, or a security plugin did: visits would be lost without a word. */
    private static function door_gone(): bool
    {
        return Store::get('door') === 'file' && !is_file(self::door_file());
    }

    public static function prepare(bool $wait = false): bool
    {
        // One at a time, across processes: two would make two properties.
        for ($i = 0; !add_option('tidesight_lock', time(), '', false); $i++) {
            if (time() - (int)get_option('tidesight_lock') > 60) {
                delete_option('tidesight_lock');
            } elseif (!$wait || $i > 20) {
                return false;
            } else {
                usleep(250000);
                wp_cache_delete('tidesight_lock', 'options');
            }
        }
        try {
            wp_cache_delete(Store::OPTION, 'options');
            Store::forget();
            return self::due() ? self::build() : true;
        } finally {
            delete_option('tidesight_lock');
        }
    }

    private static function build(): bool
    {
        if (Stats::missing()) {
            return false;
        }
        $name = Store::get('name');
        self::names();
        $problem = self::folder();
        if ($problem !== '') {
            set_transient('tidesight_error', ['at' => time(), 'text' => $problem], WEEK_IN_SECONDS);
            return false;
        }
        self::configure();
        if (!self::property()) {
            return false;
        }
        if (Store::get('version') !== Store::version() || Store::get('place') !== self::place() || $name !== Store::get('name') || self::door_gone()) { // not for a new address alone
            self::scripts();
            if (Store::get('version') === '' || Store::get('place') !== self::place()) { // activated again, or another host
                Store::set(['refused' => false]);
            }
            self::door();
        }
        if (!wp_next_scheduled('tidesight_hourly')) {
            wp_schedule_event(time() + 300, 'hourly', 'tidesight_hourly');
        }
        $known = array_diff((array)Store::get('hosts'), self::hosts());
        Store::set(['version' => Store::version(), 'place' => self::place(), 'at' => Store::data(), 'hosts' => array_slice(array_merge($known, self::hosts()), -8)]);
        delete_transient('tidesight_error');
        Stats::work(5); // makes the databases, so that the statistics open on "no visits yet"
        return true;
    }

    /** The names of this website's file and private folder: made once, found again, and never those of another website. */
    private static function names(): void
    {
        if (Store::get('dir') !== '' && Store::owner(Store::uploads() . '/' . Store::get('dir')) === 'other') { // a copy that shares the original's uploads
            self::remove_door();
            Store::set(['dir' => '', 'name' => '', 'at' => '', 'site' => '']);
        }
        if (Store::get('name') !== '' && is_file(self::door_file()) && !Store::own_door(self::door_file())) { // a copy, in the same network
            Store::set(['name' => '']);
        }
        if (Store::get('dir') === '') {
            $newest = 0;
            $set = ['dir' => '.ht.' . bin2hex(random_bytes(16))];
            foreach (@scandir(Store::uploads()) ?: [] as $d) { // the database was restored from before the plugin was installed
                $file = Store::uploads() . '/' . $d . '/tidesight.toml';
                if (preg_match('/^\.ht\.[0-9a-f]{32}$/D', $d) && is_file($file) && in_array(Store::owner(dirname($file)), ['this', 'nobody'], true) && filemtime($file) > $newest) {
                    $newest = filemtime($file);
                    $set['dir'] = $d;
                }
            }
            Store::set($set);
            foreach (glob(ABSPATH . 'site-data-*.php') ?: [] as $file) {
                if (Store::own_door($file)) {
                    Store::set(['name' => basename($file, '.php')]);
                }
            }
        }
        while (Store::get('name') === '') {
            $name = 'site-data-' . bin2hex(random_bytes(4));
            if (!file_exists(ABSPATH . $name . '.php')) { // the sites of a network share the folder of these files
                Store::set(['name' => $name]);
            }
        }
    }

    /** The private folder, and what tells each web server to keep its files to itself. */
    private static function folder(): string
    {
        $dir = Store::data();
        if (!wp_mkdir_p($dir)) {
            /* translators: %s: a folder's path */
            return sprintf(__('Tidesight cannot create a folder in %s: give WordPress the right to write there, as for uploading images.', 'tidesight'), dirname($dir));
        }
        @chmod($dir, 0700);
        $files = [
            '.htaccess' => "# Tidesight's data: nobody may download them.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule .* - [F,L]\n</IfModule>\n",
            'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\"/></authorization>"
                . "<security><requestFiltering><fileExtensions allowUnlisted=\"false\"/></requestFiltering></security></system.webServer></configuration>\n",
            'index.php' => "<?php\n",
            'private.txt' => "Whoever reads this over the web could read the statistics' database too.\n",
        ];
        foreach ($files as $name => $text) {
            if (!is_file($dir . '/' . $name) && file_put_contents($dir . '/' . $name, $text) === false) {
                /* translators: %s: a folder's path */
                return sprintf(__('Tidesight cannot write in %s: give WordPress the right to write there, as for uploading images.', 'tidesight'), $dir);
            }
        }
        Store::mark($dir);
        return '';
    }

    /** tidesight.toml. The property, and what people set in the dashboard, are in properties.json, next to it. */
    public static function configure(): void
    {
        Stats::engine();
        $q = function (string $s): string {
            return '"' . addcslashes($s, "\\\"") . '"';
        };
        $dir = Store::data();
        $code = Store::slashes(dirname(TIDESIGHT_FILE));
        $lines = [
            '# Written by the Tidesight plugin for WordPress: what you change here is lost at the next update.',
            '[server]',
            'data_dir = ' . $q($dir),
            'static_dir = ' . $q($code . '/tracker/build'),
            'dashboard_dir = ' . $q($code . '/dashboard'),
            'public_url = ' . $q(self::pages()),
            'log_file = ' . $q($dir . '/tidesight.log'),
            'allow_data_in_web_root = true   # the plugin checks that the folder is private (Site Health)',
            'min_free_disk_mb = 50',
            'firewall = true                 # many hosts have one: what the pages send is made to pass',
            'journal_mode = ' . (Engine::network($dir) ? '"delete"           # a disk shared over a network' : '"wal"'),
            '',
            '[enrich]',
            'geo_dbip = ["asn"]              # GeoLite2 has the cities: 125 MB less in uploads and in backups',
            'geo_refresh_days = ' . (Store::get('geo') ? 14 : 0),
            '',
            '[dashboard]',
            'users = { WordPress = "-" }      # nobody signs in here: WordPress knows who is who',
            'credit = false                  # no link to Tidesight on the website\'s public pages',
            '',
        ];
        $text = implode("\n", (array)apply_filters('tidesight_config', $lines));
        if (@file_get_contents(Store::config()) !== $text) {
            file_put_contents(Store::config(), $text, LOCK_EX);
            @chmod(Store::config(), 0600);
        }
        Stats::run(function () {
            Engine::resolve(Store::config(), Engine::json(Store::config()));
        });
    }

    /** This website's property: made once, then kept in step with the site's address. */
    private static function property(): bool
    {
        $hosts = self::hosts();
        if (Store::get('site') === '') { // found again with its folder
            foreach (Stats::ask('GET', 'properties')['properties'] ?? [] as $p) {
                if (array_intersect((array)($p['origins'] ?? []), $hosts)) {
                    Store::set(['site' => $p['id']]);
                    break;
                }
            }
        }
        $id = Store::get('site');
        if ($id !== '' && ($now = Stats::ask('GET', 'property', ['site' => $id])) !== null) {
            $new = array_values(array_diff($hosts, (array)($now['origins'] ?? [])));
            if ($new && !empty($now['can_edit'])) {
                Stats::ask('PUT', 'property', ['site' => $id], ['origins' => array_merge($now['origins'], $new)]);
            }
            return true;
        }
        $made = Stats::ask('POST', 'properties', [], [
            'origins' => $hosts,
            'name' => self::title((string)get_bloginfo('name')),
            'timezone' => self::timezone(),
            'privacy' => ['cookieless' => true, 'truncate_ip' => true, 'drop_fingerprint' => true],
        ]);
        if ($made === null) {
            set_transient('tidesight_error', ['at' => time(), 'text' => Stats::$refused ?: 'the property could not be created'], WEEK_IN_SECONDS);
            return false;
        }
        Store::set(['site' => $made['id']]);
        return true;
    }

    private static function title(string $name): string
    {
        return mb_substr(trim(wp_specialchars_decode($name, ENT_QUOTES)), 0, 100);
    }

    /** The website has another title: its property too, unless it was given a name of its own in the dashboard. */
    public static function renamed($before, $after): void
    {
        $site = ['site' => Store::get('site')];
        if (self::title((string)$after) !== '' && Stats::ready() && (Stats::ask('GET', 'property', $site)['name'] ?? null) === self::title((string)$before)) {
            Stats::ask('PUT', 'property', $site, ['name' => self::title((string)$after)]);
        }
    }

    /** "No cookies" was switched in the dashboard: the plugin's own setting, which writes the tag, says the same. */
    public static function follow(): void
    {
        $now = Stats::ask('GET', 'property', ['site' => Store::get('site')]);
        $without = !empty($now['privacy']['cookieless']);
        if ($now !== null && $without === (Store::get('cookies') === 'always')) {
            Store::set(['cookies' => $without ? 'never' : 'always']);
            Caches::clear();
        }
    }

    /** https://example.com, with and without www. are the same site to people: both may send visits. */
    public static function origin(string $url): string
    {
        $p = wp_parse_url($url);
        if (empty($p['host'])) {
            return '';
        }
        return strtolower(($p['scheme'] ?? 'https') . '://' . $p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
    }

    private static function timezone(): string
    {
        $name = wp_timezone_string();
        if (strpos($name, '/') === false && $name !== 'UTC') { // "+02:00": a place with that offset
            $name = (string)timezone_name_from_abbr('', (int)((float)get_option('gmt_offset') * 3600), 0);
        }
        return $name !== '' ? $name : 'UTC';
    }

    /** The tracker's scripts, copied under a neutral name: lists of ad blockers name known analytics by their path. */
    private static function scripts(): void
    {
        $from = dirname(TIDESIGHT_FILE) . '/tracker/build';
        $to = Store::scripts();
        if (!wp_mkdir_p($to . '/ts')) {
            return; // the plugin's own folder does it (files())
        }
        foreach (array_merge(['ts.js'], array_map(function ($f) {
            return 'ts/' . basename($f);
        }, glob($from . '/ts/*.js') ?: [])) as $f) {
            @copy($from . '/' . $f, $to . '/' . ($f === 'ts.js' ? 'main.js' : $f));
        }
        @copy(dirname(TIDESIGHT_FILE) . '/assets/events.js', $to . '/events.js');
        @file_put_contents($to . '/index.php', "<?php\n");
    }

    // -- where visits arrive -----------------------------------------------------------------------------------------

    private static function door_file(): string
    {
        return Store::slashes(ABSPATH) . '/' . Store::get('name') . '.php';
    }

    /**
     * The file that receives the visits, in the website's folder. It loads neither WordPress nor its plugins: a visit costs
     * the server a few milliseconds. Where it cannot be written or run, WordPress itself answers, at the same speed as a page.
     */
    public static function door(): void
    {
        $rel = function (string $path): string {
            $root = Store::slashes(ABSPATH) . '/';
            $path = Store::slashes($path);
            return strncmp($path, $root, strlen($root)) === 0 ? '__DIR__ . ' . var_export('/' . substr($path, strlen($root)), true) : var_export($path, true);
        };
        $text = "<?php\n// Receives this website's statistics. Made by the plugin Tidesight, which deletes it when it is deactivated.\n"
            . "// https://github.com/tidesight-analytics/tidesight\n" . Store::whose() . "\n"
            . '$tidesight = ' . $rel(dirname(TIDESIGHT_FILE) . '/hit.php') . ";\n"
            . "if (!is_file(\$tidesight)) {\n    http_response_code(404);\n    exit;\n}\ndefine('TIDESIGHT_DOOR', true); // the plugin's files run for nobody but WordPress and this one\nrequire \$tidesight;\n"
            . "\$r = explode('&', isset(\$_SERVER['QUERY_STRING']) ? \$_SERVER['QUERY_STRING'] : '', 2);\n"
            . 'Tidesight\\WP\\hit(' . $rel(Store::data()) . ", strncmp(\$r[0], 'r=', 2) === 0 ? rawurldecode(substr(\$r[0], 2)) : '', isset(\$r[1]) ? \$r[1] : '', "
            . "\$_SERVER['SCRIPT_NAME'] . '?r=');\n";
        $before = Store::get('door');
        if (Store::get('refused')) {
            Store::set(['door' => 'route']);
            return;
        }
        $file = self::door_file();
        $ours = !is_file($file) || Store::own_door($file);
        $written = $ours && (@file_get_contents($file) === $text || @file_put_contents($file, $text, LOCK_EX) === strlen($text));
        Store::set(['door' => $written ? 'file' : 'route']);
        if ($written && self::answers() === false) {
            Store::set(['door' => 'route']);
            if (self::answers() !== true) { // this site cannot call itself at all: that says nothing about visitors
                Store::set(['door' => 'file']);
            }
        }
        if (Store::get('door') === 'file' && !is_file($file)) { // something deletes it as soon as it is there
            Store::set(['door' => 'route']);
        }
        if ($before === 'file' && Store::get('door') === 'route') { // the pages kept by a cache call a file that is gone
            Caches::clear();
        }
    }

    /**
     * Once a day where WordPress answers visits itself: the small file is quicker, and what kept it from answering may have been
     * only that the plugin's files were being replaced. Pages kept by a cache go on working, as WordPress still answers them.
     */
    public static function door_again(): void
    {
        if (Store::get('door') === 'route' && !Store::get('refused') && !get_transient('tidesight_door')) {
            set_transient('tidesight_door', 1, DAY_IN_SECONDS);
            self::door();
        }
    }

    public static function remove_door(): void
    {
        $file = self::door_file();
        if (Store::get('name') !== '' && is_file($file) && Store::own_door($file)) {
            @unlink($file);
        }
    }

    /** Whether the address visits go to answers, asked from this server. null: it could not be asked. */
    public static function answers(): ?bool
    {
        $r = wp_remote_get(self::absolute(self::api()) . 'health', ['timeout' => 8, 'redirection' => 0, 'sslverify' => apply_filters('https_local_ssl_verify', false), // this website asks itself, as WordPress's own cron does
            'user-agent' => 'Mozilla/5.0 (WordPress; Tidesight self-test)', 'headers' => ['Referer' => home_url('/')]]);
        if (is_wp_error($r)) {
            return null;
        }
        return wp_remote_retrieve_response_code($r) === 200 && strpos(wp_remote_retrieve_body($r), '"') !== false
            && is_array(json_decode(wp_remote_retrieve_body($r), true));
    }

    /** What the tracker puts the endpoint's name after. $path: without the address, for the site's requests to itself. */
    public static function api(bool $path = false): string
    {
        $url = Store::get('door') === 'file' ? site_url('/' . Store::get('name') . '.php') . '?r=' : home_url('/index.php') . '?' . Store::get('name') . '=';
        return $path ? (string)preg_replace('#^[a-z]+://[^/]+#i', '', $url) : self::local($url);
    }

    /** The folder of the tracker's scripts. */
    public static function files(): string
    {
        $up = wp_upload_dir(null, false);
        $own = is_file(Store::scripts() . '/main.js') && wp_parse_url($up['baseurl'], PHP_URL_HOST) === wp_parse_url(home_url(), PHP_URL_HOST);
        return self::local($own ? $up['baseurl'] . '/' . Store::get('name') : plugins_url('tracker/build', TIDESIGHT_FILE));
    }

    public static function script(): string
    {
        return self::files() . (is_file(Store::scripts() . '/main.js') && strpos(self::files(), Store::get('name')) !== false ? '/main.js' : '/ts.js');
    }

    /** Where Tidesight's public pages are, and the tag for other websites: WordPress answers there (Plugin::route()). */
    public static function pages(): string
    {
        $links = (string)get_option('permalink_structure');
        return home_url(($links === '' || strncmp($links, '/index.php/', 11) === 0 ? '/index.php/' : '/') . Store::get('name'));
    }

    /** An address of this very site without its host: a page may be read at www. or not, over https or not. */
    public static function local(string $url): string
    {
        return wp_parse_url($url, PHP_URL_HOST) === wp_parse_url(home_url(), PHP_URL_HOST) ? (string)preg_replace('#^[a-z]+://[^/]+#i', '', $url) : set_url_scheme($url);
    }

    public static function absolute(string $url): string
    {
        return strncmp($url, '/', 1) === 0 ? preg_replace('#^([a-z]+://[^/]+).*#i', '$1', home_url()) . $url : $url;
    }
}
