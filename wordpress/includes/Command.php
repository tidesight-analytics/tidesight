<?php
/** wp tidesight … */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

/**
 * Statistics of this website, from the command line.
 */
final class Command
{
    /**
     * Shows a report: totals, or the most frequent values of a dimension.
     *
     * ## OPTIONS
     *
     * [<dimension>]
     * : page, source, channel, referrer, campaign, country, city, device, browser, os, event… Without it: the totals.
     *
     * [--days=<days>]
     * : The last days to count. Default: 30.
     *
     * [--limit=<limit>]
     * : Rows. Default: 20.
     *
     * [--format=<format>]
     * : table, json, csv or yaml. Default: table.
     *
     * ## EXAMPLES
     *
     *     wp tidesight stats
     *     wp tidesight stats page --days=7 --format=json
     */
    public function stats(array $args, array $o): void
    {
        $days = max(1, (int)($o['days'] ?? 30));
        if (!$args) {
            $a = Stats::about('overview', $days);
            $rows = $a ? [array_diff_key($a['totals'], ['conversions' => 1, 'conversion_rate' => 1])] : null;
        } else {
            $a = Stats::about('breakdown', $days, ['dim' => $args[0], 'limit' => max(1, (int)($o['limit'] ?? 20))]);
            $rows = $a['rows'] ?? null;
        }
        if ($rows === null) {
            \WP_CLI::error(Stats::$refused ?: 'Tidesight did not answer: wp tidesight status says more.');
        }
        if (!$rows) {
            \WP_CLI::log('Nothing in these days.');
            return;
        }
        \WP_CLI\Utils\format_items($o['format'] ?? 'table', $rows, array_keys($rows[0]));
    }

    /**
     * Makes visits and reports of what has arrived, now.
     *
     * ## OPTIONS
     *
     * [--seconds=<seconds>]
     * : Stop after about this long; the next run goes on. Default: 60.
     */
    public function work(array $args, array $o): void
    {
        $done = Stats::work(max(1.0, (float)($o['seconds'] ?? 60)));
        $done === null ? \WP_CLI::error('It failed: the PHP error log says why.') : \WP_CLI::success((string)wp_json_encode($done));
    }

    /**
     * Brings in the figures of another statistics plugin, for the days before Tidesight's own.
     *
     * ## OPTIONS
     *
     * [<plugin>]
     * : koko-analytics, burst-statistics, independent-analytics or wp-statistics. Without it: lists those that have figures.
     */
    public function import(array $args): void
    {
        $site = ['site' => Store::get('site')];
        if (!$args) {
            $found = Import::offers();
            $found ? \WP_CLI\Utils\format_items('table', $found, ['source', 'label', 'first_day', 'last_day']) : \WP_CLI::log('No other statistics plugin has figures here.');
            return;
        }
        $asked = Stats::ask('POST', 'history', $site, ['source' => $args[0]]);
        if (!$asked) {
            \WP_CLI::error(Stats::$refused ?: 'Tidesight did not answer: wp tidesight status says more.');
        }
        do {
            Stats::work(20);
            $job = array_values(array_filter(Stats::ask('GET', 'history', $site)['jobs'] ?? [], function (array $j) use ($asked): bool {
                return $j['id'] === $asked['job'];
            }))[0] ?? ['state' => 'gone', 'error' => 'the import was deleted'];
        } while (in_array($job['state'], ['queued', 'running'], true));
        $job['state'] === 'done' ? \WP_CLI::success(sprintf('%s: %d days, from %s to %s.', $job['label'], $job['days_kept'], $job['kept_from'], $job['kept_to'])) : \WP_CLI::error((string)$job['error']);
    }

    /**
     * Whether everything works: the same checks as Site Health.
     */
    public function status(): void
    {
        $bad = 0;
        foreach (['works', 'secret', 'visits', 'jobs'] as $check) {
            $r = Health::$check();
            $text = $r['label'] . ': ' . trim(wp_strip_all_tags($r['description']));
            $r['status'] === 'good' ? \WP_CLI::success($text) : \WP_CLI::warning($text);
            $bad += $r['status'] === 'critical' ? 1 : 0;
        }
        \WP_CLI::halt($bad);
    }

    /**
     * Prints where the statistics are kept.
     */
    public function path(): void
    {
        \WP_CLI::log(Store::data());
    }
}
