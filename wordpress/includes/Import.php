<?php
/**
 * The figures other statistics plugins keep in this website's database, for "Import history" (server/python/tidesight/history.py,
 * FEEDS): Koko Analytics, Burst Statistics, Independent Analytics, WP Statistics. They are read where they are, a month at a
 * time, and nothing of theirs changes. What a tool does not record stays unknown: nothing is made up.
 */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

use Tidesight\App\Engine;

final class Import
{
    const TOOLS = ['koko-analytics' => 'Koko Analytics', 'burst-statistics' => 'Burst Statistics', 'independent-analytics' => 'Independent Analytics', 'wp-statistics' => 'WP Statistics'];

    /** @var string */
    public $label;
    /** @var string */
    private $tool;

    private function __construct(string $tool)
    {
        $this->tool = $tool;
        $this->label = self::TOOLS[$tool];
    }

    /** The plugins whose figures are there, as [id => Import]. */
    public static function found(): array
    {
        $needs = ['koko-analytics' => ['koko_analytics_site_stats' => 'visitors'], 'burst-statistics' => ['burst_statistics' => 'session_id', 'burst_sessions' => 'ID'],
            'independent-analytics' => ['independent_analytics_sessions' => 'total_views'], 'wp-statistics' => ['statistics_visitor' => 'hits']];
        $found = [];
        foreach ($needs as $tool => $tables) {
            foreach ($tables as $table => $column) {
                if (!self::has($table, $column)) {
                    continue 2;
                }
            }
            $found[$tool] = new self($tool);
        }
        return $found;
    }

    /** Tells Tidesight about them, and about those that are not there: an import whose plugin was deleted says so. To call inside Stats::run(). */
    public static function offer(): void
    {
        Engine::modules(['tidesight.history']);
        $feeds = \Tidesight\history\_G::$FEEDS;
        foreach (array_keys(self::TOOLS) as $tool) {
            $feeds->offsetSet($tool, new self($tool));
        }
    }

    private function there(): void
    {
        if (!isset(self::found()[$this->tool])) {
            /* translators: %s: a plugin's name */
            throw new \Tidesight\history\HistoryError(sprintf(__('The figures of %s are not in this website\'s database.', 'tidesight'), $this->label));
        }
    }

    /** [['source' => …, 'label' => …, 'first_day' => …, 'last_day' => …], …] */
    public static function offers(): array
    {
        return (array)(Stats::ask('GET', 'history', ['site' => Store::get('site')])['feeds'] ?? []);
    }

    /** Carries on with an import that is under way, for the browser that watches it. Should it go away: Stats::soon(). */
    public static function go(): void
    {
        if (self::under_way()) {
            Stats::work(12);
        }
    }

    public static function under_way(): bool
    {
        return (bool)Stats::run(function (): bool {
            Engine::modules(['tidesight.history']);
            foreach (\TsPy\arr(\Tidesight\history\jobs(\Tidesight\config\load(Store::config()), Store::get('site'))) as $job) {
                if (in_array($job->offsetGet('state'), ['queued', 'running'], true)) {
                    return true;
                }
            }
            return false;
        });
    }

    // -- what history.py asks ----------------------------------------------------------------------------------------

    /** The first and last day with figures. */
    public function days(string $start, string $end): \TsPy\PyTuple
    {
        $this->there();
        $end = min($end, gmdate('Y-m-d', time() + 2 * DAY_IN_SECONDS));
        $found = [];
        foreach ($this->spans() as list($table, $column, $kind)) {
            list($from, $to) = self::bounds($start, $end, $kind);
            $r = self::query("SELECT MIN($column) AS a, MAX($column) AS b FROM $table WHERE $column >= $from AND $column < $to")[0] ?? [];
            foreach (array_filter($r) as $v) {
                $found[] = $kind === 'day' ? substr((string)$v, 0, 10) : wp_date('Y-m-d', $kind === 'unix' ? (int)$v : (int)strtotime($v . ' UTC'));
            }
        }
        if (!$found) {
            /* translators: %1$s: a plugin's name; %2$s, %3$s: days */
            throw new \Tidesight\history\HistoryError(sprintf(__('%1$s has no figures between %2$s and %3$s', 'tidesight'), $this->label, $start, $end));
        }
        return new \TsPy\PyTuple([max($start, min($found)), min($end, max($found))]);
    }

    /** Months: the most that is read at once. */
    public function parts(string $table, string $first, string $last): \TsPy\PyList
    {
        $parts = [];
        if (in_array($table, $this->tables(), true)) {
            for ($from = $first; $from <= $last; $from = $next) {
                $next = gmdate('Y-m-01', strtotime(substr($from, 0, 7) . '-01 UTC') + 32 * DAY_IN_SECONDS);
                $parts[] = new \TsPy\PyList([$from, min($last, gmdate('Y-m-d', strtotime($next . ' UTC') - DAY_IN_SECONDS))]);
            }
        }
        return new \TsPy\PyList($parts);
    }

    /** Rows with the columns of Plausible's export (history.TABLES). */
    public function rows(string $table, string $from, string $to): \Generator
    {
        $this->there();
        foreach ($this->tool === 'koko-analytics' ? $this->koko($table, $from, $to) : self::query($this->sql($table, $from, $to)) as $row) {
            if (isset($row['parameters'])) { // the address's own tags
                parse_str(ltrim((string)$row['parameters'], '?'), $q);
                foreach (['utm_source', 'utm_medium', 'utm_campaign'] as $k) {
                    $row[$k] = isset($q[$k]) && is_string($q[$k]) ? $q[$k] : '';
                }
            }
            $d = new \TsPy\PyDict();
            foreach ($row as $k => $v) {
                $d->offsetSet($k, (string)$v);
            }
            yield $d;
        }
    }

    // -- the tables of each plugin -----------------------------------------------------------------------------------

    /** Where the days are: [table, column, how it says when]. */
    private function spans(): array
    {
        switch ($this->tool) {
            case 'koko-analytics':
                return [[self::t('koko_analytics_site_stats'), 'date', 'day']];
            case 'burst-statistics':
                return [[self::t('burst_statistics'), 'time', 'unix']];
            case 'independent-analytics':
                return [[self::t('independent_analytics_sessions'), 'created_at', 'utc']];
        }
        return array_merge([[self::t('statistics_visitor'), 'last_counter', 'day']],
            self::has('statistics_summary_totals', 'views') ? [[self::t('statistics_summary_totals'), 'date', 'day']] : []);
    }

    /** The tables of Plausible's export that this plugin's figures can fill. */
    private function tables(): array
    {
        if ($this->tool === 'koko-analytics') {
            return array_merge(['imported_visitors', 'imported_pages'], self::has('koko_analytics_referrer_stats', 'id') ? ['imported_sources'] : []);
        }
        return array_merge(['imported_visitors'], $this->pages('', '') !== '' ? ['imported_pages'] : [], array_keys($this->visits('2000-01-01', '2000-01-01')['by']));
    }

    /** Koko Analytics keeps sums: visitors and pageviews a day, per page and per referrer. */
    private function koko(string $table, string $from, string $to): array
    {
        $in = 's.date BETWEEN ' . self::value($from) . ' AND ' . self::value($to);
        $site = self::t('koko_analytics_site_stats');
        if ($table === 'imported_visitors') {
            return self::query("SELECT s.date, s.visitors, s.visitors AS visits, s.pageviews FROM $site s WHERE $in");
        }
        if ($table === 'imported_pages') {
            $stats = self::t('koko_analytics_post_stats');
            if (self::has('koko_analytics_post_stats', 'path_id')) {
                return self::query("SELECT s.date, p.path AS page, SUM(s.visitors) AS visitors, SUM(s.visitors) AS visits, SUM(s.pageviews) AS pageviews FROM $stats s JOIN "
                    . self::t('koko_analytics_paths') . " p ON p.id = s.path_id WHERE $in GROUP BY s.date, p.path");
            }
            $rows = self::query("SELECT s.date, s.id, s.visitors, s.visitors AS visits, s.pageviews FROM $stats s WHERE $in");
            $paths = [];
            foreach ($rows as &$row) { // before version 2, a page is a post's number; 0 is the home page
                $id = (int)$row['id'];
                $row['page'] = $paths[$id] = $paths[$id] ?? (string)($id === 0 ? home_url('/') : (get_permalink($id) ?: '/?p=' . $id));
            }
            return $rows;
        }
        list($visitors, $views) = self::has('koko_analytics_referrer_stats', 'unique_hits') ? ['unique_hits', 'hits'] : ['visitors', 'pageviews'];
        list($names, $name) = self::has('koko_analytics_referrer_labels', 'value') ? ['koko_analytics_referrer_labels', 'value'] : ['koko_analytics_referrer_urls', 'url'];
        $rows = self::query("SELECT s.date, r.$name AS referrer, SUM(s.$visitors) AS visitors, SUM(s.$visitors) AS visits, SUM(s.$views) AS pageviews FROM "
            . self::t('koko_analytics_referrer_stats') . ' s JOIN ' . self::t($names) . " r ON r.id = s.id WHERE $in GROUP BY s.date, r.$name");
        $rest = [];
        foreach (self::query("SELECT s.date, s.visitors, s.pageviews FROM $site s WHERE $in") as $day) {
            $rest[$day['date']] = [(int)$day['visitors'], (int)$day['pageviews']];
        }
        foreach ($rows as $row) {
            $rest[$row['date']] = [($rest[$row['date']][0] ?? 0) - (int)$row['visitors'], ($rest[$row['date']][1] ?? 0) - (int)$row['pageviews']];
        }
        foreach ($rest as $day => list($n, $seen)) { // everybody else came without a referrer
            if ($n > 0) {
                $rows[] = ['date' => $day, 'referrer' => '', 'visitors' => $n, 'visits' => $n, 'pageviews' => max($n, $seen)];
            }
        }
        return $rows;
    }

    /** The question for a table, for the plugins that keep visits. */
    private function sql(string $table, string $from, string $to): string
    {
        if ($table === 'imported_pages') {
            return $this->pages($from, $to);
        }
        $v = $this->visits($from, $to);
        list($columns, $joins) = $table === 'imported_visitors' ? [[], ''] : $v['by'][$table];
        $select = '';
        foreach ($columns as $name => $of) {
            $select .= ", COALESCE($of, '') AS $name";
        }
        $sql = "SELECT {$v['day']} AS date$select, COUNT(DISTINCT {$v['who']}) AS visitors, COUNT(*) AS visits, SUM({$v['views']}) AS pageviews, "
            . "SUM({$v['bounce']}) AS bounces, SUM({$v['seconds']}) AS visit_duration FROM {$v['from']} $joins WHERE {$v['where']} GROUP BY " . implode(', ', range(1, count($columns) + 1));
        if ($table === 'imported_visitors' && $this->tool === 'wp-statistics' && self::has('statistics_summary_totals', 'views')) { // days whose visits were deleted
            $sql .= ' UNION ALL SELECT t.date, t.visitors, t.visitors, t.views, NULL, NULL FROM ' . self::t('statistics_summary_totals') . ' t WHERE t.date BETWEEN ' . self::value($from) . ' AND ' . self::value($to)
                . " AND t.date NOT IN (SELECT v.last_counter FROM {$v['from']} WHERE {$v['where']})";
        }
        return $sql;
    }

    /**
     * One row per visit: from, where, and the expressions day, who, views, bounce, seconds (NULL: not known). by: [table => [[column => expression],
     * the joins it needs]].
     */
    private function visits(string $from, string $to): array
    {
        $join = function (string $table, string $as, string $id, string $of): string {
            return ' LEFT JOIN ' . self::t($table) . " $as ON $as.$id = $of";
        };
        $by = [];
        if ($this->tool === 'burst-statistics') {
            list($a, $b) = self::bounds($from, $to, 'unix');
            $t = self::t('burst_statistics');
            // Version 3 moved what is true of a whole visit to the table of sessions.
            $at = function (string $column): string {
                return self::has('burst_sessions', $column) ? "s.$column" : (self::has('burst_statistics', $column) ? "f.$column" : '');
            };
            foreach (['imported_devices' => ['device', 'burst_devices', 'device_id'], 'imported_browsers' => ['browser', 'burst_browsers', 'browser_id'],
                'imported_operating_systems' => ['operating_system', 'burst_platforms', 'platform_id']] as $table => list($name, $names, $id)) {
                if ($at($id) !== '' && self::has($names, 'name')) {
                    $by[$table] = [[$name => 'n.name'], $join($names, 'n', 'ID', $at($id))];
                }
            }
            if ($at('referrer') !== '') {
                $by['imported_sources'] = [['referrer' => $at('referrer'), 'parameters' => "CASE WHEN f.parameters LIKE '%utm\\_%' THEN f.parameters ELSE '' END"], ''];
            }
            if (self::has('burst_locations', 'country_code') && $at('city_code') !== '') {
                $places = $join('burst_locations', 'l', 'city_code', $at('city_code'));
                $by['imported_locations'] = [['country' => 'l.country_code'], $places];
                $by['imported_cities'] = [['city' => 'l.city', 'region' => 'l.state'], $places];
            } elseif ($at('country_code') !== '') {
                $by['imported_locations'] = [['country' => $at('country_code')], ''];
            }
            $by['imported_entry_pages'] = [['entry_page' => self::burst_page('f')[0]], self::burst_page('f')[1]];
            $by['imported_exit_pages'] = [['exit_page' => self::burst_page('z')[0]], " JOIN $t z ON z.ID = v.z_id" . self::burst_page('z')[1]];
            return ['from' => "(SELECT session_id, MIN(ID) AS a_id, MAX(ID) AS z_id, MIN(time) AS began, COUNT(*) AS views, SUM(time_on_page) AS ms FROM $t WHERE time >= $a AND time < $b AND session_id > 0 GROUP BY session_id) v "
                    . "JOIN $t f ON f.ID = v.a_id" . $join('burst_sessions', 's', 'ID', 'v.session_id'),
                'where' => '1 = 1', 'day' => self::day('v.began', 'unix', $from, $to), 'who' => self::burst_visitor('f'), 'views' => 'v.views',
                'bounce' => $at('bounce') !== '' ? "COALESCE({$at('bounce')}, 0)" : '(v.views = 1)', 'seconds' => 'v.ms / 1000', 'by' => $by];
        }
        if ($this->tool === 'independent-analytics') {
            list($a, $b) = self::bounds($from, $to, 'utc');
            $i = 'independent_analytics_';
            foreach (['imported_devices' => ['device', 'device_types', 'device_type'], 'imported_browsers' => ['browser', 'device_browsers', 'device_browser'],
                'imported_operating_systems' => ['operating_system', 'device_oss', 'device_os']] as $table => list($name, $names, $column)) {
                if (self::has($i . 'sessions', $column . '_id') && self::has($i . $names, $column)) {
                    $by[$table] = [[$name => "n.$column"], $join($i . $names, 'n', $column . '_id', "s.{$column}_id")];
                }
            }
            if (self::has($i . 'referrers', 'domain')) {
                $columns = ['referrer' => 'r.domain'];
                $joins = $join($i . 'referrers', 'r', 'id', 's.referrer_id');
                if (self::has($i . 'sessions', 'campaign_id') && self::has($i . 'campaigns', 'campaign_id')) {
                    $joins .= $join($i . 'campaigns', 'c', 'campaign_id', 's.campaign_id');
                    foreach (['utm_source' => 'utm_sources', 'utm_medium' => 'utm_mediums', 'utm_campaign' => 'utm_campaigns'] as $tag => $names) {
                        if (self::has($i . 'campaigns', $tag)) {
                            $columns[$tag] = "c.$tag";
                        } elseif (self::has($i . 'campaigns', $tag . '_id') && self::has($i . $names, $tag)) {
                            $columns[$tag] = "$tag.$tag";
                            $joins .= $join($i . $names, $tag, 'id', "c.{$tag}_id");
                        }
                    }
                }
                $by['imported_sources'] = [$columns, $joins];
            }
            if (self::has($i . 'sessions', 'country_id') && self::has($i . 'countries', 'country_code')) {
                $by['imported_locations'] = [['country' => 'n.country_code'], $join($i . 'countries', 'n', 'country_id', 's.country_id')];
                $by['imported_cities'] = [['city' => 'n.city', 'region' => 'n.subdivision'], $join($i . 'cities', 'n', 'city_id', 's.city_id')];
            }
            foreach (['imported_entry_pages' => ['entry_page', 'initial_view_id'], 'imported_exit_pages' => ['exit_page', 'final_view_id']] as $table => list($name, $id)) {
                if (self::has($i . 'sessions', $id)) { // a visit of one page has no last one of its own
                    $by[$table] = [[$name => 'n.cached_url'], $join($i . 'views', 'w', 'id', $id === 'final_view_id' ? 'COALESCE(s.final_view_id, s.initial_view_id)' : 's.initial_view_id')
                        . $join($i . 'resources', 'n', 'id', 'w.resource_id')];
                }
            }
            return ['from' => self::t($i . 'sessions') . ' s', 'where' => "s.created_at >= $a AND s.created_at < $b", 'day' => self::day('s.created_at', 'utc', $from, $to), 'who' => 's.visitor_id',
                'views' => 'GREATEST(COALESCE(s.total_views, 1), 1)', 'bounce' => '(COALESCE(s.total_views, 1) <= 1)',
                'seconds' => self::has($i . 'sessions', 'ended_at') ? 'GREATEST(COALESCE(TIMESTAMPDIFF(SECOND, s.created_at, s.ended_at), 0), 0)' : 'NULL', 'by' => $by];
        }
        foreach (['imported_devices' => ['device' => 'device'], 'imported_browsers' => ['browser' => 'agent'], 'imported_operating_systems' => ['operating_system' => 'platform'],
            'imported_sources' => ['referrer' => 'referred'], 'imported_locations' => ['country' => 'location'], 'imported_cities' => ['city' => 'city', 'region' => 'region']] as $table => $columns) {
            $of = [];
            foreach ($columns as $name => $column) {
                if (self::has('statistics_visitor', $column)) {
                    $of[$name] = "v.$column";
                }
            }
            if ($of) {
                $by[$table] = [$of, ''];
            }
        }
        foreach (['imported_entry_pages' => ['entry_page', 'first_page'], 'imported_exit_pages' => ['exit_page', 'last_page']] as $table => list($name, $column)) {
            if (self::has('statistics_visitor', $column) && self::has('statistics_pages', 'page_id')) {
                $by[$table] = [[$name => 'n.uri'], $join('statistics_pages', 'n', 'page_id', "v.$column")];
            }
        }
        return ['from' => self::t('statistics_visitor') . ' v', 'where' => 'v.last_counter BETWEEN ' . self::value($from) . ' AND ' . self::value($to), 'day' => 'v.last_counter', 'who' => 'v.ID', 'views' => 'GREATEST(v.hits, 1)',
            'bounce' => '(v.hits <= 1)', 'seconds' => self::has('statistics_visitor', 'last_view') ? 'GREATEST(TIMESTAMPDIFF(SECOND, v.first_view, v.last_view), 0)' : 'NULL', 'by' => $by]; // empty: a visit from before that column
    }

    /** Views and visitors a day of each page. Empty: the plugin's tables do not tell. */
    private function pages(string $from, string $to): string
    {
        $ask = function (string $day, string $page, string $who, string $visits, string $rest): string {
            return "SELECT $day AS date, $page AS page, COUNT(DISTINCT $who) AS visitors, COUNT(DISTINCT $visits) AS visits, COUNT(*) AS pageviews FROM $rest GROUP BY 1, 2";
        };
        if ($from === '') {
            $from = $to = '2000-01-01';
        }
        if ($this->tool === 'burst-statistics') {
            list($a, $b) = self::bounds($from, $to, 'unix');
            list($page, $joins) = self::burst_page('f');
            return $ask(self::day('f.time', 'unix', $from, $to), $page, self::burst_visitor('f'), 'f.session_id', self::t('burst_statistics') . " f$joins WHERE f.time >= $a AND f.time < $b");
        }
        if ($this->tool === 'independent-analytics') {
            list($a, $b) = self::bounds($from, $to, 'utc');
            $i = 'independent_analytics_';
            return self::has($i . 'views', 'session_id') ? $ask(self::day('w.viewed_at', 'utc', $from, $to), 'n.cached_url', 's.visitor_id', 'w.session_id',
                self::t($i . 'views') . ' w JOIN ' . self::t($i . 'resources') . ' n ON n.id = w.resource_id LEFT JOIN ' . self::t($i . 'sessions')
                . " s ON s.session_id = w.session_id WHERE w.viewed_at >= $a AND w.viewed_at < $b") : '';
        }
        if (!self::has('statistics_pages', 'uri')) {
            return '';
        }
        $who = self::has('statistics_visitor_relationships', 'page_id') ? '(SELECT COUNT(DISTINCT r.visitor_id) FROM ' . self::t('statistics_visitor_relationships') . ' r WHERE r.page_id = p.page_id)' : '0';
        return "SELECT p.date, p.uri AS page, $who AS visitors, $who AS visits, p.count AS pageviews FROM " . self::t('statistics_pages') . ' p WHERE p.date BETWEEN ' . self::value($from) . ' AND ' . self::value($to);
    }

    /** A page's address in Burst Statistics, which is moving addresses to a table of their own: [expression, join]. */
    private static function burst_page(string $row): array
    {
        if (!self::has('burst_statistics', 'page_url_id') || !self::has('burst_page_urls', 'page_url')) {
            return ["$row.page_url", ''];
        }
        $join = ' LEFT JOIN ' . self::t('burst_page_urls') . " u ON u.ID = $row.page_url_id";
        return [self::has('burst_statistics', 'page_url') ? "COALESCE(NULLIF($row.page_url, ''), u.page_url)" : 'u.page_url', $join];
    }

    private static function burst_visitor(string $row): string
    {
        $old = self::has('burst_statistics', 'uid');
        return self::has('burst_statistics', 'uid_id') ? ($old ? "COALESCE(NULLIF($row.uid_id, 0), $row.uid)" : "$row.uid_id") : ($old ? "$row.uid" : "$row.session_id");
    }

    // -- days in the website's time zone, whatever the plugin's columns hold -------------------------------------------

    /** From the start of the first day to the end of the last one, as a column of that kind holds them. */
    private static function bounds(string $from, string $to, string $kind): array
    {
        $after = gmdate('Y-m-d', (int)strtotime($to . ' UTC') + DAY_IN_SECONDS);
        if ($kind === 'day') {
            return [self::value($from), self::value($after)];
        }
        $t = array_map(function (string $day): int {
            return max(0, (new \DateTimeImmutable($day, wp_timezone()))->getTimestamp());
        }, [$from, $after]);
        return [self::at($t[0], $kind), self::at($t[1], $kind)];
    }

    /** The day of a column, with the hour the clocks change if they do in between. */
    private static function day(string $column, string $kind, string $from, string $to): string
    {
        $a = (int)strtotime($from . ' UTC') - 2 * DAY_IN_SECONDS;
        $b = (int)strtotime($to . ' UTC') + 2 * DAY_IN_SECONDS;
        $zone = wp_timezone();
        $changes = $zone->getTransitions($a, $b) ?: [['offset' => $zone->getOffset(new \DateTime('@' . $a))]]; // +02:00 has none
        $offset = (string)(int)$changes[0]['offset'];
        for ($i = 1; $i < count($changes); $i++) {
            $offset = ($i === 1 ? "CASE WHEN $column < " . self::at($changes[$i]['ts'], $kind) . " THEN $offset" : "$offset WHEN $column < " . self::at($changes[$i]['ts'], $kind) . ' THEN ' . (int)$changes[$i - 1]['offset']);
        }
        if (count($changes) > 1) {
            $offset .= ' ELSE ' . (int)$changes[count($changes) - 1]['offset'] . ' END';
        }
        return $kind === 'unix' ? "DATE(DATE_ADD('1970-01-01 00:00:00', INTERVAL $column + ($offset) SECOND))" : "DATE(DATE_ADD($column, INTERVAL ($offset) SECOND))";
    }

    private static function at(int $time, string $kind): string
    {
        return self::value($kind === 'unix' ? $time : gmdate('Y-m-d H:i:s', $time));
    }

    // -- the database ------------------------------------------------------------------------------------------------

    // The questions depend on what each plugin's version keeps, so they are put together from parts. A value and a table's name
    // enter one only through $wpdb->prepare(): value() and t(). The columns are names written in this file.

    /** @param int|string $v */
    private static function value($v): string
    {
        global $wpdb;
        return is_int($v) ? $wpdb->prepare('%d', $v) : $wpdb->prepare('%s', $v);
    }

    private static function t(string $table): string
    {
        global $wpdb;
        return $wpdb->prepare('%i', $wpdb->prefix . $table);
    }

    /** Whether a table has a column. */
    private static function has(string $table, string $column): bool
    {
        static $columns = [];
        global $wpdb;
        $name = $wpdb->prefix . $table;
        if (!isset($columns[$name])) {
            $there = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- another plugin's table: WordPress has no function for it
            $columns[$name] = $there ? array_map('strtolower', (array)$wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $name))) : []; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the same
        }
        return in_array(strtolower($column), $columns[$name], true);
    }

    private static function query(string $sql): array
    {
        global $wpdb;
        $shown = $wpdb->suppress_errors(true);
        $rows = $wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- its values and tables went through prepare(): value() and t()
        $wpdb->suppress_errors($shown);
        if (!is_array($rows) || $wpdb->last_error !== '') {
            throw new \Tidesight\history\HistoryError('the database refused: ' . $wpdb->last_error);
        }
        return $rows;
    }
}
