<?php
/** The plugin's settings (one option) and where its files are. */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

final class Store
{
    const OPTION = 'tidesight';

    const DEFAULTS = [
        'version' => '',            // of the plugin that last prepared the site
        'place' => '',              // hash of the paths it was prepared for
        'hosts' => [],              // the addresses it was prepared for, the newest last
        'databases' => [],          // hashes of the databases it was seen with, the newest last
        'name' => '',               // the neutral name of the file that receives the visits: site-data-3f9c
        'dir' => '',                // the private folder's name, in the uploads folder
        'at' => '',                 // where it was last, should the uploads folder change without it
        'site' => '',               // the id of this website's property
        'door' => '',               // 'file': the small file in the website's folder answers; 'route': WordPress does
        'refused' => false,         // browsers cannot reach that file, whatever the server says (assets/page.js found out)
        'cookies' => 'never',       // never | consent | always: when a visitor may be recognised on another day
        'view' => ['administrator', 'editor'],
        'skip' => ['administrator', 'editor'],
        'geo' => false,             // download the databases that turn addresses into places
        'bar' => true, 'widget' => true, 'column' => true, 'box' => true,
        'report' => 'never',        // never | weekly | monthly
        'report_to' => '',
        'forms' => true, 'shop' => true,
        'erase' => false,           // delete the statistics with the plugin
        'trusted' => [],            // in a network: https://host:port its administrators imported from, on the server's own network perhaps
    ];

    /** @var array|null */
    private static $all = null;
    /** @var bool the plugin itself is saving: anything else that writes the option is somebody's form (Page::clean()) */
    public static $saving = false;

    public static function all(): array
    {
        if (self::$all === null) {
            $saved = get_option(self::OPTION);
            self::$all = (is_array($saved) ? $saved : []) + self::DEFAULTS;
            foreach (['name' => '/^site-data-[0-9a-f]{4,16}$/D', 'dir' => '/^\.ht\.[0-9a-f]{32}$/D'] as $k => $form) { // they become paths
                self::$all[$k] = preg_match($form, (string)self::$all[$k]) ? self::$all[$k] : '';
            }
        }
        return self::$all;
    }

    public static function get(string $key)
    {
        return self::all()[$key] ?? null;
    }

    public static function set(array $values): void
    {
        self::$all = array_intersect_key($values + self::all(), self::DEFAULTS);
        self::$saving = true;
        try {
            update_option(self::OPTION, self::$all, true);
        } finally {
            self::$saving = false;
        }
    }

    /** Another blog of a network has its own. */
    public static function forget(): void
    {
        self::$all = null;
    }

    /** The private folder: databases, settings, log. Nobody can guess its name, and the web server is told to refuse it. */
    public static function data(): string
    {
        $dir = self::uploads() . '/' . self::get('dir');
        $at = (string)self::get('at');
        return $at === '' || $at === $dir || is_dir($dir) || !in_array(self::owner($at), ['this', 'nobody'], true) ? $dir : $at;
    }

    const MARK = 'website.json';

    /**
     * Whose a private folder is, as it says itself: 'this' website's; 'other', a website on this server that is still there (a
     * copy of a website, made to try things or to start a second one, begins with the paths of the original, and must keep its
     * hands off it); 'nobody' whose website is gone, or whose folder this one is a copy of; '' when it does not say.
     * This website is the same number of a database it had, wherever its files are: some hosts put every new version of a
     * website in a new folder, and keep the last ones beside it. Or it is at the same address, in the same folder or with its
     * data where they were: the database was moved. The same folder alone does not say it: wp-config.php may choose between
     * several websites by the address they are asked for.
     */
    public static function owner(string $dir): string
    {
        $m = json_decode((string)@file_get_contents($dir . '/' . self::MARK), true);
        if (!is_array($m) || !isset($m['website'], $m['folder'], $m['blog'], $m['home'], $m['databases'])) {
            return '';
        }
        $there = $m['folder'] === self::real($dir);
        if ($m['blog'] === get_current_blog_id() && (in_array(self::database(), (array)$m['databases'], true) || $m['home'] === self::home() && ($there || $m['website'] === self::real(ABSPATH)))) {
            return 'this';
        }
        return $there && is_file($m['website'] . '/wp-load.php') ? 'other' : 'nobody';
    }

    /** Hosts move databases and security plugins rename tables, one day, and the address changes on another: the last few are kept. */
    public static function mark(string $dir): void
    {
        $known = self::owner($dir) === 'this' ? (array)json_decode((string)@file_get_contents($dir . '/' . self::MARK), true)['databases'] : [];
        $known = array_slice(array_merge(array_values(array_diff($known, [self::database()])), [self::database()]), -5);
        self::set(['databases' => $known]);
        file_put_contents($dir . '/' . self::MARK, wp_json_encode(['website' => self::real(ABSPATH), 'blog' => get_current_blog_id(), 'home' => self::home(),
            'databases' => $known, 'network' => is_multisite(), 'folder' => self::real($dir)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    public static function database(): string
    {
        global $wpdb;
        $name = array_map(function (string $c): string {
            return defined($c) ? (string)constant($c) : '';
        }, ['DB_HOST', 'DB_NAME', 'FQDB']); // the last: SQLite's file
        return md5(implode('|', $name) . '|' . $wpdb->base_prefix);
    }

    /** The website's address without what may change: http or https, www, capitals. */
    private static function home(): string
    {
        return (string)preg_replace('#^https?://(www\.)?#', '', strtolower(self::slashes((string)get_option('home'))));
    }

    /** Whether the file that receives the visits is this site's, and not another's of the network: it says so (Setup::door()). */
    public static function own_door(string $file, ?string $dir = null): bool
    {
        $text = (string)@file_get_contents($file);
        $dir = (string)($dir ?? self::get('dir'));
        return $dir !== '' && strpos($text, $dir) !== false && strpos($text, "\n" . self::whose() . "\n") !== false;
    }

    public static function whose(): string
    {
        return '// For site ' . get_current_blog_id() . ' of this WordPress.';
    }

    /** The same however it is written: on Windows, the command line and the web server differ in capitals. */
    public static function real(string $dir): string
    {
        $dir = self::slashes((string)(realpath($dir) ?: $dir));
        return DIRECTORY_SEPARATOR === '\\' ? strtolower($dir) : $dir;
    }

    /** The uploads folder, on this server even where a plugin keeps the media elsewhere (s3://…). */
    public static function uploads(): string
    {
        $dir = (string)wp_upload_dir(null, false)['basedir'];
        return self::slashes(strpos($dir, '://') === false ? $dir : WP_CONTENT_DIR . '/uploads');
    }

    public static function config(): string
    {
        return self::data() . '/tidesight.toml';
    }

    /** The public folder the tracker's scripts are copied to, under a neutral name. */
    public static function scripts(): string
    {
        return self::uploads() . '/' . self::get('name');
    }

    public static function slashes(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }

    public static function version(): string
    {
        static $v = null;
        if ($v === null) {
            $v = get_file_data(TIDESIGHT_FILE, ['v' => 'Version'])['v'];
        }
        return $v;
    }
}
