<?php
/** The plugin's settings (one option) and where its files are. */

namespace Tidesight\WP;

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

    public static function all(): array
    {
        if (self::$all === null) {
            $saved = get_option(self::OPTION);
            self::$all = (is_array($saved) ? $saved : []) + self::DEFAULTS;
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
        update_option(self::OPTION, self::$all, true);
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
        return self::get('at') === '' || self::get('at') === $dir || is_dir($dir) || !is_dir(self::get('at')) ? $dir : self::get('at');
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
