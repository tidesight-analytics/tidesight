<?php
/** The report by email, and the message when visits stop arriving. */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

final class Report
{
    /** Called every hour. */
    public static function turn(): void
    {
        $every = Store::get('report');
        if ($every === 'never') {
            return;
        }
        $now = current_datetime();
        $due = $every === 'monthly' ? $now->format('j') === '1' : $now->format('N') === '1';
        $period = $every . $now->format($every === 'monthly' ? 'Y-m' : 'o-W');
        if ($due && (int)$now->format('G') >= 7 && get_option('tidesight_reported') !== $period) {
            update_option('tidesight_reported', $period, false); // first: a mail server that hangs must not make a hundred of them
            self::send($every);
        }
        $silent = Health::silent();
        if ($silent && !get_option('tidesight_silent')) {
            update_option('tidesight_silent', time(), false);
            /* translators: %s: the website's name */
            wp_mail(self::to(), sprintf(__('%s: no visits are arriving', 'tidesight'), self::name()), $silent . "\n\n" . admin_url('site-health.php'));
        } elseif (!$silent) {
            delete_option('tidesight_silent');
        }
    }

    private static function to(): array
    {
        return preg_split('/[\s,;]+/', (string)(Store::get('report_to') ?: get_option('admin_email')), -1, PREG_SPLIT_NO_EMPTY);
    }

    private static function name(): string
    {
        return wp_specialchars_decode((string)get_bloginfo('name'), ENT_QUOTES);
    }

    public static function send(string $every, string $to = ''): bool
    {
        $today = current_datetime()->setTime(0, 0);
        list($from, $end) = $every === 'monthly' ? [$today->modify('first day of last month'), $today->modify('last day of last month')] : [$today->modify('-7 days'), $today->modify('-1 day')];
        $range = ['site' => Store::get('site'), 'from' => $from->format('Y-m-d'), 'to' => $end->format('Y-m-d')];
        $o = Stats::ask('GET', 'overview', $range + ['compare' => 'previous']);
        if ($o === null) {
            return false;
        }
        $lists = [];
        $titles = Posts::titles();
        foreach (['page' => ['pageviews', __('Pages', 'tidesight')], 'source' => ['visitors', __('Sources', 'tidesight')], 'country' => ['visitors', __('Countries', 'tidesight')]] as $dim => $l) {
            $rows = Stats::ask('GET', 'breakdown', $range + ['dim' => $dim, 'limit' => 7])['rows'] ?? [];
            $rows = array_values(array_filter($rows, function ($r) {
                return $r['value'] !== '(none)' && $r['value'] !== null;
            }));
            if ($rows) {
                $lists[$l[1]] = [$l[0] === 'pageviews' ? __('Views', 'tidesight') : __('Visitors', 'tidesight'), array_map(function ($r) use ($l, $dim, $titles) {
                    $value = rawurldecode((string)$r['value']);
                    if ($dim === 'page') {
                        $value = $titles[$value] ?? $value;
                    } elseif ($dim === 'country' && class_exists('Locale')) { // FR: France
                        $value = \Locale::getDisplayRegion('-' . $value, get_locale()) ?: $value;
                    }
                    return [$value === '(direct)' ? __('Direct', 'tidesight') : $value, (int)$r[$l[0]]];
                }, $rows)];
            }
        }
        $goals = Stats::ask('GET', 'goals', $range)['goals'] ?? [];
        $reached = [];
        foreach ($goals as $g) {
            if (!empty($g['conversions'])) {
                $reached[] = [(string)$g['name'], (int)$g['conversions']];
            }
        }
        if ($reached) {
            $lists[__('Goals', 'tidesight')] = [__('Visits', 'tidesight'), $reached];
        }
        $t = $o['totals'];
        $b = $o['compare']['totals'] ?? [];
        $dates = wp_date(get_option('date_format'), $from->getTimestamp()) . ' – ' . wp_date(get_option('date_format'), $end->getTimestamp());
        /* translators: 1: the number of visitors, 2: the website's name */
        $subject = sprintf(__('%1$s visitors on %2$s', 'tidesight'), number_format_i18n((int)$t['visitors']), self::name());
        $html = self::html($dates . ', ' . ($every === 'monthly' ? __('compared with the same number of days before', 'tidesight') : __('compared with the 7 days before', 'tidesight')), $t, $b, $lists);
        return (bool)wp_mail($to !== '' ? [$to] : self::to(), $subject, $html, ['Content-Type: text/html; charset=UTF-8']);
    }

    private static function html(string $dates, array $t, array $b, array $lists): string
    {
        $soft = 'color:#646970;font-size:13px';
        $tile = function (string $label, string $value, $now, $before) use ($soft): string {
            $change = '';
            if ($before) {
                $p = (int)round(($now - $before) / $before * 100);
                $change = '<div style="font-size:13px;color:' . ($p >= 0 ? '#00733c' : '#b32d2e') . '">' . ($p >= 0 ? '+' : '&minus;') . abs($p) . '&nbsp;%</div>';
            }
            return '<td style="padding:0 24px 0 0;vertical-align:top"><div style="font-size:26px;font-weight:600;line-height:1.2">' . esc_html($value) . '</div><div style="' . $soft . '">' . esc_html($label) . '</div>' . $change . '</td>';
        };
        $s = (int)round(($t['avg_duration'] ?? 0) / 1000);
        $out = '<div style="font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#1d2327;max-width:560px;margin:0 auto;padding:24px 16px">'
            . '<h1 style="font-size:20px;margin:0 0 2px">' . esc_html(self::name()) . '</h1><p style="margin:0 0 20px;' . $soft . '">' . esc_html($dates) . '</p><table role="presentation" cellspacing="0" cellpadding="0"><tr>'
            . $tile(__('Visitors', 'tidesight'), number_format_i18n((int)$t['visitors']), $t['visitors'], $b['visitors'] ?? 0)
            . $tile(__('Views', 'tidesight'), number_format_i18n((int)$t['pageviews']), $t['pageviews'], $b['pageviews'] ?? 0)
            . $tile(__('Time per visit', 'tidesight'), intdiv($s, 60) . ':' . str_pad((string)($s % 60), 2, '0', STR_PAD_LEFT), $t['avg_duration'] ?? 0, $b['avg_duration'] ?? 0) . '</tr></table>';
        foreach ($lists as $title => $list) {
            $out .= '<table width="100%" cellspacing="0" cellpadding="0" style="font-size:14px;margin:26px 0 0"><tr><th align="left" style="padding:0 0 6px">' . esc_html($title)
                . '</th><th align="right" style="padding:0 0 6px;font-weight:400;' . $soft . '">' . esc_html($list[0]) . '</th></tr>';
            foreach ($list[1] as $r) {
                $out .= '<tr><td style="padding:5px 12px 5px 0;border-top:1px solid #f0f0f1;word-break:break-word">' . esc_html($r[0]) . '</td><td align="right" style="padding:5px 0;border-top:1px solid #f0f0f1">'
                    . esc_html(number_format_i18n($r[1])) . '</td></tr>';
            }
            $out .= '</table>';
        }
        return $out . '<p style="margin:26px 0 0"><a href="' . esc_url(Page::url()) . '" style="background:#2271b1;color:#fff;text-decoration:none;padding:9px 16px;border-radius:3px;display:inline-block">' . esc_html__('All statistics', 'tidesight')
            . '</a></p><p style="margin:22px 0 0;' . $soft . '">' . wp_kses_post(sprintf(/* translators: %s: a link's address */ __('Sent by Tidesight on your website. <a href="%s">Change or stop these emails</a>.', 'tidesight'), esc_url(admin_url('admin.php?page=tidesight-settings')))) . '</p></div>';
    }
}
