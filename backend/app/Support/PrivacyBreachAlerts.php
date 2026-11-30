<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\EmailTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * TELL KIDDIETRAC'S PRIVACY TEAM ABOUT A PRIVACY BREACH (2026-11-06; PLATFORM ONLY since 2026-11-29).
 *
 * 2026-11-29, Anthony: "move the privacy breaches section to platform and only super admins have access to this
 * section". The register lives on Platform -> Privacy breaches (platform admins only); agency admins and directors
 * can only REPORT a breach (POST compliance/privacy-breaches/report) and never see a record afterwards. So every
 * alert goes to PLATFORM ADMINS ONLY (minus anyone muted on the platform alert settings) plus the platform's extra
 * addresses. No agency admin or director is ever emailed, belled or pushed about a breach any more.
 *   - when: a breach is recorded (on the platform or reported by an agency); the real-risk-of-significant-harm
 *     decision becomes Yes; it is reported to the Commissioner; it is closed; and a daily digest of overdue breaches
 *     across every agency (privacy:breach-reminders) at the platform's hour, Toronto time;
 *   - what: a SUMMARY only - agency, reference, title, centre, dates, status, what is still to do, and a link.
 *     Never what happened, who received it or the information involved: email is less protected than the portal.
 * Each alert is an email plus a bell row, which also rings their phone (Notify::write pushes every row).
 * The person who made the change is not told about their own change.
 * TEST AGENCIES SEND NOTHING (TestAgency::skips): a breach row in a test agency alerts nobody.
 *
 * The old per-agency settings (agencies.settings.privacy_breach_alerts) are kept untouched and no longer drive
 * breach alerts; settings() still reads them because App\Support\PrivacyRequestAlerts uses their 'muted' list and
 * 'reminder_hour' (privacy requests did not move).
 *
 * TESTS: set PrivacyBreachAlerts::$redirect = ['user_id' => .., 'email' => ..] and everything goes to that one person
 * only, subject "[TEST]"; with 'hold' => true the emails wait in $outbox (send them after a rolled-back test);
 * user_id 0 writes no bell row.
 */
final class PrivacyBreachAlerts
{
    /** PlatformSettings key for the platform alert settings (JSON). */
    public const PLATFORM_KEY = 'privacy.breach_alerts';

    /** The digest's clock: one platform, one time zone. */
    public const PLATFORM_TZ = 'America/Toronto';

    /**
     * Platform -> Privacy breaches -> Alert settings (2026-11-29).
     *   muted          - platform admins left out by name
     *   extra_emails   - up to 5 more addresses (a privacy officer or outside advisor): the summary email only,
     *                    no bell and no link, since they cannot open the register
     *   email / bell   - the channels (bell = the in-app row + the phone push)
     *   events         - which moments alert; reminders + reminder_hour (Toronto) + overdue_days drive the digest
     */
    public const PLATFORM_DEFAULTS = [
        'muted' => [],
        'extra_emails' => [],
        'email' => true,
        'bell' => true,
        'events' => ['recorded' => true, 'risk' => true, 'reported' => true, 'closed' => true],
        'reminders' => true,
        'reminder_hour' => 8,
        'overdue_days' => 7,
    ];

    /** The retired per-agency defaults - read only for PrivacyRequestAlerts (muted, reminder_hour). */
    public const DEFAULTS = [
        'platform' => true,
        'admins' => false,
        'directors' => false,
        'muted' => [],
        'extra_emails' => [],
        'email' => true,
        'bell' => true,
        'events' => ['recorded' => true, 'risk' => true, 'reported' => true, 'closed' => true],
        'reminders' => true,
        'reminder_hour' => 8,
        'overdue_days' => 7,
    ];

    /** LEGACY per-agency settings, never written any more. Privacy requests still read muted + reminder_hour. */
    public static function settings(int $agencyId): array
    {
        $raw = DB::table('agencies')->where('id', $agencyId)->value('settings');
        $all = is_string($raw) ? (json_decode($raw, true) ?: []) : (array) $raw;
        $s = array_replace_recursive(self::DEFAULTS, (array) ($all['privacy_breach_alerts'] ?? []));
        $out = [];
        foreach (['platform', 'admins', 'directors', 'email', 'bell', 'reminders'] as $k) $out[$k] = (bool) $s[$k];
        foreach (array_keys(self::DEFAULTS['events']) as $k) $out['events'][$k] = (bool) ($s['events'][$k] ?? true);
        $out['muted'] = array_values(array_unique(array_filter(array_map('intval', (array) $s['muted']))));
        $out['extra_emails'] = [];
        $out['reminder_hour'] = max(0, min(23, (int) $s['reminder_hour']));
        $out['overdue_days'] = max(1, min(30, (int) $s['overdue_days']));

        return $out;
    }

    /** The platform alert settings. */
    public static function platformSettings(): array
    {
        $raw = json_decode((string) PlatformSettings::get(self::PLATFORM_KEY, ''), true);

        return self::clean(array_replace_recursive(self::PLATFORM_DEFAULTS, is_array($raw) ? $raw : []));
    }

    public static function savePlatform(array $in): array
    {
        $cur = self::platformSettings();
        // Lists are replaced, not merged by index.
        foreach (['muted', 'extra_emails'] as $k) if (array_key_exists($k, $in)) $cur[$k] = [];
        PlatformSettings::set(self::PLATFORM_KEY, json_encode(self::clean(array_replace_recursive($cur, $in))));

        return self::platformSettings();
    }

    private static function clean(array $s): array
    {
        $out = [];
        foreach (['email', 'bell', 'reminders'] as $k) $out[$k] = (bool) $s[$k];
        foreach (array_keys(self::PLATFORM_DEFAULTS['events']) as $k) $out['events'][$k] = (bool) ($s['events'][$k] ?? true);
        $out['muted'] = array_values(array_unique(array_filter(array_map('intval', (array) $s['muted']))));
        $mails = array_map(fn ($e) => mb_strtolower(trim((string) $e)), (array) $s['extra_emails']);
        $out['extra_emails'] = array_slice(array_values(array_unique(array_filter($mails, fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL)))), 0, 5);
        $out['reminder_hour'] = max(0, min(23, (int) $s['reminder_hour']));
        $out['overdue_days'] = max(1, min(30, (int) $s['overdue_days']));

        return $out;
    }

    /**
     * Agency admins and directors of one agency: [['user_id','name','admin','centres']]. NOT an alert list any more -
     * App\Support\PrivacyRequestAlerts uses it (admins only) for the privacy request digest.
     */
    public static function eligible(int $agencyId): array
    {
        $names = DB::table('centres')->where('agency_id', $agencyId)->pluck('name', 'id')->all();
        $out = [];
        foreach (self::rows($agencyId) as $r) {
            $id = (int) $r->id;
            $out[$id] = $out[$id] ?? ['user_id' => $id, 'name' => trim($r->first_name . ' ' . mb_substr((string) $r->last_name, 0, 1) . ($r->last_name ? '.' : '')),
                'admin' => false, 'centres' => []];
            if ((string) $r->role === 'agency_admin') $out[$id]['admin'] = true;
            elseif ($r->centre_id) $out[$id]['centres'][] = (string) ($names[$r->centre_id] ?? 'A centre');
            else $out[$id]['centres'][] = 'All centres';
        }
        uasort($out, fn ($a, $b) => [$b['admin'], $a['name']] <=> [$a['admin'], $b['name']]);

        return array_values($out);
    }

    /** The admin and director role rows of real, active people (privacy requests). */
    private static function rows(int $agencyId)
    {
        $rows = DB::table('role_assignments as r')->join('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.agency_id', $agencyId)->where('r.active', 1)
            ->whereIn('r.role', ['agency_admin', 'centre_director'])
            ->whereNull('u.deleted_at')
            ->whereNotIn('u.status', ['invited', 'not_invited', 'deactivated', 'suspended'])
            ->get(['u.id', 'u.first_name', 'u.last_name', 'u.email', 'r.role', 'r.centre_id'])
            // Service accounts (the iLearn integration login and the like) are not people.
            ->reject(fn ($r) => preg_match('/^(integration|noreply|no-reply|system|api)[+@]/i', (string) $r->email));
        if (PublicDemo::isAgency($agencyId)) $rows = $rows->filter(fn ($r) => PublicDemo::isUser((int) $r->id));

        return $rows;
    }

    /** Every active platform admin (the alert settings' people list): [['user_id','name']]. */
    public static function platformPeople(): array
    {
        return DB::table('role_assignments as r')->join('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.role', 'platform_admin')->where('r.active', 1)->whereNull('u.deleted_at')
            ->whereNotIn('u.status', ['invited', 'not_invited', 'deactivated', 'suspended'])
            ->orderBy('u.first_name')->get(['u.id', 'u.first_name', 'u.last_name'])->unique('id')
            ->map(fn ($r) => ['user_id' => (int) $r->id, 'name' => trim($r->first_name . ' ' . mb_substr((string) $r->last_name, 0, 1) . ($r->last_name ? '.' : ''))])
            ->values()->all();
    }

    public static ?array $redirect = null;
    public static array $log = [];
    public static array $outbox = [];

    /** Who is alerted: platform admins only, minus the muted. [['user_id','email','first_name']]. */
    public static function people(?array $s = null): array
    {
        $s = $s ?? self::platformSettings();
        if (self::$redirect) {
            return [['user_id' => (int) self::$redirect['user_id'], 'email' => (string) self::$redirect['email'],
                'first_name' => (string) (self::$redirect['first_name'] ?? 'there')]];
        }
        $out = [];
        foreach (DB::table('role_assignments as r')->join('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.role', 'platform_admin')->where('r.active', 1)->whereNull('u.deleted_at')
            ->whereNotIn('u.status', ['invited', 'not_invited', 'deactivated', 'suspended'])
            ->get(['u.id', 'u.first_name', 'u.email']) as $r) {
            $id = (int) $r->id;
            if (isset($out[$id]) || in_array($id, $s['muted'], true)) continue;
            $out[$id] = ['user_id' => $id, 'email' => mb_strtolower(trim((string) $r->email)), 'first_name' => (string) $r->first_name];
        }

        return array_values($out);
    }

    /** The extra addresses as people: summary email only (no bell, no link). */
    private static function extras(array $s): array
    {
        if (self::$redirect) return [];

        return array_map(fn ($e) => ['user_id' => 0, 'email' => $e, 'first_name' => '', 'extra' => true], $s['extra_emails']);
    }

    /** A breach was just recorded (on the platform, or reported by an agency - $reported). */
    public static function recorded(int $breachId, int $actorId, bool $reported = false): void
    {
        if (! self::$redirect && ! self::platformSettings()['events']['recorded']) return;
        $b = DB::table('privacy_breaches')->where('id', $breachId)->first();
        if (! $b) return;
        if ($reported) {
            self::event($breachId, $actorId, '🔓 Privacy breach reported by an agency', 'An agency reported a privacy breach',
                'was reported by the agency and is waiting for the privacy team', 'NEW PRIVACY BREACH');
            return;
        }
        self::event($breachId, $actorId, '🔓 Privacy breach recorded', 'A privacy breach was recorded', 'was recorded', 'NEW PRIVACY BREACH');
    }

    /**
     * After an update: what changed that people must hear about. $before is the row as it was.
     * Several at once (decided Yes and reported in one save) is ONE email naming them all.
     */
    public static function changed(object $before, int $actorId): void
    {
        try {
            $after = DB::table('privacy_breaches')->where('id', $before->id)->first();
            if (! $after) return;
            $what = [];
            if ($after->rrosh === 'yes' && $before->rrosh !== 'yes') $what[] = 'risk';
            if (($after->opc_reported_on && ! $before->opc_reported_on) || ($after->status === 'reported' && $before->status !== 'reported')) $what[] = 'reported';
            if ($after->status === 'closed' && $before->status !== 'closed') $what[] = 'closed';
            $on = self::platformSettings()['events'];
            if (! self::$redirect) $what = array_values(array_filter($what, fn ($w) => $on[$w]));
            if (! $what) return;
            $lead = $what[0];
            $title = ['risk' => '⚠️ Privacy breach: real risk of significant harm', 'reported' => '📨 Privacy breach reported to the Commissioner',
                'closed' => '✅ Privacy breach closed'][$lead];
            $said = ['risk' => 'was assessed as a real risk of significant harm, so it must be reported to the Privacy Commissioner and the people affected notified as soon as feasible',
                'reported' => 'was reported to the Privacy Commissioner', 'closed' => 'was closed'];
            $sentence = implode('; it also ', array_map(fn ($w) => $said[$w], $what));
            $eyebrow = ['risk' => 'ACTION NEEDED', 'reported' => 'PRIVACY BREACH UPDATE', 'closed' => 'PRIVACY BREACH UPDATE'][$lead];
            $subject = ['risk' => 'Action needed - privacy breach has a real risk of harm', 'reported' => 'Privacy breach reported to the Commissioner',
                'closed' => 'Privacy breach closed'][$lead];
            self::event((int) $before->id, $actorId, $title, $subject, $sentence, $eyebrow);
        } catch (\Throwable $e) {
            Log::warning('privacy breach change alert failed', ['breach' => $before->id ?? null, 'msg' => $e->getMessage()]);
        }
    }

    private static function event(int $breachId, int $actorId, string $title, string $subjectLead, string $sentence, string $eyebrow): void
    {
        try {
            $b = DB::table('privacy_breaches')->where('id', $breachId)->first();
            if (! $b) return;
            $aid = (int) $b->agency_id;
            // Test agencies send nothing (2026-11-24 standing rule) - not even to the platform.
            if (! self::$redirect && TestAgency::skips($aid, 'privacy breach alert', ['breach' => $breachId])) return;
            $s = self::platformSettings();
            $centreId = $b->centre_id ? (int) $b->centre_id : null;
            $centre = $centreId ? (string) DB::table('centres')->where('id', $centreId)->value('name') : null;
            $agencyName = (string) DB::table('agencies')->where('id', $aid)->value('name');
            $link = '#platform-privacy-breaches?id=' . $b->id;
            $todo = self::toDo($b);
            $body = $agencyName . ' · ' . $b->ref . ' · ' . $b->title . ($todo ? ' · Still to do: ' . implode('; ', $todo) : '');
            $rows = [];
            $people = array_values(array_filter(self::people($s), fn ($p) => self::$redirect || $p['user_id'] !== $actorId));
            if ($s['bell'] || self::$redirect) {
                foreach ($people as $p) {
                    if ((int) $p['user_id'] <= 0) continue;
                    $rows[] = ['user_id' => $p['user_id'], 'type' => 'compliance', 'title' => $title,
                        'body' => mb_substr($body, 0, 480), 'agency_id' => $aid,
                        'data' => json_encode(['link' => $link, 'kind' => 'privacy_breach', 'breach_id' => (int) $b->id, 'agency_id' => $aid, 'platform' => true]),
                        'created_at' => now()];
                }
            }
            if ($rows) Notify::write($rows);
            $subject = (self::$redirect ? '[TEST] ' : '') . $agencyName . ' - ' . $subjectLead . ': ' . $b->ref . ($centre ? ' · ' . $centre : '');
            foreach (($s['email'] || self::$redirect) ? array_merge($people, self::extras($s)) : [] as $p) {
                if ($p['email'] === '' || ! filter_var($p['email'], FILTER_VALIDATE_EMAIL)) continue;
                $intro = 'Privacy breach <b>' . self::e($b->ref) . '</b> at <b>' . self::e($agencyName) . '</b> ' . self::e($sentence) . '.';
                self::mail($p['email'], $subject, self::html($p, $intro, [$b], $eyebrow, $title, $agencyName . ' · ' . ($centre ?: 'Agency-wide')));
            }
            self::$log[] = ['title' => $title, 'subject' => $subject, 'to' => array_column($people, 'user_id')];
        } catch (\Throwable $e) {
            Log::warning('privacy breach alert failed', ['breach' => $breachId, 'msg' => $e->getMessage()]);
        }
    }

    /* ── THE DAILY DIGEST ───────────────────────────────────────────────────────────────────────────────────── */

    /** One agency's overdue breaches today: a risk decision $days+ days late, or a Yes not yet reported / notified. */
    public static function overdue(int $agencyId, ?int $days = null): array
    {
        $cut = \Carbon\Carbon::parse(AgencyTime::today($agencyId))->subDays($days ?? self::platformSettings()['overdue_days'])->toDateString();

        return DB::table('privacy_breaches')->where('agency_id', $agencyId)
            ->where(function ($w) use ($cut) {
                $w->where(fn ($x) => $x->where('status', '!=', 'closed')->where('rrosh', 'undetermined')->where('discovered_on', '<=', $cut))
                  ->orWhere(fn ($x) => $x->where('rrosh', 'yes')->where(fn ($y) => $y->whereNull('opc_reported_on')->orWhereNull('individuals_notified_on')));
            })->orderBy('discovered_on')->get()->all();
    }

    /**
     * ONE digest email + bell per platform person, listing every agency's overdue breaches (test agencies left out).
     * $agencyId narrows it to one agency (the --agency test). $dry builds without sending. Returns [['to','subject','count']].
     */
    public static function digest(?int $agencyId = null, bool $dry = false): array
    {
        $s = self::platformSettings();
        if (! $s['reminders'] && ! self::$redirect) return [];
        $ids = $agencyId ? [$agencyId] : DB::table('privacy_breaches')->distinct()->pluck('agency_id')->map(fn ($v) => (int) $v)->all();
        $due = [];
        foreach ($ids as $aid) {
            if (! self::$redirect && TestAgency::skips($aid, 'privacy breach digest')) continue;
            foreach (self::overdue($aid, $s['overdue_days']) as $b) $due[] = $b;
        }
        if (! $due) return [];
        $agencies = DB::table('agencies')->whereIn('id', array_unique(array_map(fn ($b) => (int) $b->agency_id, $due)))->pluck('name', 'id')->all();
        $n = count($due);
        $title = '🔓 ' . $n . ' privacy breach' . ($n === 1 ? ' needs' : 'es need') . ' action';
        $subject = (self::$redirect ? '[TEST] ' : '') . ($n === 1 ? ($agencies[$due[0]->agency_id] ?? 'An agency') . ' - privacy breach ' . $due[0]->ref . ' needs action'
            : $n . ' privacy breaches need action');
        $sent = [];
        foreach (array_merge(self::people($s), self::extras($s)) as $p) {
            $extra = ! empty($p['extra']);
            if ($extra && ! $s['email']) continue;
            if (! $dry) {
                if (! $extra && ($s['bell'] || self::$redirect) && (int) $p['user_id'] > 0) {
                    Notify::write(['user_id' => $p['user_id'], 'type' => 'compliance', 'title' => $title,
                        'body' => mb_substr(implode(' · ', array_map(fn ($b) => ($agencies[$b->agency_id] ?? '') . ' ' . $b->ref . ': ' . implode('; ', self::toDo($b)), $due)), 0, 480),
                        'data' => json_encode(['link' => '#platform-privacy-breaches', 'kind' => 'privacy_breach_digest', 'platform' => true]), 'agency_id' => null, 'created_at' => now()]);
                }
                if (($s['email'] || self::$redirect) && $p['email'] !== '' && filter_var($p['email'], FILTER_VALIDATE_EMAIL)) {
                    $intro = $n === 1 ? 'This privacy breach still has steps outstanding:' : 'These privacy breaches still have steps outstanding:';
                    $intro .= ' PIPEDA expects a decision on the risk of harm promptly, and reporting and notification as soon as feasible when the risk is real.';
                    self::mail($p['email'], $subject, self::html($p, self::e($intro), $due, 'PRIVACY BREACHES', $title, 'Every agency', $agencies));
                }
            }
            $sent[] = ['to' => $p['email'], 'subject' => $subject, 'count' => $n];
        }

        return $sent;
    }

    /* ── helpers ───────────────────────────────────────────────────────────────────────────────────────────── */

    /** What still has to happen, in words (same rules as the register's "Still to do"). */
    public static function toDo(object $b): array
    {
        $due = [];
        if ($b->status !== 'closed' && $b->rrosh === 'undetermined') $due[] = 'Decide whether there is a real risk of significant harm';
        if ($b->rrosh === 'yes' && ! $b->opc_reported_on) $due[] = 'Report to the Privacy Commissioner';
        if ($b->rrosh === 'yes' && ! $b->individuals_notified_on) $due[] = 'Notify the people affected';
        if ($b->status !== 'closed' && ! $b->contained_on) $due[] = 'Record when it was contained';

        return $due;
    }

    private static function e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

    private static function day(?string $ymd): string
    {
        return $ymd ? \Carbon\Carbon::parse(substr($ymd, 0, 10))->format('M j, Y') : '—';
    }

    /** The email: greeting, one sentence, a card per breach (summary fields only), the button. KiddieTrac's frame. */
    private static function html(array $p, string $intro, array $breaches, string $eyebrow, string $title, string $subtitle, ?array $agencies = null): string
    {
        $status = ['open' => 'Open', 'assessing' => 'Assessing', 'reported' => 'Reported', 'closed' => 'Closed'];
        $risk = ['undetermined' => 'Not decided yet', 'yes' => 'Yes', 'no' => 'No'];
        $centreIds = array_values(array_filter(array_map(fn ($b) => (int) $b->centre_id, $breaches)));
        $names = $centreIds ? DB::table('centres')->whereIn('id', $centreIds)->pluck('name', 'id')->all() : [];
        $agencies = $agencies ?? DB::table('agencies')->whereIn('id', array_map(fn ($b) => (int) $b->agency_id, $breaches))->pluck('name', 'id')->all();
        $cards = '';
        foreach ($breaches as $b) {
            $todo = self::toDo($b);
            $line = fn ($k, $v) => '<tr><td class="kt-muted" style="padding:3px 12px 3px 0;font-size:13px;color:#64748B;white-space:nowrap;vertical-align:top;">' . $k . '</td>'
                . '<td style="padding:3px 0;font-size:13.5px;color:#0F172A;vertical-align:top;">' . $v . '</td></tr>';
            $cards .= '<table role="presentation" class="kt-panel" cellpadding="0" cellspacing="0" border="0" width="100%" style="width:100%;border-collapse:separate;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:12px;margin:0 0 12px;">'
                . '<tr><td style="padding:14px 16px;">'
                . '<div style="font-size:15px;font-weight:800;color:#0F172A;">' . self::e($b->ref) . ' · ' . self::e($b->title) . '</div>'
                . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin-top:8px;border-collapse:collapse;">'
                . $line('Agency', self::e($agencies[$b->agency_id] ?? 'An agency'))
                . $line('Centre', self::e($b->centre_id ? ($names[$b->centre_id] ?? 'A centre') : 'Agency-wide'))
                . $line('Discovered', self::e(self::day($b->discovered_on)))
                . $line('Status', self::e($status[$b->status] ?? $b->status))
                . $line('Real risk of harm', self::e($risk[$b->rrosh] ?? $b->rrosh))
                . $line('Still to do', $todo ? '<b style="color:#B45309;">' . implode('<br>', array_map([self::class, 'e'], $todo)) . '</b>' : 'Nothing outstanding')
                . '</table></td></tr></table>';
        }
        $url = 'https://app.kiddietrac.com/dashboard.html#platform-privacy-breaches' . (count($breaches) === 1 ? '?id=' . (int) $breaches[0]->id : '');
        $extra = ! empty($p['extra']);
        $bodyHtml = '<p style="margin:0 0 12px;font-size:15px;color:#334155">Hi ' . self::e($p['first_name'] ?: 'there') . ',</p>'
            . '<p style="margin:0 0 14px;font-size:15px;color:#334155">' . $intro . '</p>'
            . $cards
            // An extra address (privacy officer, advisor) cannot open the register, so no button that leads to a sign-in.
            . ($extra ? '' : '<p style="margin:4px 0 14px;">' . EmailTemplate::button('Open Privacy breaches', $url) . '</p>')
            . '<p class="kt-muted" style="margin:0;font-size:12.5px;color:#64748B">This is a summary only. What happened and who was involved stay in KiddieTrac, on Platform › Privacy breaches, where only platform admins can open them.'
            . ($extra ? ' You get these because a KiddieTrac platform admin added your address to the privacy breach alerts; ask them for the full record.' : '') . '</p>';

        return EmailTemplate::wrap(null, $bodyHtml, ['eyebrow' => $eyebrow, 'title' => preg_replace('/^\W+\s*/u', '', $title),
            'subtitle' => $subtitle, 'preheader' => strip_tags($intro)]);
    }

    /** KiddieTrac's own mail (the platform's), never an agency's mailer: these go to the platform's people. */
    private static function mail(string $to, string $subject, string $html): void
    {
        try {
            if (self::$redirect && ! empty(self::$redirect['hold'])) { self::$outbox[] = [$to, $subject, $html]; return; }
            Mail::html($html, function ($m) use ($to, $subject) { MailScope::platform($m); $m->to($to)->subject($subject); });
        } catch (\Throwable $e) {
            Log::warning('privacy breach email failed', ['to' => $to, 'msg' => $e->getMessage()]);
        }
    }
}
