<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * MONTHLY "REVIEW AND ISSUE EDUCATOR AWARDS" REMINDER (2026-12-02, Anthony: "remind admin/directors to review educator
 * awards and issue award - list out all educators and who is the top for the month - make this a setting to turn this
 * notification on or off in the portal somewhere in settings").
 *
 * On the first weekday of each month at 9:00 AM (agency time), for the month that just ended:
 *   - agency admins: every educator, home visitor and director in the agency, ranked by points, the top one named;
 *   - centre directors: the educators and home visitors at their own centres (the people they may award).
 * A bell notice + push and an email with a "Review and issue awards" button (Educator rewards, on that month).
 *
 * The switch: Settings -> Educator awards -> Rewards -> "Monthly reminder to review and issue awards"
 * (agencies.settings.educator_points.review_reminder, on by default). Each person can also mute it for themselves:
 * Settings -> Notifications -> "Educator award reminders" (StaffNotifyPrefs topic staff_awards, bell type award_reminder).
 * Once per agency per month (agencies.settings.award_reminder_sent = 'YYYY-MM'); never backfills; test agencies never.
 */
final class AwardReminder
{
    public const SENT_KEY = 'award_reminder_sent';
    private const HOUR = 9;
    /** The first month reminded about (sent in January 2027). */
    private const FIRST_MONTH = '2026-12';

    /** The moment this month's reminder is due: the first weekday, 9:00 AM agency time. */
    public static function dueAt(int $agencyId, ?Carbon $now = null): Carbon
    {
        $now = ($now ?: now())->copy()->setTimezone(AgencyTime::tz($agencyId));
        $d = $now->copy()->startOfMonth();
        while ($d->isWeekend()) {
            $d->addDay();
        }

        return $d->setTime(self::HOUR, 0);
    }

    /** The month the reminder covers: the one that just ended. */
    public static function month(int $agencyId, ?Carbon $now = null): string
    {
        return ($now ?: now())->copy()->setTimezone(AgencyTime::tz($agencyId))->startOfMonth()->subMonth()->format('Y-m');
    }

    /** One agency's pass. $force: ignore the due moment (still once a month). $dry: say who, send nothing. */
    public static function runAgency(int $agencyId, bool $dry = false, bool $force = false, ?Carbon $now = null): array
    {
        $out = ['agency' => $agencyId];
        // Educator awards is a plan feature: an agency without it gets no reminder about it (2026-12-03, ticket #434).
        if (\App\Support\Features::skips($agencyId, 'awards', 'award reminder')) {
            return $out + ['skipped' => 'feature off'];
        }
        $cfg = EducatorPoints::settings($agencyId);
        if (! $cfg['enabled'] || ! $cfg['review_reminder']) {
            return $out + ['skipped' => 'off'];
        }
        $month = self::month($agencyId, $now);
        $out['month'] = $month;
        if (! $force && ($now ?: now())->lt(self::dueAt($agencyId, $now))) {
            return $out + ['skipped' => 'not yet'];
        }
        // Never a late catch-up: switched on (or deployed) after the moment, the next one is next month's. The 3 days
        // cover a scheduler that was down on the day. The feature started 2026-12-02, after December's moment.
        if (! $force && (($now ?: now())->gt(self::dueAt($agencyId, $now)->addDays(3)) || $month < self::FIRST_MONTH)) {
            return $out + ['skipped' => 'missed window'];
        }
        $s = json_decode((string) DB::table('agencies')->where('id', $agencyId)->value('settings'), true) ?: [];
        if (($s[self::SENT_KEY] ?? '') === $month && ! $dry) {
            return $out + ['skipped' => 'already sent'];
        }
        if (! $dry && TestAgency::skips($agencyId, 'award reminder')) {
            self::mark($agencyId, $month);

            return $out + ['skipped' => 'test agency'];
        }

        $all = self::ranked($agencyId, $month, null);
        $sent = [];
        foreach (self::recipients($agencyId) as $p) {
            $rows = $p['centres'] === null ? $all : self::ranked($agencyId, $month, $p['centres'], true);
            if (! $rows) {
                continue;
            }
            $sent[] = ['user' => $p['id'], 'role' => $p['role'], 'people' => count($rows), 'top' => $rows[0]['name']];
            if (! $dry) {
                self::tell($agencyId, $month, $p, $rows);
            }
        }
        if (! $dry) {
            self::mark($agencyId, $month);
        }

        return $out + ['told' => $sent];
    }

    /**
     * The month's people, most points first: [user_id, name ("Natasha S."), role, points]. $centres: only those centres'
     * people; $awardable: educators and home visitors only (what a director may award).
     */
    public static function ranked(int $agencyId, string $month, ?array $centres, bool $awardable = false): array
    {
        $earners = EducatorPoints::earners($agencyId, $centres);
        if ($awardable) {
            $earners = array_filter($earners, fn ($e) => in_array($e['role'], ['educator', 'home_visitor'], true));
        }
        if (! $earners) {
            return [];
        }
        $rows = [];
        foreach (EducatorPoints::compute($agencyId, $month, $earners) as $id => $r) {
            $rows[] = ['user_id' => (int) $id, 'name' => self::short((string) $r['name']), 'role' => (string) $r['role'], 'points' => (int) $r['total']];
        }
        usort($rows, fn ($a, $b) => $b['points'] <=> $a['points'] ?: strcmp($a['name'], $b['name']));

        return $rows;
    }

    /** Agency admins (centres null = everyone) and centre directors (their centres). People only, one row each. */
    public static function recipients(int $agencyId): array
    {
        $isPerson = fn ($e) => $e && filter_var($e, FILTER_VALIDATE_EMAIL) && ! preg_match('/^(noreply|no-reply)@|integration\+|@kiddietrac\.(com|ca)$/i', $e);
        $rows = DB::table('role_assignments as ra')->join('users as u', 'u.id', '=', 'ra.user_id')
            ->where('ra.agency_id', $agencyId)->where('ra.active', 1)->whereIn('ra.role', ['agency_admin', 'centre_director'])
            ->whereNull('u.deleted_at')->whereNotIn('u.status', Audience::OFF_STATUSES)
            ->get(['u.id', 'u.first_name', 'u.email', 'ra.role', 'ra.centre_id']);
        $out = [];
        foreach ($rows as $r) {
            if (! $isPerson((string) $r->email)) {
                continue;
            }
            $id = (int) $r->id;
            $p = $out[$id] ?? ['id' => $id, 'first' => trim((string) $r->first_name), 'email' => strtolower(trim((string) $r->email)), 'role' => $r->role, 'centres' => []];
            if ($r->role === 'agency_admin') {
                $p['role'] = 'agency_admin';
                $p['centres'] = null;   // the whole agency
            } elseif (is_array($p['centres']) && $r->centre_id) {
                $p['centres'][] = (int) $r->centre_id;
            }
            $out[$id] = $p;
        }

        return array_values(array_filter($out, fn ($p) => $p['centres'] === null || $p['centres']));
    }

    private static function tell(int $agencyId, string $month, array $p, array $rows): void
    {
        $label = Carbon::parse($month . '-01')->format('F Y');
        $top = $rows[0];
        $hasPoints = $top['points'] > 0;
        $link = '#educator-rewards?month=' . $month;
        $title = '🏅 Time to review ' . Carbon::parse($month . '-01')->format('F') . '\'s educator awards';
        $body = ($hasPoints ? 'Top educator: ' . $top['name'] . ' (' . number_format($top['points']) . ' pts). ' : 'No points were logged last month. ')
            . count($rows) . ' ' . (count($rows) === 1 ? 'person' : 'people') . ' to review. Issue awards in Educator rewards.';

        // Bell + push (Notify::write rings the phone; StaffNotifyPrefs staff_awards can mute it per person).
        try {
            Notify::write(['user_id' => $p['id'], 'type' => 'award_reminder', 'title' => $title, 'body' => $body,
                'data' => json_encode(['link' => $link, 'month' => $month])]);
        } catch (\Throwable $e) {
            report($e);
        }

        if (Suppression::isUser($p['id']) || ! StaffNotifyPrefs::wants($p['id'], 'staff_awards', 'email', $agencyId)) {
            return;
        }
        [$subject, $html] = self::email($agencyId, $month, $p, $rows);
        try {
            \App\Services\AgencyMailer::forAgency($agencyId)->html($html, function ($msg) use ($p, $subject) {
                $msg->to($p['email'], $p['first'] ?: null)->subject($subject);
            });
        } catch (\Throwable $ex) {
            Log::warning('award reminder email failed', ['user' => $p['id'], 'error' => $ex->getMessage()]);
        }
    }

    /** The email: [subject, html]. Built apart from sending so it can be previewed. */
    public static function email(int $agencyId, string $month, array $p, array $rows): array
    {
        $label = Carbon::parse($month . '-01')->format('F Y');
        $top = $rows[0];
        $hasPoints = $top['points'] > 0;
        $link = '#educator-rewards?month=' . $month;
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $F = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;";
        $roleLabel = ['educator' => 'Educator', 'home_visitor' => 'Home visitor', 'centre_director' => 'Director'];
        $list = '';
        foreach ($rows as $i => $r) {
            $isTop = $i === 0 && $hasPoints;
            $list .= '<tr>'   // no row fill: a light fill under dark-mode text was unreadable; the top one is 🏆 + bold + a gold edge
                . '<td width="34" style="padding:9px 0 9px 12px;border-bottom:1px solid #E2E8F0;' . ($isTop ? 'border-left:4px solid #F59E0B;' : '') . $F . 'font-size:13px;color:#64748B;">' . ($isTop ? '🏆' : ($i + 1)) . '</td>'
                . '<td style="padding:9px 8px;border-bottom:1px solid #E2E8F0;' . $F . 'font-size:14px;color:#0F172A;' . ($isTop ? 'font-weight:800;' : '') . '">' . $e($r['name'])
                . '<span style="color:#64748B;font-weight:400;font-size:12px;"> · ' . $e($roleLabel[$r['role']] ?? 'Staff') . '</span></td>'
                . '<td align="right" style="padding:9px 12px;border-bottom:1px solid #E2E8F0;' . $F . 'font-size:14px;font-weight:700;color:#0F172A;white-space:nowrap;">' . number_format($r['points']) . ' pts</td></tr>';
        }
        $intro = $hasPoints
            ? 'Last month\'s educator points are in. <strong>' . $e($top['name']) . '</strong> earned the most, with <strong>' . number_format($top['points']) . ' points</strong>.'
            : 'Last month\'s educator points are in, but no points were logged.';
        $who = $p['centres'] === null ? 'everyone in your agency' : 'the educators and home visitors at your centre' . (count($p['centres']) > 1 ? 's' : '');
        $btn = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:18px 0 6px;"><tr><td class="kt-btn" bgcolor="#13708A" style="background:#13708A;border-radius:12px;">'
            . '<a class="kt-btn" href="https://app.kiddietrac.com/dashboard.html' . $e($link) . '" style="display:inline-block;padding:13px 26px;' . $F . 'font-size:15px;font-weight:800;color:#FFFFFF;text-decoration:none;border-radius:12px;">Review and issue awards →</a></td></tr></table>';
        $html = \App\Services\EmailTemplate::wrap($agencyId,
            '<div style="' . $F . 'font-size:15px;line-height:1.6;color:#334155;">Hi ' . $e($p['first'] ?: 'there') . ',<br>' . $intro
            . ' Here is ' . $e($who) . ' for <strong>' . $e($label) . '</strong>, most points first. Give a bonus, a gift card, or just a certificate of appreciation.</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="kt-panel" style="margin:16px 0 0;border:1px solid #E2E8F0;border-radius:12px;background:#FFFFFF;">' . $list . '</table>'
            . $btn
            . '<div style="' . $F . 'font-size:12.5px;color:#64748B;">An agency admin can turn this monthly reminder off in Settings → Educator awards. You can mute it for yourself in Settings → Notifications.</div>',
            ['eyebrow' => 'EDUCATOR AWARDS', 'title' => 'Review ' . $label . '\'s awards', 'subtitle' => $hasPoints ? 'Top educator: ' . $top['name'] : $label,
             'preheader' => $hasPoints ? $top['name'] . ' earned the most points in ' . $label . '. Review and issue awards.' : 'Review and issue awards for ' . $label . '.']);

        return ['Time to review ' . $label . '\'s educator awards', $html];
    }

    /** "Natasha Satnarine" -> "Natasha S." */
    public static function short(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $first = $parts[0] ?? '';
        $last = count($parts) > 1 ? end($parts) : '';

        return trim($first . ($last !== '' ? ' ' . mb_strtoupper(mb_substr($last, 0, 1)) . '.' : '')) ?: 'Staff member';
    }

    private static function mark(int $agencyId, string $month): void
    {
        DB::transaction(function () use ($agencyId, $month) {
            $raw = DB::table('agencies')->where('id', $agencyId)->lockForUpdate()->value('settings');
            $s = $raw ? (json_decode((string) $raw, true) ?: []) : [];
            $s[self::SENT_KEY] = $month;
            DB::table('agencies')->where('id', $agencyId)->update(['settings' => json_encode($s)]);
        });
    }
}
