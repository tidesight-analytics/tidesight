<?php
/**
 * Imports from other statistics plugins, in their own tables: wp eval-file wordpress/tests/import.php
 *
 * A test website only (its address must be this computer's): the plugins' tables are emptied. Those of Koko Analytics, Burst
 * Statistics, Independent Analytics and WP Statistics that are installed are checked, with the same three visits in each:
 *   28 March 2026, 23:30 in Paris   two pages in 40 s, from Google, a computer in London
 *   30 March, 00:30                 one page, directly, a phone in Paris       the clocks changed in between
 *   1 April, 00:15                  one page, from a newsletter, the first visitor again
 */

use Tidesight\WP\Import;
use Tidesight\WP\Stats;
use Tidesight\WP\Store;

if (!in_array(wp_parse_url(home_url(), PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) {
    WP_CLI::error('This is not a test website.');
}
global $wpdb;
update_option('timezone_string', 'Europe/Paris');
$p = $wpdb->prefix;
$utc = ['2026-03-28 22:30:00', '2026-03-29 22:30:00', '2026-03-31 22:15:00'];
$put = function (string $table, array ...$rows) use ($wpdb, $p): void {
    $wpdb->query("TRUNCATE TABLE $p$table");
    foreach ($rows as $row) {
        if ($wpdb->insert($p . $table, $row) === false) {
            WP_CLI::error("$table: $wpdb->last_error");
        }
    }
};
$there = function (string $table) use ($wpdb, $p): bool {
    return (bool)$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($p . $table)));
};

$fill = [
    'koko-analytics' => function () use ($put) {
        $put('koko_analytics_site_stats', ['date' => '2026-03-28', 'visitors' => 1, 'pageviews' => 2], ['date' => '2026-03-30', 'visitors' => 1, 'pageviews' => 1], ['date' => '2026-04-01', 'visitors' => 1, 'pageviews' => 1]);
        $put('koko_analytics_paths', ['id' => 1, 'path' => '/'], ['id' => 2, 'path' => '/blog/'], ['id' => 3, 'path' => '/contact/']);
        $stat = function (string $day, int $path): array {
            return ['date' => $day, 'path_id' => $path, 'post_id' => 0, 'visitors' => 1, 'pageviews' => 1];
        };
        $put('koko_analytics_post_stats', $stat('2026-03-28', 2), $stat('2026-03-28', 3), $stat('2026-03-30', 1), $stat('2026-04-01', 2));
        $put('koko_analytics_referrer_labels', ['id' => 1, 'value' => 'google.com']);
        $put('koko_analytics_referrer_stats', ['date' => '2026-03-28', 'id' => 1, 'unique_hits' => 1, 'hits' => 2]);
    },
    'burst-statistics' => function () use ($put, $utc) {
        $put('burst_devices', ['ID' => 1, 'name' => 'desktop'], ['ID' => 2, 'name' => 'mobile']);
        $put('burst_browsers', ['ID' => 1, 'name' => 'Chrome'], ['ID' => 2, 'name' => 'Mobile Safari']);
        $put('burst_platforms', ['ID' => 1, 'name' => 'Windows'], ['ID' => 2, 'name' => 'iOS']);
        $put('burst_locations', ['city_code' => 5, 'city' => 'London', 'state' => 'England', 'country_code' => 'GB'], ['city_code' => 6, 'city' => 'Paris', 'state' => 'Île-de-France', 'country_code' => 'FR']);
        $put('burst_page_urls', ['ID' => 1, 'page_url' => '/contact/', 'page_id' => 0]);
        $s = function (int $id, int $who, string $from, int $kind, int $bounce) use ($utc): array {
            return ['ID' => $id, 'start_time' => strtotime($utc[$id - 1] . ' UTC'), 'uid_id' => $who, 'referrer' => $from, 'city_code' => 4 + $kind, 'browser_id' => $kind, 'platform_id' => $kind, 'device_id' => $kind, 'bounce' => $bounce];
        };
        $put('burst_sessions', $s(1, 1, 'https://www.google.com/', 1, 0), $s(2, 2, '', 2, 1), $s(3, 1, '', 1, 1));
        $v = function (int $id, int $visit, int $after, int $who, string $page, int $ms, string $tags = '') use ($utc): array {
            return ['ID' => $id, 'session_id' => $visit, 'time' => strtotime($utc[$visit - 1] . ' UTC') + $after, 'uid_id' => $who, 'page_url' => $page, 'page_id' => 0, 'page_type' => '', 'time_on_page' => $ms, 'parameters' => $tags, 'fragment' => '', 'page_url_id' => $page === '' ? 1 : 0];
        };
        $put('burst_statistics', $v(1, 1, 0, 1, '/blog/', 30000), $v(2, 1, 30, 1, '', 10000), $v(3, 2, 0, 2, '/', 0), $v(4, 3, 0, 1, '/blog/', 0, '?utm_source=news&utm_medium=email&utm_campaign=spring'));
    },
    'independent-analytics' => function () use ($put, $utc, $wpdb, $p) {
        $i = 'independent_analytics_';
        $put($i . 'device_types', ['device_type_id' => 1, 'device_type' => 'Desktop'], ['device_type_id' => 2, 'device_type' => 'Mobile']);
        $put($i . 'device_browsers', ['device_browser_id' => 1, 'device_browser' => 'Chrome'], ['device_browser_id' => 2, 'device_browser' => 'Mobile Safari']);
        $put($i . 'device_oss', ['device_os_id' => 1, 'device_os' => 'Windows'], ['device_os_id' => 2, 'device_os' => 'iOS']);
        $put($i . 'countries', ['country_id' => 1, 'country_code' => 'GB', 'country' => 'United Kingdom', 'continent' => 'Europe'], ['country_id' => 2, 'country_code' => 'FR', 'country' => 'France', 'continent' => 'Europe']);
        $put($i . 'cities', ['city_id' => 1, 'country_id' => 1, 'subdivision' => 'England', 'city' => 'London'], ['city_id' => 2, 'country_id' => 2, 'subdivision' => 'Île-de-France', 'city' => 'Paris']);
        $put($i . 'referrers', ['id' => 1, 'domain' => 'www.google.com', 'referrer' => 'Google', 'referrer_type_id' => 1], ['id' => 2, 'domain' => '', 'referrer' => 'Direct', 'referrer_type_id' => 2]);
        $put($i . 'utm_sources', ['id' => 1, 'utm_source' => 'news']);
        $put($i . 'utm_mediums', ['id' => 1, 'utm_medium' => 'email']);
        $put($i . 'utm_campaigns', ['id' => 1, 'utm_campaign' => 'spring']);
        $put($i . 'campaigns', ['campaign_id' => 1, 'landing_page_id' => 1, 'utm_source_id' => 1, 'utm_medium_id' => 1, 'utm_campaign_id' => 1]);
        $page = function (int $id, string $path): array {
            return ['id' => $id, 'resource' => 'singular', 'singular_id' => $id, 'cached_url' => home_url($path)];
        };
        $put($i . 'resources', $page(1, '/'), $page(2, '/blog/'), $page(3, '/contact/'));
        $put($i . 'views', ['id' => 1, 'resource_id' => 2, 'viewed_at' => $utc[0], 'session_id' => 1], ['id' => 2, 'resource_id' => 3, 'viewed_at' => '2026-03-28 22:30:30', 'session_id' => 1],
            ['id' => 3, 'resource_id' => 1, 'viewed_at' => $utc[1], 'session_id' => 2], ['id' => 4, 'resource_id' => 2, 'viewed_at' => $utc[2], 'session_id' => 3]);
        $s = function (int $id, int $who, int $from, int $kind, int $views, int $first) use ($utc): array {
            return ['session_id' => $id, 'visitor_id' => $who, 'initial_view_id' => $first, 'referrer_id' => $from, 'created_at' => $utc[$id - 1], 'total_views' => $views, 'city_id' => $kind, 'country_id' => $kind,
                'device_type_id' => $kind, 'device_os_id' => $kind, 'device_browser_id' => $kind] + ($views > 1 ? ['final_view_id' => $first + 1, 'ended_at' => '2026-03-28 22:30:40'] : []) + ($id === 3 ? ['campaign_id' => 1] : []);
        };
        $put($i . 'sessions', $s(1, 1, 1, 1, 2, 1), $s(2, 2, 2, 2, 1, 3), $s(3, 1, 2, 1, 1, 4));
    },
    'wp-statistics' => function () use ($put) {
        $page = function (int $id, string $path, string $day): array {
            return ['page_id' => $id, 'uri' => $path, 'type' => 'page', 'date' => $day, 'count' => 1, 'id' => 0];
        };
        $put('statistics_pages', $page(1, '/blog/', '2026-03-28'), $page(2, '/contact/', '2026-03-28'), $page(3, '/', '2026-03-30'), $page(4, '/blog/?utm_source=news', '2026-04-01'));
        $v = function (int $id, string $day, string $from, array $of, int $hits, int $first, int $last, string $a, string $b): array {
            return ['ID' => $id, 'last_counter' => $day, 'referred' => $from, 'agent' => $of[0], 'platform' => $of[1], 'device' => $of[2], 'location' => $of[3], 'city' => $of[4], 'region' => $of[5], 'ip' => '#hash', 'user_id' => 0,
                'hits' => $hits, 'first_page' => $first, 'last_page' => $last, 'first_view' => $a, 'last_view' => $b];
        };
        $pc = ['Chrome', 'Windows', 'desktop', 'GB', 'London', 'England'];
        $put('statistics_visitor', $v(1, '2026-03-28', 'https://www.google.com', $pc, 2, 1, 2, '2026-03-28 23:30:00', '2026-03-28 23:30:40'),
            $v(2, '2026-03-30', '', ['Safari', 'iOS', 'smartphone', 'FR', 'Paris', 'Île-de-France'], 1, 3, 3, '2026-03-30 00:30:00', '2026-03-30 00:30:00'),
            $v(3, '2026-04-01', '', $pc, 1, 4, 4, '2026-04-01 00:15:00', '2026-04-01 00:15:00'));
        $put('statistics_visitor_relationships', ['visitor_id' => 1, 'page_id' => 1, 'date' => '2026-03-28 23:30:00'], ['visitor_id' => 1, 'page_id' => 2, 'date' => '2026-03-28 23:30:30'],
            ['visitor_id' => 2, 'page_id' => 3, 'date' => '2026-03-30 00:30:00'], ['visitor_id' => 3, 'page_id' => 4, 'date' => '2026-04-01 00:15:00']);
        $put('statistics_summary_totals', ['date' => '2026-03-28', 'visitors' => 1, 'views' => 2], ['date' => '2026-02-10', 'visitors' => 7, 'views' => 9]); // the second day's visits were deleted since
    },
];

$bad = 0;
$is = function (string $what, $got, $want) use (&$bad): void {
    if (is_array($got) && is_array($want)) {
        ksort($got);
        ksort($want);
    }
    if ($got == $want) {
        WP_CLI::log("  ok  $what");
        return;
    }
    $bad++;
    WP_CLI::warning("$what: " . wp_json_encode($got) . ', not ' . wp_json_encode($want));
};
$site = Store::get('site');
$one = '';
foreach ($fill as $tool => $visits) {
    if (!$there(['koko-analytics' => 'koko_analytics_paths', 'burst-statistics' => 'burst_sessions', 'independent-analytics' => 'independent_analytics_utm_sources', 'wp-statistics' => 'statistics_visitor'][$tool])) {
        WP_CLI::log("$tool: not installed");
        continue;
    }
    WP_CLI::log(Import::TOOLS[$tool]);
    $one = $tool;
    $visits();
    foreach (Stats::ask('GET', 'history', ['site' => $site])['jobs'] as $old) {
        Stats::ask('DELETE', 'history', ['site' => $site, 'id' => $old['id']]);
    }
    WP_CLI::runcommand("tidesight import $tool", ['launch' => false, 'exit_error' => true]);
    $ask = function (string $endpoint, array $more = []) use ($site): array {
        return Stats::ask('GET', $endpoint, $more + ['site' => $site, 'from' => '2026-03-01', 'to' => '2026-04-30']);
    };
    $by = function (string $dim, string $of = 'sessions') use ($ask): array {
        return array_column($ask('breakdown', ['dim' => $dim, 'limit' => 50])['rows'], $of, 'value');
    };
    $all = $ask('overview');
    $t = $all['totals'];
    $is('named', $all['imported']['sources'], [Import::TOOLS[$tool]]);
    $is('visits and views', [$t['sessions'], $t['pageviews']], [3, 4]);
    $is('days', array_filter(array_column($all['series'], 'sessions', 't')), ['2026-03-28' => 1, '2026-03-30' => 1, '2026-04-01' => 1]);
    $is('pages', $by('page', 'pageviews'), ['/' => 1, '/blog/' => 2, '/contact/' => 1]);
    if ($tool === 'koko-analytics') { // it keeps no more than that
        $is('bounces and time are unknown', [$t['bounce_rate'], $t['avg_duration']], [null, null]);
        $is('sources', $by('source'), ['google' => 1, '(direct)' => 2]);
        continue;
    }
    $is('bounces and time', [$t['bounce_rate'], $t['avg_duration']], [0.6667, 13333]);
    $is('sources', $by('source'), $tool === 'wp-statistics' ? ['google' => 1, '(direct)' => 2] : ['google' => 1, '(direct)' => 1, 'news' => 1]);
    $is('channels', $by('channel'), $tool === 'wp-statistics' ? ['Organic Search' => 1, 'Direct' => 2] : ['Organic Search' => 1, 'Direct' => 1, 'Email' => 1]);
    $is('countries', $by('country'), ['GB' => 2, 'FR' => 1]);
    $is('cities', $by('city'), ['London' => 2, 'Paris' => 1]);
    $is('devices', $by('device'), ['desktop' => 2, 'mobile' => 1]);
    $is('browsers', $by('browser'), ['Chrome' => 2, 'Safari' => 1]);
    $is('systems', $by('os'), ['Windows' => 2, 'iOS' => 1]);
    $is('first pages', $by('entry'), ['/blog/' => 2, '/' => 1]);
    $is('last pages', $by('exit'), ['/contact/' => 1, '/' => 1, '/blog/' => 1]);
    if ($tool === 'wp-statistics') {
        $is('days kept as sums only', Stats::ask('GET', 'overview', ['site' => $site, 'from' => '2026-02-10', 'to' => '2026-02-10'])['totals']['pageviews'], 9);
    }
}

if ($one !== '') {
    WP_CLI::log('A plugin deleted during its import');
    $table = $p . ['koko-analytics' => 'koko_analytics_site_stats', 'burst-statistics' => 'burst_statistics', 'independent-analytics' => 'independent_analytics_sessions', 'wp-statistics' => 'statistics_visitor'][$one];
    $asked = Stats::ask('POST', 'history', ['site' => $site], ['source' => $one, 'from' => '2026-03-01', 'to' => '2026-04-30']);
    $is('its import waits', array_column(Stats::ask('GET', 'history', ['site' => $site])['jobs'], 'state')[0] ?? Stats::$refused, 'queued');
    $wpdb->query("RENAME TABLE $table TO {$table}_away");
    Stats::soon();
    $file = wp_tempnam('tidesight'); // a process of its own: this one has seen the tables
    file_put_contents($file, '<?php use Tidesight\WP\Stats; use Tidesight\WP\Store; Stats::online(); Stats::online(); $a = Stats::ask("GET", "history", ["site" => Store::get("site")]);'
        . ' echo wp_json_encode([$a["jobs"][0]["state"], $a["jobs"][0]["error"], array_column($a["feeds"], "source"), wp_next_scheduled("tidesight_online")]);');
    $then = json_decode((string)WP_CLI::runcommand('eval-file ' . str_replace('\\', '/', $file), ['launch' => true, 'return' => true]), true);
    unlink($file);
    $wpdb->query("RENAME TABLE {$table}_away TO $table");
    $is('it ends, and says why', array_slice((array)$then, 0, 2), ['failed', 'The figures of ' . Import::TOOLS[$one] . ' are not in this website\'s database.']);
    $is('it is not offered', in_array($one, (array)($then[2] ?? [$one]), true), false);
    $is('nothing goes on every minute', $then[3] ?? null, false);
}
$bad ? WP_CLI::error("$bad checks failed") : WP_CLI::success('Every figure arrived.');
