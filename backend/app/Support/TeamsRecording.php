<?php

namespace App\Support;

use App\Http\Controllers\Api\SalesActivityFileController;
use App\Models\SalesActivity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * TEAMS MEETINGS RECORD THEMSELVES, AND THEIR TRANSCRIPT LANDS ON THE LEAD (2026-12-04).
 *
 * Anthony: "the transcript from meetings booked under leads or any booking from kiddietrac, i am not seeing this logged for
 * the last call we just had with Jane Norman College" + "how can we make the transcript/recording turn on automatically
 * with teams invites that are booked through kiddietrac".
 *
 * Until now a Teams transcript reached a lead ONLY when someone uploaded the .vtt onto the activity
 * (SalesActivityFileController, 2026-10-09); nothing fetched it. This does both halves through Microsoft Graph with the
 * platform mail app (BookingTeams::appToken):
 *  1. enableAuto(joinUrl): PATCH /users/{organiser}/onlineMeetings/{id} with recordAutomatically + allowRecording +
 *     allowTranscription (Graph v1.0 onlineMeeting; recordAutomatically does not apply to a meeting already in progress).
 *  2. pullDue(): for sales@ meetings that ended in the last 30 days with a lead, list /transcripts, fetch each new one's
 *     content as text/vtt and file it on the lead exactly like an upload (SalesActivityFileController::fileTranscript):
 *     on the activity that carries the meeting's join link, else a new "meeting" entry. Each transcript once
 *     (sales_lead_filed source teams_transcript).
 *
 * NEEDS (tenant side, Anthony): application permissions OnlineMeetings.ReadWrite.All and OnlineMeetingTranscript.Read.All
 * on the "KiddieTrac Mailer" app with admin consent, AND a Teams application access policy granted to sales@
 * (New-CsApplicationAccessPolicy / Grant-CsApplicationAccessPolicy) - Graph refuses app access to meetings without it.
 * Plus a Teams meeting policy for sales@ that allows cloud recording and transcription. Until then every call answers
 * 'permission' and status() says so; nothing else happens.
 *
 * Meetings that existed before this shipped are NOT switched to auto-record by the job (they have outside guests who
 * were not told): only meetings created on/after PlatformSettings sales.teams.auto_record_since, or with --upcoming.
 * Switch it all off with PlatformSettings sales.teams.auto_record = 0 (pulling transcripts carries on).
 */
final class TeamsRecording
{
    private const GRAPH = 'https://graph.microsoft.com/v1.0';
    public const SETTING = 'sales.teams.auto_record';
    public const SINCE = 'sales.teams.auto_record_since';
    private const STATUS = 'teams.recording.status';

    public static function autoOn(): bool
    {
        return (string) PlatformSettings::get(self::SETTING, '1') !== '0';
    }

    /** The organiser's Entra object id. Teams join links carry it in their context ("Oid"); Graph needs the id in the
     *  path for app access (the app has no User.Read.All to look sales@ up by name). */
    public static function organiserId(string $joinUrl): ?string
    {
        $q = parse_url($joinUrl, PHP_URL_QUERY);
        if (! $q) return null;
        parse_str($q, $p);
        $ctx = json_decode((string) ($p['context'] ?? ''), true);
        $oid = is_array($ctx) ? (string) ($ctx['Oid'] ?? '') : '';
        return preg_match('/^[0-9a-f-]{36}$/i', $oid) ? strtolower($oid) : null;
    }

    /** ['ok' => meetingId, 'oid' => ...] or ['error' => 'permission'|'not_found'|'failed', 'detail' => ...] */
    public static function meeting(string $joinUrl): array
    {
        $oid = self::organiserId($joinUrl);
        if (! $oid) return ['error' => 'failed', 'detail' => 'no organiser id in the join link'];
        $key = 'teams.meeting.' . sha1($joinUrl);
        if ($id = Cache::get($key)) return ['ok' => $id, 'oid' => $oid];
        $t = BookingTeams::appToken();
        if (! $t) return ['error' => 'failed', 'detail' => 'no Graph credentials'];
        $r = Http::withToken($t)->timeout(20)->get(self::GRAPH . '/users/' . $oid . '/onlineMeetings',
            ['$filter' => "JoinWebUrl eq '" . str_replace("'", "''", $joinUrl) . "'"]);
        if (in_array($r->status(), [401, 403], true)) return self::denied($r);
        if (! $r->successful()) return ['error' => 'failed', 'detail' => $r->status() . ' ' . $r->json('error.message')];
        $id = (string) ($r->json('value.0.id') ?? '');
        if ($id === '') return ['error' => 'not_found', 'detail' => 'Graph has no online meeting for that link'];
        Cache::put($key, $id, now()->addDays(90));
        return ['ok' => $id, 'oid' => $oid];
    }

    /** Turn on automatic recording + transcription for one meeting. 'ok' | 'off' | 'permission' | 'not_found' | 'failed' */
    public static function enableAuto(string $joinUrl): string
    {
        if (! self::autoOn()) return 'off';
        try {
            $m = self::meeting($joinUrl);
            if (isset($m['error'])) return self::note($m['error'], $m['detail'] ?? '');
            $r = Http::withToken(BookingTeams::appToken())->timeout(20)->patch(
                self::GRAPH . '/users/' . $m['oid'] . '/onlineMeetings/' . rawurlencode($m['ok']),
                ['recordAutomatically' => true, 'allowRecording' => true, 'allowTranscription' => true]);
            if (in_array($r->status(), [401, 403], true)) { $d = self::denied($r); return self::note($d['error'], $d['detail']); }
            if (! $r->successful()) return self::note('failed', $r->status() . ' ' . $r->json('error.message'));
            Cache::put('teams.autorec.' . sha1($joinUrl), now()->toIso8601String(), now()->addDays(120));
            return self::note('ok', 'recording + transcription set to start automatically');
        } catch (\Throwable $e) {
            return self::note('failed', $e->getMessage());
        }
    }

    public static function autoDone(string $joinUrl): bool
    {
        return (bool) Cache::get('teams.autorec.' . sha1($joinUrl));
    }

    /** Fetch and file every transcript not yet on the lead for one sales_calendar_meetings row. Returns how many were filed,
     *  or a string error code. */
    public static function pull(object $row)
    {
        if (empty($row->lead_id) || empty($row->join_url)) return 0;
        $m = self::meeting((string) $row->join_url);
        if (isset($m['error'])) return self::note($m['error'], $m['detail'] ?? '');
        $t = BookingTeams::appToken();
        $base = self::GRAPH . '/users/' . $m['oid'] . '/onlineMeetings/' . rawurlencode($m['ok']) . '/transcripts';
        $r = Http::withToken($t)->timeout(20)->get($base);
        if (in_array($r->status(), [401, 403], true)) { $d = self::denied($r); return self::note($d['error'], $d['detail']); }
        if (! $r->successful()) return self::note('failed', $r->status() . ' ' . $r->json('error.message'));
        $filed = 0;
        foreach ((array) $r->json('value') as $tr) {
            $tid = (string) ($tr['id'] ?? '');
            if ($tid === '') continue;
            $ref = hash('sha256', 'teams_transcript|' . $tid);
            if (DB::table('sales_lead_filed')->where('source', 'teams_transcript')->where('ref', $ref)->exists()) continue;
            $c = Http::withToken($t)->timeout(60)->withHeaders(['Accept' => 'text/vtt'])
                ->get($base . '/' . rawurlencode($tid) . '/content', ['$format' => 'text/vtt']);
            if (! $c->successful() || trim($c->body()) === '') continue;   // still being produced: next run
            $act = self::activityFor($row);
            $when = AgencyTime::fmt((string) ($tr['createdDateTime'] ?? $row->starts_at), 'America/Toronto', 'M j, Y g-i A');
            $fileId = SalesActivityFileController::fileTranscript($act, 'Teams transcript ' . $when . '.vtt', $c->body());
            if (! $fileId) continue;
            DB::table('sales_lead_filed')->insert(['source' => 'teams_transcript', 'ref' => $ref, 'lead_id' => (int) $row->lead_id,
                'activity_id' => $act->id, 'account_id' => null, 'message_id' => null, 'created_at' => now()]);
            DB::table('sales_leads')->where('id', (int) $row->lead_id)->update(['last_activity_at' => now()]);
            $filed++;
        }
        self::note('ok', $filed ? "filed $filed transcript(s)" : 'checked');
        return $filed;
    }

    /** The lead's entry for this meeting: the one carrying its join link (the booking's "Product demo CONFIRMED" entry),
     *  else a new meeting entry. */
    private static function activityFor(object $row): SalesActivity
    {
        if (! empty($row->activity_id) && ($a = SalesActivity::find((int) $row->activity_id))) return $a;
        $a = SalesActivity::where('lead_id', (int) $row->lead_id)->where('type', 'meeting')
            ->where('body', 'like', '%' . str_replace(['%', '_'], ['\%', '\_'], mb_substr((string) $row->join_url, 0, 120)) . '%')
            ->orderByDesc('id')->first();
        if ($a) return $a;
        return SalesActivity::create(['lead_id' => (int) $row->lead_id, 'user_id' => null, 'type' => 'meeting',
            'body' => 'Meeting: ' . ($row->subject ?: 'Teams meeting'), 'due_date' => substr((string) $row->starts_at, 0, 10),
            'done' => 1, 'reminded' => 0]);
    }

    /** One run of the job: switch on auto-record for new upcoming meetings, then pull transcripts of ended ones. */
    public static function run(bool $upcomingToo = false, ?int $onlyId = null): array
    {
        $out = ['auto' => [], 'pulled' => [], 'status' => null];
        $since = (string) PlatformSettings::get(self::SINCE, '');
        $q = DB::table('sales_calendar_meetings')->whereNotNull('join_url')->where('join_url', 'like', 'https://teams.microsoft.com/%');
        if ($onlyId) $q->where('id', $onlyId);
        if (self::autoOn()) {
            $up = (clone $q)->where('status', '!=', 'cancelled')->where('starts_at', '>', now())->where('starts_at', '<', now()->addDays(60));
            if (! $upcomingToo && ! $onlyId) { if ($since === '') $up->whereRaw('1 = 0'); else $up->where('created_at', '>=', $since); }
            foreach ($up->get() as $row) {
                if (self::autoDone((string) $row->join_url)) continue;
                $s = self::enableAuto((string) $row->join_url);
                $out['auto'][$row->id] = $s;
                if ($s === 'permission') break;
            }
        }
        $ended = (clone $q)->whereNotNull('lead_id')->where('ends_at', '<', now()->subMinutes(10))->where('ends_at', '>', now()->subDays(30));
        foreach ($ended->orderByDesc('ends_at')->limit(25)->get() as $row) {
            $n = self::pull($row);
            $out['pulled'][$row->id] = $n;
            if ($n === 'permission') break;
        }
        $out['status'] = self::status();
        return $out;
    }

    public static function status(): array
    {
        return Cache::get(self::STATUS, ['state' => 'unknown', 'detail' => 'not run yet', 'at' => null]);
    }

    private static function denied($r): array
    {
        $code = (string) $r->json('error.innerError.code') ?: (string) $r->json('error.code');
        return ['error' => 'permission', 'detail' => trim($code . ' ' . (string) $r->json('error.message'))];
    }

    private static function note(string $state, string $detail): string
    {
        try {
            $prev = Cache::get(self::STATUS);
            Cache::put(self::STATUS, ['state' => $state, 'detail' => mb_substr($detail, 0, 300), 'at' => now()->toIso8601String()], now()->addDays(30));
            if ($state === 'permission' && (($prev['state'] ?? null) !== 'permission')) {
                Log::warning('Teams recording/transcripts: Microsoft refused the app (permissions or application access policy missing)', ['detail' => $detail]);
            }
        } catch (\Throwable $e) {
        }
        return $state;
    }
}
