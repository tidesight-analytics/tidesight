<?php
/** The statistics for AI assistants and automations: WordPress's Abilities API, which its MCP adapter publishes. Reading only. */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

final class Abilities
{
    public static function category(): void
    {
        wp_register_ability_category('tidesight', ['label' => __('Website statistics', 'tidesight'), 'description' => __('Visits of this website, recorded by Tidesight.', 'tidesight')]);
    }

    public static function register(): void
    {
        $days = ['type' => 'integer', 'minimum' => 1, 'maximum' => 3650, 'default' => 30, 'description' => 'How many days to count, up to today.'];
        $filters = ['type' => 'array', 'description' => 'Only visits that match all of these.', 'items' => ['type' => 'object', 'required' => ['dim', 'op', 'values'], 'properties' => [
            'dim' => ['type' => 'string', 'description' => 'A dimension, such as page, source, country, device or event.'],
            'op' => ['type' => 'string', 'enum' => ['is', 'is_not', 'contains', 'not_contains', 'starts_with']],
            'values' => ['type' => 'array', 'items' => ['type' => 'string']]]]];
        self::ability('get-overview', __('Get website traffic', 'tidesight'), __('Visitors, visits, pageviews, bounce rate and time per visit of the last days, day by day, and the same number of days before.', 'tidesight'),
            ['days' => $days, 'filters' => $filters], function (array $in): ?array {
                return Stats::about('overview', (int)($in['days'] ?? 30), array_filter(['filters' => $in['filters'] ?? null, 'compare' => 'previous']));
            });
        self::ability('get-breakdown', __('Get a traffic report', 'tidesight'), __('The visits of the last days by page, source, channel, referrer, campaign, country, city, device, browser, os, language, entry, exit, title or event, most frequent first.', 'tidesight'),
            ['dimension' => ['type' => 'string', 'description' => 'What to list: page, source, channel, referrer, campaign, country, region, city, device, browser, os, language, entry, exit, title, event.'], 'days' => $days,
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 20], 'filters' => $filters], function (array $in): ?array {
                return Stats::about('breakdown', (int)($in['days'] ?? 30), array_filter(['dim' => $in['dimension'] ?? '', 'limit' => (int)($in['limit'] ?? 20), 'filters' => $in['filters'] ?? null]));
            }, ['dimension']);
        self::ability('get-realtime', __('Get visitors now', 'tidesight'), __('Who is on the website now: how many visitors in the last half hour, on which pages, from where.', 'tidesight'), [], function (): ?array {
            return Stats::ask('GET', 'realtime', ['site' => Store::get('site')]);
        });
        self::ability('get-goals', __('Get conversions', 'tidesight'), __('How often each goal was reached in the last days, by how many visitors, and the conversion rate.', 'tidesight'), ['days' => $days], function (array $in): ?array {
            return Stats::about('goals', (int)($in['days'] ?? 30));
        });
    }

    private static function ability(string $name, string $label, string $description, array $properties, callable $answer, array $required = []): void
    {
        $input = ['type' => 'object', 'properties' => $properties ?: new \stdClass(), 'additionalProperties' => false, 'default' => []];
        wp_register_ability('tidesight/' . $name, [
            'label' => $label, 'description' => $description, 'category' => 'tidesight', 'input_schema' => $required ? $input + ['required' => $required] : $input, 'output_schema' => ['type' => 'object'],
            'permission_callback' => function (): bool {
                return current_user_can('tidesight_view');
            },
            'execute_callback' => function ($in = []) use ($answer) {
                $got = $answer((array)$in);
                return $got ?? new \WP_Error('tidesight', Stats::$refused ?: __('Tidesight did not answer.', 'tidesight'));
            },
            'meta' => ['annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true], 'show_in_rest' => true, 'public' => true, 'mcp' => ['public' => true]],
        ]);
    }
}
