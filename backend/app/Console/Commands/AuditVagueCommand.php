<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\AdminController;
use App\Support\AuditNarrator;
use App\Support\Notify;
use App\Support\TestAgency;
use App\Support\TicketAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * THE AUDIT LOG WATCHER (2026-12-02, Anthony: "some of the audit logs are vague ... full sweep to add more details to
 * all audit log entries (wire this up for new entries etc) add a watcher" - he chose "a guard for new entries").
 *
 * Two halves. kt:audit-labels stops a ROUTE whose {id}/{slug} nothing can name from being deployed
 * (App\Support\AuditSubject). This watches what code really WROTE: once a day it renders the last day's named entries
 * exactly as the audit log screen does (AdminController::presentAuditRow + AuditNarrator) and finds the ones a reader
 * would see as a bare sentence - no record named after it, no summary, no "What". One line per action. A new vague
 * action alerts the platform admins (bell only; never an agency or a family); each action at most every 30 days.
 *
 * Request rows ("post:api/v1/...") are the guard's half: an unnamed one there is a record that is gone, belongs to
 * another agency, or is KiddieTrac's own (named on the platform tab only) - unnamed on purpose.
 */
class AuditVagueCommand extends Command
{
    protected $signature = 'kt:audit-vague {--hours=24} {--dry : list, do not alert} {--all : alert every vague action, not only new ones}';

    protected $description = 'Find audit entries from the last day that name no record or person; alert platform admins about new ones.';

    /** Actions whose sentence is complete by itself, and why. */
    public const SELF_EVIDENT = [
        'login' => 'the actor is the subject',
        'logout' => 'the actor is the subject',
        'session.expired' => 'the actor is the subject',
        'perf.slow_request' => 'a measurement; the route is in the details',
        'error.client_request' => 'a measurement; the route is in the details',
        'error.rate_limited' => 'a measurement',
        'password_reset_unmatched' => 'what was typed is the subject (identifier); there is no account',
        'walkie.nudge' => 'the channel names who was nudged',
        'security.tokens_revoked' => 'a nightly sweep; the counts are the subject',
        'holidays.synced' => 'a calendar sweep; the counts are the subject',
        'audit.values_sealed' => 'a one-off sealing job; the counts are the subject',
        'sales_campaign_false_replies_cleared' => 'a one-off clean-up; the recipient ids are listed',
    ];

    /** Requests about the person themselves or the app's own housekeeping: complete without a record. */
    private const SELF_PATHS = 'me/|auth/|notifications|badges|presence|diag/|push/|heartbeat|app-return|reminders/state|parent/announcements/state|provider/announcements/state'
        // complete sentences with nothing to name: a preview, finishing a Microsoft sign-in, reading a photo
        . '|admin/email-header-seasons/preview|email/microsoft/finish|sales/email/microsoft/finish|provider/play-spark/scan';

    private const KEY = 'kt_audit_vague_alerted';
    private const SAMPLE = 3;

    public function handle(): int
    {
        $since = now()->subHours(max(1, (int) $this->option('hours')));
        $test = TestAgency::ids() ?: [0];
        // The newest few rows of every named action: enough to judge it, cheap enough to render.
        /* Named entries, and (2026-12-03) the requests that CHANGE or TAKE something (post/put/patch/delete): one line
           per route, ids folded ("post:api/v1/exports/table"). Reads are left out: opening a list is complete as it is. */
        $fam = "REGEXP_REPLACE(REPLACE(action, ' [fail]', ''), '/[0-9]+(/|$)', '/{n}\\\\1')";
        $groups = DB::table('audit_logs')->where('created_at', '>=', $since)
            ->where(fn ($w) => $w->where('action', 'not like', '%:%')
                ->orWhere(fn ($q) => $q->where('action', 'like', 'post:%')->orWhere('action', 'like', 'put:%')
                    ->orWhere('action', 'like', 'patch:%')->orWhere('action', 'like', 'delete:%')))
            ->where('action', 'not like', '%[fail]%')
            ->where(fn ($w) => $w->whereNull('agency_id')->orWhereNotIn('agency_id', $test))
            ->selectRaw($fam . ' action, COUNT(*) n, MAX(id) last_id, SUBSTRING_INDEX(GROUP_CONCAT(id ORDER BY id DESC), ",", ' . self::SAMPLE . ') ids')
            ->groupByRaw($fam)->get();
        $ctl = app(AdminController::class);
        $found = [];
        foreach ($groups as $g) {
            $action = trim(str_replace('[fail]', '', (string) $g->action));
            if (isset(self::SELF_EVIDENT[$action])) continue;
            if (preg_match('#^\w+:api/v1/(' . self::SELF_PATHS . ')#', $action)) continue;
            $sample = array_map('intval', explode(',', (string) $g->ids));
            $rows = DB::table('audit_logs as al')->leftJoin('users as u', 'u.id', '=', 'al.user_id')->whereIn('al.id', $sample)
                ->get(['al.id', 'al.user_id', 'al.agency_id', 'al.action', 'al.entity_type', 'al.entity_id', 'al.payload', 'al.ip_address', 'al.user_agent', 'al.created_at',
                    'u.first_name', 'u.last_name', 'u.email as actor_email']);
            $vague = 0;
            $raw = $rows->pluck('payload', 'id')->all();
            foreach ($rows as $r) {
                $ctl->auditReader($r->agency_id !== null ? (int) $r->agency_id : null, $r->agency_id === null);
                $tz = $r->agency_id ? \App\Support\AgencyTime::tz((int) $r->agency_id) : 'America/Toronto';
                try {
                    $one = AuditNarrator::narrate(collect([$ctl->presentAuditRow($r, $tz)]), null, $r->agency_id === null)->first();
                } catch (\Throwable $e) {
                    continue;
                }
                if (self::bare($one, (string) $r->action, (string) ($raw[$r->id] ?? ''))) $vague++;
            }
            if ($rows->count() && $vague === $rows->count()) {
                $found[$action] = ['n' => (int) $g->n, 'id' => (int) $g->last_id];
            }
        }
        if (! $found) {
            $this->info('Audit watcher: every kind of entry in the last ' . $this->option('hours') . 'h says what it is about.');
            return self::SUCCESS;
        }
        uasort($found, fn ($a, $b) => $b['n'] <=> $a['n']);
        $this->warn(count($found) . ' kind(s) of entry name no record or person:');
        foreach ($found as $k => $f) $this->line(sprintf('  %5d  %-55s e.g. row %d', $f['n'], mb_substr($k, 0, 55), $f['id']));
        if ($this->option('dry')) return self::SUCCESS;

        $seen = (array) Cache::get(self::KEY, []);
        $fresh = [];
        foreach ($found as $k => $f) {
            if ($this->option('all') || empty($seen[$k]) || now()->diffInDays(\Illuminate\Support\Carbon::parse($seen[$k])) >= 30) $fresh[$k] = $f;
        }
        if (! $fresh) {
            $this->line('All of them were already reported in the last 30 days.');
            return self::SUCCESS;
        }
        $top = array_slice(array_keys($fresh), 0, 3);
        $title = '🔎 Audit log: ' . count($fresh) . ' kind' . (count($fresh) === 1 ? '' : 's') . ' of entry do not say what they are about';
        $body = 'e.g. ' . implode(', ', array_map(fn ($k) => $k . ' (' . $fresh[$k]['n'] . ')', $top)) . '. Full list: kt:audit-vague --dry.';
        foreach (TicketAlerts::adminIds() as $uid) {
            try {
                Notify::write(['user_id' => (int) $uid, 'type' => 'general', 'title' => mb_substr($title, 0, 190), 'body' => mb_substr($body, 0, 200),
                    'data' => json_encode(['link' => '#audit-logs']), 'created_at' => now()]);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        foreach ($fresh as $k => $f) $seen[$k] = now()->toIso8601String();
        Cache::put(self::KEY, $seen, now()->addDays(40));
        $this->line('Alerted the platform admins about ' . count($fresh) . ' kind(s) of entry.');
        return self::SUCCESS;
    }

    /** As the screen shows it, a row is bare when nothing after the sentence names the record, the entry has no
        written sentence of its own (payload "summary"), and AuditDescriber has none for it. A list of fields
        ("tokens: 0") is not a sentence. */
    public static function bare(object $row, string $action, string $payload): bool
    {
        if (str_contains((string) ($row->action ?? ''), ': ') || trim((string) ($row->entity_name ?? '')) !== '') return false;
        $p = json_decode($payload, true);
        $p = is_array($p) ? $p : [];
        if (is_string($p['summary'] ?? null) && trim($p['summary']) !== '') return false;
        // The screen's own sentence ("Signed in on a new device: iPhone, Toronto"), not a field list ("tokens: 0").
        if (preg_match('/^\s*\p{Lu}/u', (string) ($row->summary ?? ''))) return false;
        try {
            if (\App\Support\AuditDescriber::describe(trim(str_replace('[fail]', '', $action)), $p) !== null) return false;
        } catch (\Throwable $e) {
        }
        return true;
    }
}
