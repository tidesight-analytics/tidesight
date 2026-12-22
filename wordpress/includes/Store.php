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
     * copy of a website, made to try things, starts with the paths of the original, and must keep its hands off it); 'nobody'
     * whose website is gone, or whose folder this one is a copy of; '' when it does not say.
     */
    public static function owner(string $dir): string
    {
        $m = json_decode((string)@file_get_contents($dir . '/' . self::MARK), true);
        if (!is_array($m) || !isset($m['website'], $m['folder'])) {
            return '';
        }
        if ($m['website'] === self::real(ABSPATH)) {
            return 'this';
        }
        return $m['folder'] === self::real($dir) && is_file($m['website'] . '/wp-load.php') ? 'other' : 'nobody';
    }

    public static function mark(string $dir): void
    {
        file_put_contents($dir . '/' . self::MARK, wp_json_encode(['website' => self::real(ABSPATH), 'folder' => self::real($dir)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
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
