<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Renders the admin digest.
 *
 * The charts are TABLES with background colours, not images and not SVG. Gmail strips
 * <svg>, Outlook ignores most of CSS, and a chart served as an <img> from our own host is
 * blocked until the reader clicks "show images" — which they will not. A table with a
 * coloured cell is the one bar chart that renders everywhere, including in the dark-mode
 * palette the shell paints.
 *
 * Every block also states the number in text beside the bar. A chart nobody can see must
 * still be readable, and that includes a screen reader.
 */
final class AdminDigestHtml
{
    private const ACCENTS = [
        'openDays' => '#DC2626',
        'late' => '#DC2626', 'timeoff' => '#F59E0B', 'tasks' => '#7C3AED', 'tours' => '#0EA5E9',
        'incidents' => '#DC2626', 'immunisations' => '#F59E0B', 'tickets' => '#64748B',
        // Amber, not red: it is somebody's work to do, not an incident.
        'immunRecords' => '#F59E0B',
        'welcome' => '#16A34A', 'tempGuardians' => '#D97706', 'week' => '#1F6FB2', 'reportCards' => '#7C3AED',
        'emergency' => '#DC2626',
        'newFamilies' => '#16A34A',
        'parentIssues' => '#D97706',
        'refunds' => '#B45309',
    ];

    public static function render(array $s, string $periodLabel): string
    {
        if (! $s) {
            return '<p style="font-size:15px;line-height:1.6;color:#334155;">'
                . 'Nothing needs your attention ' . e($periodLabel) . '. Everything logged is up to date.</p>';
        }

        $html = '<p style="font-size:15px;line-height:1.6;color:#334155;margin:0 0 6px;">'
            . 'Here is what needs a decision or a nudge ' . e($periodLabel) . '.</p>'
            . self::plan($s);

        // The overview bar is the whole digest in one glance: if a director reads only
        // this, they still know where the pressure is today.
        $counts = array_filter([
            'Late pick-ups' => $s['late']['count'] ?? 0,
            'Time off' => $s['timeoff']['count'] ?? 0,
            'Open tasks' => $s['tasks']['count'] ?? 0,
            'Incidents' => $s['incidents']['count'] ?? 0,
            'Support' => $s['tickets']['count'] ?? 0,
            'To invite' => $s['welcome']['count'] ?? 0,
            'No emergency contact' => $s['emergency']['count'] ?? 0,
            'Families joined' => $s['newFamilies']['count'] ?? 0,
            'Refunds' => $s['refunds']['count'] ?? 0,
            'Providers setting up' => $s['onboarding']['count'] ?? 0,
        ]);
        if ($counts) {
            $html .= self::barChart('Where things stand', $counts, '#1F6FB2');
        }

        // First, because it is the only thing here that goes stale within a day.
        $html .= self::section('🚸 Days nobody closed', $s['openDays'] ?? null, 'openDays',
            'Children still showing as signed in, and staff whose hours were closed by the system. '
            . 'Please remind educators to sign children out at pickup and to clock out — attendance, '
            . 'ratio and payroll are all built from these times.');

        $html .= self::scorecard($s['scorecard'] ?? null);

        $html .= self::section('⏰ Late pick-ups awaiting your decision', $s['late'] ?? null, 'late',
            'Approve with a fee, waive, or decline — nothing is charged until you do.');
        $html .= self::onboarding($s['onboarding'] ?? null);
        $html .= self::section('👪 Families who joined', $s['newFamilies'] ?? null, 'newFamilies',
            'New this period. Check each has guardians invited, a room, and the forms you require.');
        $html .= self::section('🚨 Families with no emergency contact', $s['emergency'] ?? null, 'emergency',
            'Nobody to call for these families. The emergency card shows "Not recorded" until one is added.');
        $html .= self::section('🌴 Time off waiting on approval', $s['timeoff'] ?? null, 'timeoff');
        $html .= self::section('📋 Tasks still open', $s['tasks'] ?? null, 'tasks');
        $html .= self::section('🚸 New tour bookings', $s['tours'] ?? null, 'tours');
        $html .= self::section('⚠️ Incidents recorded', $s['incidents'] ?? null, 'incidents');
        /* Before the 'no record' list on purpose: a card somebody has already sent
           is closer to done, and it is the one with a person waiting on the centre. */
        $html .= self::section('📄 Immunization records waiting to be filled in',
            $s['immunRecords'] ?? null, 'immunRecords');
        $html .= self::section('💉 Children with no immunization record', $s['immunisations'] ?? null, 'immunisations');
        $html .= self::section('📅 The week ahead', $s['week'] ?? null, 'week');
        $html .= self::section('🧾 Parents with forms but no family yet', $s['tempGuardians'] ?? null, 'tempGuardians',
            'Forms were sent to these parents before their family was in KiddieTrac. Add the family using the same email to link them (their forms come too), or remove the account in Settings → Notifications → Forms-only parents. Unused accounts are removed automatically after the number of days set in Settings → Notifications → Forms.');
        $html .= self::section('✉️ Families still to invite', $s['welcome'] ?? null, 'welcome',
            'These families have no guardian account yet, so they cannot see anything you post.');
        $html .= self::section('📝 Report cards due', $s['reportCards'] ?? null, 'reportCards',
            'These children leave within the month and have no report card written.');
        $html .= self::section('🗣️ Parent issues waiting', $s['parentIssues'] ?? null, 'parentIssues',
            'Reported by parents in the app and not yet resolved. Open Parent issues to reply or close them.');
        $html .= self::section('🎫 Open support tickets', $s['tickets'] ?? null, 'tickets');
        $html .= self::section('↩️ Refunds issued', $s['refunds'] ?? null, 'refunds',
            ! empty($s['refunds']['total']) ? '$' . number_format((float) $s['refunds']['total'], 2) . ' went back to families. Each one is in Refunds → History with who approved it.' : '');

        // Billing
        if (! empty($s['invoicing'])) {
            $inv = $s['invoicing'];
            $body = '';
            if (! empty($inv['plans'])) {
                $labels = [];
                foreach ($inv['plans'] as $freq => $n) { $labels[ucfirst((string) $freq)] = $n; }
                $body .= self::barChart('Fee plans by billing cycle', $labels, '#16A34A');
            }
            if (! empty($inv['unbilled_families'])) {
                // Counts KiddieTrac AND partner (iLearn) invoices - AdminDigest::invoicing / BilledFamilies (2026-11-25).
                $n = (int) $inv['unbilled_families'];
                $month = (string) ($inv['month'] ?? 'this month');
                $names = array_map(fn ($x) => htmlspecialchars((string) $x, ENT_QUOTES), (array) ($inv['unbilled_names'] ?? []));
                $body .= '<div style="background:#FEF3C7;border:1px solid #FDE68A;border-radius:9px;padding:11px 13px;font-size:13.5px;color:#92400E;margin-top:8px;">'
                    . '<strong>' . $n . ' enrolled famil' . ($n === 1 ? 'y has' : 'ies have') . ' no invoice for ' . htmlspecialchars($month) . ' yet'
                    . (! empty($inv['partner_billing']) ? ' in KiddieTrac or ' . htmlspecialchars((string) $inv['partner_billing']) : '') . '.</strong>'
                    . ($names ? ' ' . implode(', ', $names) . ($n > count($names) ? ' and ' . ($n - count($names)) . ' more' : '') . '.' : '')
                    . (! empty($inv['partner_billing'])
                        ? ' Raise theirs wherever that family is billed.'
                        : ' Worth a bulk run before the cycle closes.')
                    . '</div>';
            }
            if ($body !== '') {
                $html .= self::wrap('💸 Billing', $body);
            }
        }

        // Forms completed, and by whom
        if (! empty($s['forms'])) {
            $f = $s['forms'];
            $body = '<div style="font-size:14px;color:#334155;margin:0 0 8px;"><strong>' . (int) $f['count']
                . '</strong> form' . ($f['count'] === 1 ? '' : 's') . ' completed.</div>';
            if (! empty($f['people'])) {
                $body .= self::barChart('Who completed them', $f['people'], '#0E7C90');
            }
            $html .= self::wrap('🗂️ Forms completed', $body);
        }

        // Educators — the only section that offers advice rather than a list of work.
        if (! empty($s['educators']['rows'])) {
            $body = '';
            foreach ($s['educators']['rows'] as $r) {
                $score = (int) $r['score'];
                $colour = $score < 40 ? '#DC2626' : ($score < 60 ? '#F59E0B' : ($score < 75 ? '#0EA5E9' : '#16A34A'));
                $body .= '<div style="--kt-edge:' . $colour . ';padding:8px 12px;margin-bottom:8px;background:#F8FAFC;border-radius:0 9px 9px 0;">'
                    . '<div style="font-size:14px;font-weight:800;color:#0F172A;">' . e($r['who'])
                    . ' <span style="color:' . $colour . ';">' . $score . '</span></div>'
                    . self::bar($score, 100, $colour)
                    . '<div style="font-size:13px;color:#475569;line-height:1.5;margin-top:5px;">' . e($r['tip']) . '</div></div>';
            }
            $html .= self::wrap('🌱 Educators who could use a hand', $body);
        }

        return $html;
    }

    /**
     * "Where to start" in plain words.
     *
     * A list of eleven sections tells a director everything and suggests nothing. This
     * puts the same information in the order a day is actually worked: the things that
     * block somebody else first, the things with a deadline next, the rest after. It is
     * written from the counts already gathered — no second pass over the database, and
     * nothing asserted that the sections below do not also show.
     */
    private static function plan(array $s): string
    {
        $steps = [];

        // People are waiting on these. Everything else can move; a person cannot.
        if (! empty($s['late']['count'])) {
            $n = (int) $s['late']['count'];
            $steps[] = 'Clear the ' . $n . ' late pick-up' . ($n === 1 ? '' : 's') . ' first — a family cannot be billed, '
                . 'and an educator cannot close their day, until you decide. It is usually a two-minute job.';
        }
        if (! empty($s['timeoff']['count'])) {
            $n = (int) $s['timeoff']['count'];
            $steps[] = 'Then the ' . $n . ' time-off request' . ($n === 1 ? '' : 's') . '. Approving early gives you the room '
                . 'to arrange cover; approving late gives you a gap.';
        }
        // Deadlines that arrive whether or not anyone looks at them.
        if (! empty($s['reportCards']['count'])) {
            $steps[] = 'Write the report cards for the children leaving this month — once they have gone, it is a favour '
                . 'nobody can do properly from memory.';
        }
        if (! empty($s['invoicing']['unbilled_families'])) {
            $n = (int) $s['invoicing']['unbilled_families'];
            $steps[] = ! empty($s['invoicing']['partner_billing'])
                ? 'Invoice the ' . $n . ' enrolled famil' . ($n === 1 ? 'y' : 'ies') . ' with nothing billed for '
                    . ($s['invoicing']['month'] ?? 'this month') . ' in KiddieTrac or ' . $s['invoicing']['partner_billing'] . '.'
                : 'Run the bulk invoices before the cycle closes: ' . $n . ' enrolled famil' . ($n === 1 ? 'y has' : 'ies have')
                    . ' nothing billed for ' . ($s['invoicing']['month'] ?? 'this month') . '.';
        }
        if (! empty($s['welcome']['count'])) {
            $n = (int) $s['welcome']['count'];
            $steps[] = 'Invite the ' . $n . ' famil' . ($n === 1 ? 'y' : 'ies') . ' with no account yet — until they have one, '
                . 'everything your educators post about their child is invisible to them.';
        }
        if (! empty($s['immunisations']['count'])) {
            $steps[] = 'Chase the missing immunization records when you have a quiet moment. It is not urgent today and it is '
                . 'the first thing asked for in an inspection.';
        }
        if (! empty($s['tickets']['count'])) {
            $steps[] = 'Close off the open support tickets, or reply so somebody knows they were heard.';
        }
        if (! empty($s['educators']['rows'])) {
            $first = $s['educators']['rows'][0];
            $steps[] = 'If you have five minutes for one person today, make it ' . e($first['who'])
                . ' — there is a specific suggestion further down.';
        }

        if (! $steps) { return ''; }

        $list = '';
        foreach (array_slice($steps, 0, 5) as $i => $step) {
            $list .= '<tr>'
                . '<td style="padding:5px 10px 5px 0;font-size:14px;font-weight:800;color:#1F6FB2;vertical-align:top;">' . ($i + 1) . '.</td>'
                . '<td style="padding:5px 0;font-size:14px;line-height:1.55;color:#334155;">' . $step . '</td></tr>';
        }

        return '<div class="kt-panel" style="background:#F1F7FB;border:1px solid #CFE3EB;border-radius:11px;padding:14px 16px;margin:14px 0 0;">'
            . '<div style="font-size:14.5px;font-weight:800;color:#0F172A;margin:0 0 6px;">🧭 Where to start</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">'
            . $list . '</table></div>';
    }

    // ── Building blocks ─────────────────────────────────────────────────────

    /**
     * How each educator is doing. A bar for the shape of it, then the numbers behind each
     * score and one piece of advice — a league table without a reason is just a ranking.
     */
    private static function scorecard(?array $data): string
    {
        if (! $data || empty($data['rows'])) { return ''; }

        $bars = [];
        foreach ($data['rows'] as $r) { $bars[$r['who']] = (int) $r['score']; }
        $inner = '<div class="kt-muted" style="font-size:12.5px;color:#64748B;margin:0 0 8px;">'
            . 'Out of 100, from what was recorded this period: observations and care logs (60), '
            . 'clock-outs closed by the educator rather than the system (20), and children at their '
            . 'centre signed out by a person rather than automatically (20). '
            . 'Measured against the busiest educator here, not a fixed target.</div>'
            . self::barChart('', $bars, '#0E7C90');

        $inner .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin-top:10px;">';
        foreach ($data['rows'] as $r) {
            $score = (int) $r['score'];
            $colour = $score >= 85 ? '#166534' : ($score >= 60 ? '#92400E' : '#991B1B');
            $inner .= '<tr>'
                . '<td style="padding:7px 8px 7px 0;font-size:13.5px;font-weight:700;color:#0F172A;vertical-align:top;">'
                . e((string) $r['who'])
                . ' <span style="background:' . $colour . ';color:#fff;border-radius:999px;font-size:11px;padding:1px 7px;">' . $score . '</span></td>'
                . '<td style="padding:7px 0;font-size:12.5px;color:#334155;vertical-align:top;">'
                . '<div class="kt-muted" style="color:#64748B;">' . e((string) $r['detail']) . '</div>'
                . '<div style="margin-top:2px;">' . e((string) $r['tip']) . '</div></td>'
                . '</tr>';
        }
        $inner .= '</table>';

        return '<div class="kt-panel" style="background:#F8FAFC;border:1px solid #E2E8F0;--kt-edge:#0E7C90;'
            . 'border-radius:0 11px 11px 0;padding:14px 16px;margin:16px 0 0;">'
            . '<div style="font-size:14.5px;font-weight:800;color:#0F172A;margin:0 0 8px;">📊 How your educators are doing'
            . ' <span style="background:#0E7C90;color:#fff;border-radius:999px;font-size:11.5px;padding:1px 8px;margin-left:4px;">'
            . (int) $data['count'] . '</span></div>'
            . $inner . '</div>';
    }

    /** New providers: one card each, "they still need to" beside "you still need to". */
    private static function onboarding(?array $data): string
    {
        if (empty($data['cards'])) return '';
        $list = function (array $items, string $colour) {
            if (! $items) return '<div style="font-size:13px;color:#16A34A;">✓ Nothing outstanding</div>';
            $h = '';
            foreach ($items as $i) {
                $h .= '<div style="font-size:13px;line-height:1.5;color:#334155;padding:1px 0;"><span style="color:' . $colour . ';font-weight:800;">•</span> ' . e($i) . '</div>';
            }
            return $h;
        };
        $body = '<div style="font-size:13.5px;color:#475569;line-height:1.5;margin:0 0 10px;">Providers added in the last '
            . \App\Support\AdminDigest::NEW_DAYS . ' days, or whose centre is still being set up. Each drops off this list once everything is done.</div>';
        foreach ($data['cards'] as $c) {
            $body .= '<div style="border:1px solid #E2E8F0;--kt-edge:#0E7C90;border-radius:0 10px 10px 0;padding:10px 12px;margin-bottom:9px;background:#FFFFFF;">'
                . '<div style="font-size:14.5px;font-weight:800;color:#0F172A;">' . e($c['who'])
                . ' <span style="font-weight:600;font-size:12.5px;color:#64748B;">· ' . e($c['where']) . ' · ' . e($c['since']) . '</span></div>'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:6px;"><tr>'
                . ($c['provider'] || ! $c['office'] ? '<td valign="top" style="width:50%;padding-right:10px;"><div style="font-size:11px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:#B45309;margin-bottom:3px;">They still need to</div>'
                    . $list($c['provider'], '#B45309') . '</td>' : '')
                . '<td valign="top"><div style="font-size:11px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:#1F6FB2;margin-bottom:3px;">You still need to</div>'
                . $list($c['office'], '#1F6FB2') . '</td>'
                . '</tr></table></div>';
        }
        if ((int) ($data['count'] ?? 0) > count($data['cards'])) {
            $body .= '<div style="font-size:12.5px;color:#64748B;">…and ' . ((int) $data['count'] - count($data['cards'])) . ' more.</div>';
        }

        return self::wrap('🧩 New providers still setting up', $body);
    }

    private static function wrap(string $title, string $inner): string
    {
        return '<div class="kt-panel" style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:11px;padding:14px 16px;margin:16px 0 0;">'
            . '<div style="font-size:14.5px;font-weight:800;color:#0F172A;margin:0 0 8px;">' . e($title) . '</div>'
            . $inner . '</div>';
    }

    private static function section(string $title, ?array $data, string $key, string $blurb = ''): string
    {
        // Nothing outstanding means the section is not printed at all — a row of zeroes
        // teaches people to skim past the sections that do matter.
        if (! $data || empty($data['rows'])) { return ''; }
        $accent = self::ACCENTS[$key] ?? '#1F6FB2';

        $inner = '';
        if ($blurb !== '') {
            $inner .= '<div class="kt-muted" style="font-size:12.5px;color:#64748B;margin:0 0 8px;">' . e($blurb) . '</div>';
        }
        /* No white-space:nowrap on these cells (2026-09-28). The name and the detail were
           both unbreakable, and a detail like "sent by Stephanie Juffs 4 days ago · 11
           ticks to confirm" is ~390px on its own — wider than a phone gives the card. The
           table then pushed the whole email past the screen, the 620px banner stopped
           short of the card, and Outlook's dark mode painted the gap purple. */
        $inner .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">';
        foreach ($data['rows'] as $r) {
            $inner .= '<tr>'
                . '<td style="padding:5px 8px 5px 0;font-size:13.5px;color:#0F172A;font-weight:700;vertical-align:top;">' . e((string) $r['who']) . '</td>'
                . '<td style="padding:5px 8px;font-size:13.5px;color:#334155;vertical-align:top;">' . e((string) $r['what']) . '</td>'
                . '<td class="kt-muted" style="padding:5px 0;font-size:12.5px;color:#64748B;text-align:right;vertical-align:top;">' . e((string) $r['detail']) . '</td>'
                . '</tr>';
        }
        $inner .= '</table>';

        $count = (int) ($data['count'] ?? count($data['rows']));
        $shown = count($data['rows']);
        if ($count > $shown) {
            $inner .= '<div class="kt-muted" style="font-size:12.5px;color:#64748B;margin-top:6px;">and ' . ($count - $shown) . ' more.</div>';
        }

        return '<div class="kt-panel" style="background:#F8FAFC;border:1px solid #E2E8F0;--kt-edge:' . $accent . ';border-radius:0 11px 11px 0;padding:14px 16px;margin:16px 0 0;">'
            . '<div style="font-size:14.5px;font-weight:800;color:#0F172A;margin:0 0 8px;">' . e($title)
            . ' <span style="background:' . $accent . ';color:#fff;border-radius:999px;font-size:11.5px;padding:1px 8px;margin-left:4px;">' . $count . '</span></div>'
            . $inner . '</div>';
    }

    /** One bar. A table cell with a background is the only chart primitive email agrees on. */
    private static function bar(float $value, float $max, string $colour): string
    {
        $pct = $max > 0 ? max(2, min(100, round($value / $max * 100))) : 2;
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin-top:3px;">'
            . '<tr><td style="background:#E2E8F0;border-radius:5px;padding:0;">'
            . '<table role="presentation" width="' . $pct . '%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">'
            . '<tr><td style="background:' . $colour . ';height:8px;line-height:8px;font-size:0;border-radius:5px;">&nbsp;</td></tr>'
            . '</table></td></tr></table>';
    }

    /** @param array<string,int|float> $data */
    private static function barChart(string $title, array $data, string $colour): string
    {
        if (! $data) { return ''; }
        $max = max(array_map('floatval', $data)) ?: 1;
        $rows = '';
        foreach ($data as $label => $value) {
            $rows .= '<tr>'
                . '<td style="padding:4px 10px 4px 0;font-size:12.5px;color:#334155;white-space:nowrap;width:38%;">' . e((string) $label) . '</td>'
                . '<td style="padding:4px 0;width:52%;">' . self::bar((float) $value, (float) $max, $colour) . '</td>'
                // The number in text beside the bar: a chart that does not render must
                // still be readable, and that includes to a screen reader.
                . '<td style="padding:4px 0 4px 8px;font-size:13px;font-weight:800;color:#0F172A;text-align:right;white-space:nowrap;">' . (int) $value . '</td>'
                . '</tr>';
        }
        return '<div style="margin:14px 0 0;">'
            . '<div class="kt-muted" style="font-size:11px;font-weight:800;letter-spacing:.8px;color:#64748B;text-transform:uppercase;margin:0 0 4px;">' . e($title) . '</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">' . $rows . '</table></div>';
    }
}
