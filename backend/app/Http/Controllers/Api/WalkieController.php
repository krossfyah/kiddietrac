<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Concerns\ResolvesCentreContext;
use App\Http\Controllers\Controller;
use App\Services\FcmService;
use App\Support\AgencyRole;
use App\Support\Audit;
use App\Support\Sensitive;
use App\Support\Walkie;
use App\Support\WalkiePush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 📻 WALKIE-TALKIE (2026-11-27) - the API. How it works and who may talk to whom: App\Support\Walkie.
 * Every list and every write is inside the ACTIVE agency and its own staff (fails closed: an outsider, a parent or a
 * leaver gets 403/404). The audio never appears in a log, push, email or audit row; AuditActivity skips walkie/ and
 * this controller writes its own entries (who, which channel, how many people, how long).
 */
final class WalkieController extends Controller
{
    use ResolvesCentreContext;

    private const CHUNK_MAX = 12000;   // bytes of mu-law per piece (0.75 s at 16 kHz)

    private function ctx(Request $request): array
    {
        $aid = (int) ($this->resolveAgencyId($request) ?: 0);
        abort_unless($aid > 0, 400, 'Select an agency first.');
        $me = (int) $request->user()->id;
        // A super admin joins the walkie of the agency he is active in, and only that one (Walkie::guests, 2026-11-27).
        $guest = Walkie::enterAsGuest($aid, $me);
        abort_unless($guest || Walkie::isStaff($aid, $me), 403, 'The walkie-talkie is for your agency\'s own staff.');
        $roles = AgencyRole::names($request);

        return [$aid, $me, Walkie::who($aid, $me, $roles), in_array('agency_admin', $roles, true) || $guest];
    }

    private function needOn(int $aid): array
    {
        $s = Walkie::settings($aid);
        abort_unless($s['enabled'], 403, 'The walkie-talkie is switched off for your agency.');

        return $s;
    }

    /** A stored time (app timezone) as the agency's wall-clock time - every displayed time is in agency time. */
    private static function local($v, int $aid): ?string
    {
        if (! $v) return null;

        return \Carbon\Carbon::parse((string) $v, config('app.timezone'))->setTimezone(\App\Support\AgencyTime::tz($aid))->format('Y-m-d H:i:s');
    }

    private const ROLE_LABEL = ['agency_admin' => 'Admin', 'centre_director' => 'Director', 'educator' => 'Educator', 'home_visitor' => 'Home visitor'];

    /** GET walkie/me - channels, people, my settings, whether anyone is talking. */
    public function me(Request $request): JsonResponse
    {
        [$aid, $me, $who, $isAdmin] = $this->ctx($request);
        $s = Walkie::settings($aid);
        $channels = $s['enabled'] ? array_values(Walkie::channels($aid, $me, $who)) : [];
        $floor = DB::table('walkie_floor')->where('agency_id', $aid)->where('until', '>', now())->whereNotNull('speaker_user_id')->get()->keyBy('channel');
        foreach ($channels as &$c) {
            $f = $floor[$c['key']] ?? null;
            $c['talking'] = $f ? Walkie::firstName((int) $f->speaker_user_id) : null;
        }
        unset($c);
        $people = [];
        if ($s['enabled']) {
            $ids = Walkie::reach($aid, $me, $who);
            // Leak-guard canary people stay staff (kt:leak-probe walks these routes as them) but are not shown to real people.
            if (! \App\Support\LeakGuard::isCanaryUser($me)) $ids = array_values(array_filter($ids, fn ($i) => ! \App\Support\LeakGuard::isCanaryUser((int) $i)));
            $centres = DB::table('centres')->where('agency_id', $aid)->pluck('name', 'id');
            $guests = Walkie::guests($aid);
            // Who is "on now" (the screen lists them first): clocked in, or a phone with the walkie listener.
            $onShift = array_flip(Walkie::onShift($ids));
            $listening = array_flip(DB::table('walkie_devices')->whereIn('user_id', $ids ?: [0])->whereNotNull('push_token')
                ->pluck('user_id')->map(fn ($v) => (int) $v)->all());
            $roles = [];
            foreach (DB::table('role_assignments')->whereIn('user_id', $ids ?: [0])->where('active', 1)->whereIn('role', Walkie::STAFF)
                ->where(fn ($w) => $w->where('agency_id', $aid)->orWhereIn('centre_id', $centres->keys()->all() ?: [0]))->get(['user_id', 'role', 'centre_id']) as $r) {
                $roles[(int) $r->user_id]['r'][$r->role] = true;
                if ($r->centre_id && isset($centres[$r->centre_id])) $roles[(int) $r->user_id]['c'][$centres[$r->centre_id]] = true;
            }
            foreach (DB::table('users')->whereIn('id', $ids ?: [0])->orderBy('first_name')->get(['id', 'first_name', 'last_name', 'preferred_name', 'photo_url', 'sex']) as $u) {
                $rs = array_keys($roles[(int) $u->id]['r'] ?? []);
                usort($rs, fn ($a, $b) => array_search($a, Walkie::STAFF, true) <=> array_search($b, Walkie::STAFF, true));
                $key = Walkie::dmKey($me, (int) $u->id);
                $f = $floor[$key] ?? null;
                $people[] = ['id' => (int) $u->id, 'key' => $key, 'name' => trim((($u->preferred_name ?: $u->first_name) ?? '') . ' ' . ($u->last_name ?? '')),
                    'photo_url' => $u->photo_url, 'sex' => $u->sex, 'role' => in_array((int) $u->id, $guests, true) ? 'Super admin' : (self::ROLE_LABEL[$rs[0] ?? ''] ?? ''),
                    'centres' => array_keys($roles[(int) $u->id]['c'] ?? []), 'talking' => $f && (int) $f->speaker_user_id !== $me ? Walkie::firstName((int) $f->speaker_user_id) : null,
                    'on_shift' => isset($onShift[(int) $u->id]), 'listening' => isset($listening[(int) $u->id])];
            }
        }
        $p = DB::table('walkie_prefs')->where('user_id', $me)->first();

        return response()->json([
            'enabled' => $s['enabled'], 'me' => ['id' => $me, 'kind' => $who['kind'], 'name' => Walkie::firstName($me)],
            'bell' => Walkie::bellPath($me), 'bell_key' => base64_encode(Walkie::bellKey($me)), 'channels' => $channels, 'people' => $people,
            'prefs' => ['dnd' => Walkie::dnd($me), 'dnd_until' => $p && $p->dnd ? self::local($p->dnd_until, $aid) : null, 'sounds' => Walkie::sounds($me), 'vibrate' => self::vibrate($me)] + Walkie::audio($me),
            'settings' => $isAdmin ? $s : ['listen' => $s['listen'], 'retention_days' => $s['retention_days'], 'emergency' => $s['emergency'], 'emergency_name' => $s['emergency_name']],
            'can_admin' => $isAdmin, 'can_channels' => $s['enabled'] && Walkie::canManage($who), 'rate' => Walkie::SAMPLE_RATE, 'max_secs' => Walkie::MAX_SECS,
            'last' => self::lastFor($p, $aid, $channels, $people),
        ] + self::unplayed($aid, $me));
    }

    /**
     * The top-bar 📻 badge (2026-11-28): finished talks sent to me that I have not played yet - the same rows the
     * Recent talks list marks "New" (not heard, not "busy"; missed while on Do not disturb or off shift count too) -
     * and the newest of them for "▶ Play latest". Only this agency's talks (the person's active agency).
     */
    /**
     * THE LAST CHAT (2026-11-28, Anthony: "when using walkie talkie and selected a user to chat keep that as the last chat
     * to make it easier to continue talking"): the person or channel last talked to or picked, per agency
     * (walkie_prefs.last_targets). Saved on every talk (start) and every pick (PUT walkie/prefs {last}); handed back by
     * me() only while still reachable - someone who left or moved out of reach falls back to the default channel.
     */
    /** "Walkie vibration" on? (walkie_prefs.vibrate, on unless turned off; 2026-11-28) */
    private static function vibrate(int $uid): bool
    {
        $v = DB::table('walkie_prefs')->where('user_id', $uid)->value('vibrate');

        return $v === null ? true : (bool) $v;
    }

    private static function lastFor($p, int $aid, array $channels, array $people): ?string
    {
        $all = $p && ! empty($p->last_targets) ? (json_decode((string) $p->last_targets, true) ?: []) : [];
        $k = (string) ($all[(string) $aid] ?? '');
        if ($k === '') return null;
        foreach ($channels as $c) if ($c['key'] === $k) return $c['can_talk'] && ! $c['emergency'] ? $k : null;
        foreach ($people as $x) if ($x['key'] === $k) return $k;

        return null;
    }

    private static function setLast(int $me, int $aid, string $key): void
    {
        $p = DB::table('walkie_prefs')->where('user_id', $me)->first();
        $all = $p && ! empty($p->last_targets) ? (json_decode((string) $p->last_targets, true) ?: []) : [];
        if (($all[(string) $aid] ?? null) === $key) return;
        $all[(string) $aid] = $key;
        $set = ['last_targets' => json_encode($all), 'updated_at' => now()];
        if (! $p) $set['created_at'] = now();
        DB::table('walkie_prefs')->updateOrInsert(['user_id' => $me], $set);
    }

    public static function unplayed(int $aid, int $me): array
    {
        $q = DB::table('walkie_recipients as r')->join('walkie_transmissions as t', 't.id', '=', 'r.transmission_id')
            ->where('r.user_id', $me)->where('t.agency_id', $aid)->where('t.status', 'done')->where('t.speaker_user_id', '<>', $me)
            ->whereNotIn('r.status', ['heard', 'busy']);
        $n = (clone $q)->count();
        $cols = ['t.id', 't.speaker_user_id', 't.to_user_id', 't.channel', 't.channel_label', 't.emergency', 't.duration_ms', 't.started_at'];
        $t = $n ? $q->orderByDesc('t.started_at')->orderByDesc('t.id')->first($cols) : null;
        // 2026-11-28 (Anthony: "it shows play latest and nothing now but I had a few messages come in"): the phone app
        // plays every talk as it arrives, which marks it heard, so the unplayed-only rule always said "Nothing new".
        // With nothing unplayed, Play latest replays the newest talk sent to me (already heard) - still only this
        // agency's, never my own, and only while its recording exists (retention deletes the transmission row).
        $heard = false;
        if (! $t) {
            $t = DB::table('walkie_recipients as r')->join('walkie_transmissions as t', 't.id', '=', 'r.transmission_id')
                ->where('r.user_id', $me)->where('t.agency_id', $aid)->where('t.status', 'done')->where('t.speaker_user_id', '<>', $me)
                ->orderByDesc('t.started_at')->orderByDesc('t.id')->first($cols);
            $heard = (bool) $t;
        }

        return ['unplayed' => $n, 'latest' => $t ? [
            'heard' => $heard,
            'id' => (int) $t->id, 'from' => Walkie::firstName((int) $t->speaker_user_id),
            'label' => $t->to_user_id ? 'Direct' : (string) $t->channel_label, 'back' => Walkie::dmKey($me, (int) $t->speaker_user_id),
            'emergency' => (bool) $t->emergency, 'seconds' => round((int) $t->duration_ms / 1000, 1),
            'ago_s' => max(0, now()->getTimestamp() - \Carbon\Carbon::parse((string) $t->started_at, config('app.timezone'))->getTimestamp()),
        ] : null];
    }

    /** POST walkie/talk {channel} - take the floor and start a transmission. 409 when someone else is talking. */
    /*
     * SENT AND RECEIVED (2026-12-04, Anthony: "add an indicator the walkie-talkie to show that the message was sent or
     * waiting to be sent or error ... sent and received"). The page now keeps every piece of a talk until the server has
     * it, retries what did not arrive, and holds a talk made with no connection until it can send it. So a start can be
     * sent twice: its answer was lost, or the page is sending a held talk again. `ref` (the page's own id for the talk)
     * makes that safe - the second start gets the first one's answer, never a second talk. `replaces` (a talk of mine
     * that the server closed before all of it arrived, e.g. the connection dropped for longer than the 20 s sweep) is
     * deleted once the complete copy has started, so people get the whole talk once rather than a broken one and a whole one.
     */
    public function start(Request $request): JsonResponse
    {
        $me = (int) $request->user()->id;
        $ref = substr((string) preg_replace('/[^A-Za-z0-9-]/', '', (string) $request->input('ref', '')), 0, 40);
        if ($ref === '') return $this->startTalk($request);
        $ck = 'walkie-ref:' . $me . ':' . $ref;

        return Cache::lock($ck . ':l', 20)->block(10, function () use ($request, $ck) {
            $prev = Cache::get($ck);
            if (is_array($prev)) return response()->json($prev + ['again' => true]);
            $res = $this->startTalk($request);
            if ($res->getStatusCode() === 200) Cache::put($ck, $res->getData(true), now()->addHours(2));

            return $res;
        });
    }

    private function startTalk(Request $request): JsonResponse
    {
        [$aid, $me, $who] = $this->ctx($request);
        $s = $this->needOn($aid);
        $key = (string) $request->input('channel', '');
        $label = '';
        $to = null;
        $emergency = false;
        $centre = null;
        if (($o = Walkie::dmOther($key, $me)) !== null) {
            abort_unless(in_array($o, Walkie::reach($aid, $me, $who), true), 404, 'That person was not found.');
            $to = $o;
            $label = 'Direct';
        } else {
            $ch = Walkie::channels($aid, $me, $who)[$key] ?? null;
            abort_unless($ch, 404, 'That channel was not found.');
            abort_unless($ch['can_talk'], 403, $key === 'agency' ? 'Only admins can talk to all staff.' : 'You can listen to this channel but not talk on it.');
            $label = $ch['label'];
            $emergency = (bool) $ch['emergency'];
            $centre = $ch['centre_id'] ?? null;
        }

        // THE FIRST PIECE RIDES WITH THE START (2026-11-28, latency): the page cuts a short first piece (~0.2 s) and
        // sends it here, so it is on disk before the doorbells ring - one round trip instead of start-then-chunk.
        $first = null;
        if ($request->filled('first')) {
            $first = base64_decode((string) $request->input('first'), true);
            abort_unless($first !== false && $first !== '' && strlen($first) <= self::CHUNK_MAX, 422, 'That piece of audio could not be read.');
        }
        $liveDir = bin2hex(random_bytes(16));
        $liveKey = base64_encode(random_bytes(32));
        $busy = null;
        $txId = DB::transaction(function () use ($aid, $key, $me, $label, $to, $emergency, $centre, $liveDir, $liveKey, &$busy) {
            DB::table('walkie_floor')->insertOrIgnore(['agency_id' => $aid, 'channel' => $key]);
            $f = DB::table('walkie_floor')->where('agency_id', $aid)->where('channel', $key)->lockForUpdate()->first();
            if ($f && $f->speaker_user_id && (int) $f->speaker_user_id !== $me && $f->until && strtotime((string) $f->until) > time()) {
                $busy = (int) $f->speaker_user_id;

                return 0;
            }
            $now = now();
            $id = (int) DB::table('walkie_transmissions')->insertGetId([
                'agency_id' => $aid, 'channel' => $key, 'channel_label' => $label, 'centre_id' => $centre, 'speaker_user_id' => $me,
                'to_user_id' => $to, 'emergency' => $emergency, 'status' => 'live', 'live_dir' => $liveDir,
                'live_key' => Sensitive::seal($liveKey, 'text'), 'started_at' => $now, 'last_chunk_at' => $now,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('walkie_floor')->where('agency_id', $aid)->where('channel', $key)
                ->update(['transmission_id' => $id, 'speaker_user_id' => $me, 'until' => $now->copy()->addSeconds(Walkie::FLOOR_SECS)]);

            return $id;
        });
        if (! $txId) {
            return response()->json(['message' => Walkie::firstName((int) $busy) . ' is talking. Try again in a moment.', 'talking' => Walkie::firstName((int) $busy)], 409);
        }
        if (! $emergency) rescue(fn () => self::setLast($me, $aid, $key), null, false);

        // Who hears it: the channel's people, less Do not disturb (and, when the agency chose it, people not clocked in).
        // The emergency channel always plays.
        $members = Walkie::members($aid, $key, $me);
        $onShift = $s['listen'] === 'on_shift' && ! $emergency ? Walkie::onShift($members) : null;
        $rows = [];
        $sent = [];
        foreach ($members as $u) {
            $st = 'sent';
            if (! $emergency && Walkie::dnd($u)) $st = 'dnd';
            elseif ($onShift !== null && ! in_array($u, $onShift, true)) $st = 'off_shift';
            $rows[] = ['transmission_id' => $txId, 'user_id' => $u, 'status' => $st];
            if ($st === 'sent') $sent[] = $u;
        }
        foreach (array_chunk($rows, 500) as $part) DB::table('walkie_recipients')->insert($part);
        $txSet = ['recipients' => count($sent)];
        if ($first !== null) {
            DB::table('walkie_chunks')->insertOrIgnore(['transmission_id' => $txId, 'seq' => 0, 'data' => Sensitive::seal(base64_encode($first), 'text'), 'created_at' => now()]);
            Walkie::writeLive($liveDir, $liveKey, 0, $first);
            $txSet['chunks'] = 1;
        }
        DB::table('walkie_transmissions')->where('id', $txId)->update($txSet);
        $old = (int) $request->input('replaces', 0);
        if ($old > 0 && $old !== $txId) rescue(fn () => self::dropMine($old, $me, $aid), null, false);
        // The ring carries the talk (sealed per person, Walkie::bellKey): an open tab plays without asking walkie/inbox.
        $wakeLabel = $to ? 'Direct' : $label;
        $fromName = Walkie::firstName($me);
        $startedAt = (string) DB::table('walkie_transmissions')->where('id', $txId)->value('started_at');
        // ONLY PLAIN TEXT AND NUMBERS GO INTO THE AFTER-RESPONSE JOB (2026-11-28 fix). dispatch()->afterResponse() still
        // serialises the closure to JSON (SyncQueue::createPayload). The first version captured a row-closure that
        // itself captured $first - raw mu-law bytes - so json_encode failed ("Malformed UTF-8"), the job never ran and
        // NO phone got its walkie push (69 talks, 04:33-16:39 UTC). $base is plain strings / ints / bools.
        $base = ['id' => $txId, 'from' => $fromName, 'from_id' => $me, 'label' => $wakeLabel, 'emergency' => $emergency, 'done' => false,
            'chunks' => $first !== null ? 1 : 0, 'live' => '/wt/' . $liveDir . '/', 'key' => $liveKey, 'started_at' => $startedAt];
        $dmFrom = $to ? $me : null;
        Walkie::ring($sent, fn (int $u) => $base + ['channel' => $dmFrom ? Walkie::dmKey($u, $dmFrom) : $key]);
        if ($sent) {
            dispatch(function () use ($aid, $sent, $txId, $me, $wakeLabel, $emergency, $base, $dmFrom, $key) {
                WalkiePush::wake($aid, $sent, $txId, $me, $wakeLabel, $emergency,
                    fn (int $u) => $base + ['channel' => $dmFrom ? Walkie::dmKey($u, $dmFrom) : $key]);
            })->afterResponse();
        }

        return response()->json(['id' => $txId, 'recipients' => count($sent), 'skipped' => count($members) - count($sent), 'emergency' => $emergency, 'first' => $first !== null]);
    }

    /** A talk of mine (this agency, the last 2 hours) that a complete re-send replaces: gone, files and all. */
    private static function dropMine(int $id, int $me, int $aid): void
    {
        $t = DB::table('walkie_transmissions')->where('id', $id)->where('speaker_user_id', $me)->where('agency_id', $aid)
            ->where('started_at', '>=', now()->subHours(2))->first(['id', 'channel', 'live_dir', 'live_swept_at']);
        if (! $t) return;
        DB::table('walkie_floor')->where('agency_id', $aid)->where('channel', $t->channel)->where('transmission_id', $id)
            ->update(['speaker_user_id' => null, 'transmission_id' => null, 'until' => null]);
        if (! $t->live_swept_at && $t->live_dir) Walkie::dropLive((string) $t->live_dir);
        DB::table('walkie_recipients')->where('transmission_id', $id)->delete();
        DB::table('walkie_chunks')->where('transmission_id', $id)->delete();
        DB::table('walkie_transmissions')->where('id', $id)->delete();
    }

    private function myLive(int $id, int $me): object
    {
        $t = DB::table('walkie_transmissions')->where('id', $id)->where('speaker_user_id', $me)->first();
        abort_unless($t, 404, 'That talk was not found.');

        return $t;
    }

    /** POST walkie/talk/{id}/chunk {seq, data: base64 mu-law} */
    public function chunk(Request $request, int $id): JsonResponse
    {
        $me = (int) $request->user()->id;
        $t = $this->myLive($id, $me);
        if ($t->status !== 'live') return response()->json(['stop' => true, 'ended' => true, 'message' => 'This talk has ended.']);
        $seq = (int) $request->input('seq', -1);
        $raw = base64_decode((string) $request->input('data', ''), true);
        abort_unless($seq >= 0 && $seq < Walkie::MAX_PIECES && $raw !== false && $raw !== '' && strlen($raw) <= self::CHUNK_MAX, 422, 'That piece of audio could not be read.');
        $key = (string) Sensitive::open((string) $t->live_key);
        $ins = DB::table('walkie_chunks')->insertOrIgnore(['transmission_id' => $id, 'seq' => $seq, 'data' => Sensitive::seal(base64_encode($raw), 'text'), 'created_at' => now()]);
        if ($ins) Walkie::writeLive((string) $t->live_dir, $key, $seq, $raw);
        $now = now();
        DB::table('walkie_transmissions')->where('id', $id)->update(['chunks' => DB::raw('GREATEST(chunks, ' . ($seq + 1) . ')'), 'last_chunk_at' => $now]);
        DB::table('walkie_floor')->where('agency_id', $t->agency_id)->where('channel', $t->channel)->where('transmission_id', $id)
            ->update(['until' => $now->copy()->addSeconds(Walkie::FLOOR_SECS)]);
        $stop = strtotime((string) $t->started_at) + Walkie::MAX_SECS <= time();

        return response()->json(['ok' => true, 'stop' => $stop]);
    }

    /** POST walkie/talk/{id}/end {chunks} */
    public function end(Request $request, int $id): JsonResponse
    {
        $me = (int) $request->user()->id;
        $t = $this->myLive($id, $me);
        // Cancel / a microphone that picked nothing up (2026-12-04): the part that got here goes, rather than being
        // played to people as a silent or broken talk.
        if ($request->boolean('discard')) { self::dropMine($id, $me, (int) $t->agency_id); return response()->json(['ok' => true, 'discarded' => true]); }
        $diag = $request->input('diag');
        if (is_array($diag)) {
            $keep = [];
            foreach (['ns', 'ec', 'agc', 'sr', 'ch', 'lead_ms', 'zero_pct', 'rms_db', 'app', 'warm', 'hp', 'nf_db'] as $k) {
                if (array_key_exists($k, $diag) && (is_scalar($diag[$k]) || $diag[$k] === null)) $keep[$k] = is_string($diag[$k]) ? substr($diag[$k], 0, 24) : $diag[$k];
            }
            rescue(fn () => DB::table('walkie_transmissions')->where('id', $id)->update(['mic_diag' => substr(json_encode($keep), 0, 400)]), null, false);
        }
        if ($t->status === 'done') return response()->json(['ok' => true, 'duration_ms' => (int) $t->duration_ms, 'kept' => true, 'already' => true]);
        $want = max(0, min(Walkie::MAX_PIECES, (int) $request->input('chunks', 0)));
        // The last piece may still be on its way: wait for it, briefly.
        for ($i = 0; $i < 8 && $want > 0 && DB::table('walkie_chunks')->where('transmission_id', $id)->count() < $want; $i++) usleep(200000);
        $r = self::finish($id);

        return response()->json(['ok' => true] + $r);
    }

    /**
     * The talk is over (the speaker let go, or kt:walkie-sweep found it silent): fold the pieces into one sealed
     * recording, tell live listeners how many pieces there are, free the channel, audit it. Nothing said = no record.
     */
    public static function finish(int $id): array
    {
        $t = DB::table('walkie_transmissions')->where('id', $id)->first(['id', 'agency_id', 'channel', 'channel_label', 'speaker_user_id', 'to_user_id', 'status', 'live_dir', 'recipients', 'emergency', 'started_at']);
        if (! $t || $t->status !== 'live') return ['duration_ms' => 0];
        $raw = '';
        $n = 0;
        foreach (DB::table('walkie_chunks')->where('transmission_id', $id)->orderBy('seq')->get(['seq', 'data']) as $c) {
            $raw .= (string) base64_decode((string) Sensitive::open((string) $c->data));
            $n = max($n, (int) $c->seq + 1);
        }
        DB::table('walkie_floor')->where('agency_id', $t->agency_id)->where('channel', $t->channel)->where('transmission_id', $id)
            ->update(['speaker_user_id' => null, 'transmission_id' => null, 'until' => null]);
        Walkie::endLive((string) $t->live_dir, $n);
        if ($raw === '') {
            DB::table('walkie_recipients')->where('transmission_id', $id)->delete();
            DB::table('walkie_transmissions')->where('id', $id)->delete();
            DB::table('walkie_chunks')->where('transmission_id', $id)->delete();

            return ['duration_ms' => 0, 'kept' => false];
        }
        $ms = (int) round(strlen($raw) * 1000 / Walkie::SAMPLE_RATE);
        DB::table('walkie_transmissions')->where('id', $id)->update(['status' => 'done', 'ended_at' => now(), 'chunks' => $n, 'duration_ms' => $ms,
            'audio' => Sensitive::seal(base64_encode($raw), 'text'), 'updated_at' => now()]);
        DB::table('walkie_chunks')->where('transmission_id', $id)->delete();
        Audit::write(['user_id' => (int) $t->speaker_user_id, 'agency_id' => (int) $t->agency_id, 'action' => 'walkie.talk',
            'entity_type' => 'walkie_transmission', 'entity_id' => $id,
            'payload' => ['channel' => $t->to_user_id ? 'Direct to ' . Walkie::fullName((int) $t->to_user_id) : $t->channel_label,
                'people' => (int) $t->recipients, 'seconds' => round($ms / 1000, 1), 'emergency' => (bool) $t->emergency]]);

        return ['duration_ms' => $ms, 'kept' => true];
    }

    /** The live talks for a person (web inbox and the phone listener share this). */
    public static function liveFor(int $uid): array
    {
        $rows = DB::table('walkie_recipients as r')->join('walkie_transmissions as t', 't.id', '=', 'r.transmission_id')
            ->where('r.user_id', $uid)->where('r.status', 'sent')
            // 2026-11-29 (no 60 s limit any more): a talk still being spoken counts however long ago it started
            ->where(fn ($q) => $q->where(fn ($l) => $l->where('t.status', 'live')->where('t.last_chunk_at', '>=', now()->subSeconds(30)))
                ->orWhere(fn ($e) => $e->where('t.started_at', '>=', now()->subSeconds(90))->where('t.ended_at', '>=', now()->subSeconds(40))))
            ->orderBy('t.id')->limit(10)
            ->get(['t.id', 't.channel', 't.channel_label', 't.speaker_user_id', 't.to_user_id', 't.emergency', 't.status', 't.live_dir', 't.live_key', 't.chunks', 't.started_at']);
        if ($rows->isNotEmpty()) rescue(fn () => DB::table('walkie_recipients')->where('user_id', $uid)->whereIn('transmission_id', $rows->pluck('id')->all())
            ->whereNull('received_at')->update(['received_at' => now()]), null, false);   // received (2026-12-04)
        $out = [];
        foreach ($rows as $t) {
            $out[] = ['id' => (int) $t->id, 'from' => Walkie::firstName((int) $t->speaker_user_id), 'from_id' => (int) $t->speaker_user_id,
                'label' => $t->to_user_id ? 'Direct' : (string) $t->channel_label, 'channel' => $t->to_user_id ? Walkie::dmKey($uid, (int) $t->speaker_user_id) : (string) $t->channel,
                'emergency' => (bool) $t->emergency, 'done' => $t->status !== 'live', 'chunks' => (int) $t->chunks,
                'live' => '/wt/' . $t->live_dir . '/', 'key' => (string) Sensitive::open((string) $t->live_key), 'started_at' => (string) $t->started_at];
        }

        return $out;
    }

    /** GET walkie/inbox - live talks to me, and quick replies to my own talks. */
    public function inbox(Request $request): JsonResponse
    {
        [$aid, $me] = $this->ctx($request);
        $replies = DB::table('walkie_recipients as r')->join('walkie_transmissions as t', 't.id', '=', 'r.transmission_id')
            ->where('t.speaker_user_id', $me)->where('t.agency_id', $aid)->where('r.status', 'busy')->where('r.replied_at', '>=', now()->subMinutes(2))
            ->get(['r.user_id', 'r.replied_at', 't.id'])->map(fn ($r) => ['tx' => (int) $r->id, 'from' => Walkie::firstName((int) $r->user_id), 'at' => self::local($r->replied_at, $aid)])->values()->all();

        // "Busy, can't talk" answers to my no-answer alerts (2026-11-29), and the alerts sent to me in the last 30 s.
        foreach ((array) Cache::get('walkie-nreply:' . $me, []) as $x) {
            if (($x['at_ts'] ?? 0) >= time() - 120 && (int) ($x['agency'] ?? 0) === $aid) $replies[] = ['tx' => 'n' . (int) $x['n'], 'from' => (string) $x['from'], 'at' => self::local(date('Y-m-d H:i:s', (int) $x['at_ts']), $aid)];
        }

        return response()->json(['live' => array_values(array_filter(self::liveFor($me), fn ($x) => true)), 'replies' => $replies, 'nudges' => self::nudgesFor($aid, $me)] + self::unplayed($aid, $me));
    }

    /**
     * GET walkie/tx/{id}/receipts (2026-12-04) - for the person who spoke it, in the agency they are active in, and no one
     * else: how many it went to, how many it reached (received) and heard, and who (colleagues' names - the same people
     * the channel already shows them). People on Do not disturb / not on shift are counted, not listed as missing.
     */
    public function receipts(Request $request, int $id): JsonResponse
    {
        [$aid, $me] = $this->ctx($request);
        $t = DB::table('walkie_transmissions')->where('id', $id)->where('agency_id', $aid)->where('speaker_user_id', $me)->first(['id', 'status', 'recipients']);
        abort_unless($t, 404, 'That talk was not found.');
        $n = ['received' => 0, 'heard' => 0, 'busy' => 0, 'dnd' => 0, 'off_shift' => 0];
        $people = [];
        foreach (DB::table('walkie_recipients')->where('transmission_id', $id)->limit(1000)->get(['user_id', 'status', 'received_at']) as $r) {
            if ($r->status === 'dnd' || $r->status === 'off_shift') { $n[$r->status]++; continue; }
            $st = $r->status === 'busy' ? 'busy' : ($r->status === 'heard' ? 'heard' : ($r->received_at ? 'received' : 'sent'));
            if ($st !== 'sent') $n['received']++;
            if ($st === 'heard' || $st === 'busy') $n['heard']++;
            if ($st === 'busy') $n['busy']++;
            $people[] = ['name' => Walkie::fullName((int) $r->user_id), 'state' => $st];
        }
        $rank = ['sent' => 0, 'received' => 1, 'busy' => 2, 'heard' => 3];
        usort($people, fn ($a, $b) => [$rank[$a['state']], $a['name']] <=> [$rank[$b['state']], $b['name']]);

        return response()->json(['id' => (int) $t->id, 'live' => $t->status === 'live', 'recipients' => (int) $t->recipients] + $n + ['people' => $people]);
    }

    /** POST walkie/tx/{id}/heard {busy, got} - played it (or: "Busy, can't talk"); got = it only reached this device. */
    public function heard(Request $request, int $id): JsonResponse
    {
        $me = (int) $request->user()->id;

        return response()->json(self::markHeard($id, $me, (bool) $request->boolean('busy'), (bool) $request->boolean('got')));
    }

    public static function markHeard(int $id, int $me, bool $busy, bool $got = false): array
    {
        $r = DB::table('walkie_recipients')->where('transmission_id', $id)->where('user_id', $me)->first();
        abort_unless($r, 404, 'That talk was not found.');
        $now = now();
        if ($got && ! $busy) {   // RECEIVED only (2026-12-04): the talk reached this device; heard comes when it plays
            if (! $r->received_at) DB::table('walkie_recipients')->where('id', $r->id)->whereNull('received_at')->update(['received_at' => $now]);

            return ['ok' => true];
        }
        DB::table('walkie_recipients')->where('id', $r->id)->update(['status' => $busy ? 'busy' : ($r->status === 'busy' ? 'busy' : 'heard'),
            'heard_at' => $r->heard_at ?: $now, 'replied_at' => $busy ? $now : $r->replied_at, 'received_at' => $r->received_at ?: $now]);
        if ($busy && $r->status !== 'busy') {
            $t = DB::table('walkie_transmissions')->where('id', $id)->first(['speaker_user_id', 'agency_id']);
            if ($t) {
                Walkie::ring([(int) $t->speaker_user_id]);
                $name = Walkie::firstName($me);
                rescue(fn () => app(FcmService::class)->sendToUser((int) $t->speaker_user_id, '📻 ' . $name . ' can\'t talk right now', 'Walkie-talkie reply.', '#walkie'), null, false);
                Audit::write(['user_id' => $me, 'agency_id' => (int) $t->agency_id, 'action' => 'walkie.busy', 'entity_type' => 'walkie_transmission', 'entity_id' => $id,
                    'payload' => ['to' => Walkie::fullName((int) $t->speaker_user_id)]]);
            }
        }

        return ['ok' => true];
    }

    /**
     * GET walkie/history?channel=&scope=all|to_me|mine - talks I gave or was sent, newest first (within the agency's
     * retention). Each row carries what the "Recent talks" list shows: who (name, photo), to whom, how long ago,
     * whether I have heard it, and the channel to talk back on (2026-11-27 redesign).
     */
    public function history(Request $request): JsonResponse
    {
        [$aid, $me] = $this->ctx($request);
        $q = DB::table('walkie_transmissions as t')->where('t.agency_id', $aid)->where('t.status', 'done')
            ->where(fn ($w) => $w->where('t.speaker_user_id', $me)->orWhereExists(fn ($x) => $x->from('walkie_recipients as r')
                ->whereColumn('r.transmission_id', 't.id')->where('r.user_id', $me)));
        $ch = (string) $request->query('channel', '');
        if ($ch !== '') $q->where('t.channel', $ch);
        $scope = (string) $request->query('scope', 'all');
        if ($scope === 'mine') $q->where('t.speaker_user_id', $me);
        elseif ($scope === 'to_me') $q->where('t.speaker_user_id', '<>', $me);
        $rows = $q->orderByDesc('t.started_at')->orderByDesc('t.id')->limit(150)->get(['t.id', 't.channel', 't.channel_label', 't.speaker_user_id', 't.to_user_id', 't.emergency', 't.duration_ms', 't.recipients', 't.started_at']);
        $ids = $rows->pluck('id')->all();
        $mine = DB::table('walkie_recipients')->whereIn('transmission_id', $ids ?: [0])->where('user_id', $me)->pluck('status', 'transmission_id');
        $stats = DB::table('walkie_recipients')->whereIn('transmission_id', $ids ?: [0])->select('transmission_id', 'status', DB::raw('count(*) n'))
            ->groupBy('transmission_id', 'status')->get()->groupBy('transmission_id');
        $rcv = DB::table('walkie_recipients')->whereIn('transmission_id', $ids ?: [0])->whereIn('status', ['sent', 'heard', 'busy'])
            ->where(fn ($w) => $w->whereNotNull('received_at')->orWhereIn('status', ['heard', 'busy']))
            ->select('transmission_id', DB::raw('count(*) n'))->groupBy('transmission_id')->pluck('n', 'transmission_id');
        $people = DB::table('users')->whereIn('id', $rows->pluck('speaker_user_id')->merge($rows->pluck('to_user_id'))->filter()->unique()->all() ?: [0])
            ->get(['id', 'first_name', 'last_name', 'preferred_name', 'photo_url', 'sex'])->keyBy('id');
        $nameOf = fn ($id) => ($u = $people[(int) $id] ?? null) ? trim((($u->preferred_name ?: $u->first_name) ?? '') . ' ' . ($u->last_name ?? '')) : '';
        $nowTs = now()->getTimestamp();
        $out = [];
        foreach ($rows as $t) {
            $isMine = (int) $t->speaker_user_id === $me;
            $sp = $people[(int) $t->speaker_user_id] ?? null;
            $dm = $t->to_user_id ? Walkie::dmKey((int) $t->speaker_user_id, (int) $t->to_user_id) : null;
            $myStatus = $mine[$t->id] ?? null;
            $extra = [
                'from_id' => (int) $t->speaker_user_id, 'from_name' => $nameOf($t->speaker_user_id), 'from_photo' => $sp->photo_url ?? null, 'from_sex' => $sp->sex ?? null,
                'to_label' => $t->to_user_id ? ($isMine ? $nameOf($t->to_user_id) : 'You') : (string) $t->channel_label,
                'back' => $isMine ? ($dm ?: (string) $t->channel) : Walkie::dmKey($me, (int) $t->speaker_user_id),
                'played' => $isMine || in_array($myStatus, ['heard', 'busy'], true),
                'ago_s' => max(0, $nowTs - \Carbon\Carbon::parse((string) $t->started_at, config('app.timezone'))->getTimestamp()),
            ];
            $st = [];
            foreach ($stats[$t->id] ?? [] as $s) $st[$s->status] = (int) $s->n;
            $out[] = ['id' => (int) $t->id, 'channel' => $t->to_user_id ? Walkie::dmKey((int) $t->speaker_user_id, (int) $t->to_user_id) : $t->channel,
                'label' => $t->to_user_id ? ($isMine ? 'To ' . Walkie::fullName((int) $t->to_user_id) : 'To you') : $t->channel_label,
                'from' => $isMine ? 'You' : Walkie::fullName((int) $t->speaker_user_id), 'mine' => $isMine, 'emergency' => (bool) $t->emergency,
                'seconds' => round((int) $t->duration_ms / 1000, 1), 'at' => self::local($t->started_at, $aid), 'my_status' => $mine[$t->id] ?? null,
                'heard' => $isMine ? (($st['heard'] ?? 0) + ($st['busy'] ?? 0)) : null, 'busy' => $isMine ? ($st['busy'] ?? 0) : null,
                'sent' => $isMine ? (int) $t->recipients : null, 'received' => $isMine ? (int) ($rcv[$t->id] ?? 0) : null] + $extra;
        }

        return response()->json(['items' => $out, 'retention_days' => Walkie::settings($aid)['retention_days'],
            'today' => now()->setTimezone(\App\Support\AgencyTime::tz($aid))->format('Y-m-d')]);
    }

    /** GET walkie/tx/{id}/audio - the recording, for its speaker and the people it was sent to. Audited. */
    public function audio(Request $request, int $id): JsonResponse
    {
        [$aid, $me] = $this->ctx($request);
        $t = DB::table('walkie_transmissions')->where('id', $id)->where('agency_id', $aid)->where('status', 'done')->first(['id', 'speaker_user_id', 'audio', 'channel_label', 'to_user_id']);
        abort_unless($t && ((int) $t->speaker_user_id === $me || DB::table('walkie_recipients')->where('transmission_id', $id)->where('user_id', $me)->exists()), 404, 'That recording was not found.');
        if ((int) $t->speaker_user_id !== $me) {
            DB::table('walkie_recipients')->where('transmission_id', $id)->where('user_id', $me)->whereNull('heard_at')->update(['heard_at' => now(), 'received_at' => DB::raw('COALESCE(received_at, NOW())'), 'status' => DB::raw("IF(status='busy','busy','heard')")]);
        }
        Audit::write(['user_id' => $me, 'agency_id' => $aid, 'action' => 'walkie.listen', 'entity_type' => 'walkie_transmission', 'entity_id' => $id,
            'payload' => ['from' => Walkie::fullName((int) $t->speaker_user_id)]]);

        return response()->json(['rate' => Walkie::SAMPLE_RATE, 'codec' => 'mulaw', 'data' => (string) Sensitive::open((string) $t->audio)]);
    }

    /**
     * PUT walkie/prefs {dnd, minutes} and/or {sounds} and/or {speaker_vol, mic_vol, tone} (2026-11-29) - my own Do not disturb (minutes empty = until I turn it off) and
     * Walkie sounds (the radio beeps, 2026-11-27). Each is saved only when sent. Shown in My settings › Notifications.
     */
    public function prefs(Request $request): JsonResponse
    {
        [$aid, $me] = $this->ctx($request);
        $set = ['updated_at' => now()];
        if ($request->has('dnd')) {
            $on = $request->boolean('dnd');
            $min = (int) $request->input('minutes', 0);
            $until = $on && $min > 0 ? now()->addMinutes(min($min, 24 * 60)) : null;
            $set += ['dnd' => $on, 'dnd_until' => $until];
            Audit::write(['user_id' => $me, 'agency_id' => $aid, 'action' => 'walkie.dnd', 'entity_type' => 'user', 'entity_id' => $me,
                'payload' => ['do_not_disturb' => $on, 'until' => $until ? (string) $until : null]]);
        }
        if ($request->has('vibrate')) {   // "Walkie vibration" (2026-11-28)
            $set['vibrate'] = $request->boolean('vibrate');
            Audit::write(['user_id' => $me, 'agency_id' => $aid, 'action' => 'walkie.vibrate', 'entity_type' => 'user', 'entity_id' => $me,
                'payload' => ['walkie_vibrate' => $set['vibrate']]]);
        }
        // Speaker volume, mic volume and alert tone (2026-11-29). Out-of-range numbers are pulled in; an unknown tone is refused.
        $audio = [];
        if ($request->has('speaker_vol')) $audio['speaker_vol'] = max(0, min(200, (int) round((float) $request->input('speaker_vol'))));
        if ($request->has('mic_vol')) $audio['mic_vol'] = max(50, min(200, (int) round((float) $request->input('mic_vol'))));
        if ($request->has('tone')) {
            $tone = (string) $request->input('tone', '');
            abort_unless(in_array($tone, Walkie::TONES, true), 422, 'Pick one of the alert tones.');
            $audio['tone'] = $tone;
        }
        if ($audio) {
            $set += $audio;
            Audit::write(['user_id' => $me, 'agency_id' => $aid, 'action' => 'walkie.audio', 'entity_type' => 'user', 'entity_id' => $me,
                'payload' => $audio]);
        }
        // The phone's app build (2026-11-29): the page tells us after each load, so pushes know what the app can do
        // (walkie_devices.app_build was only written when the phone first signed up). Not a setting: not audited.
        if ($request->filled('app_build') && $request->filled('push_token')) {
            DB::table('walkie_devices')->where('user_id', $me)->where('push_token', mb_substr((string) $request->input('push_token'), 0, 2048))
                ->update(['app_build' => mb_substr((string) $request->input('app_build'), 0, 32), 'last_seen_at' => now()]);
        }
        if ($request->has('sounds')) {
            $set['sounds'] = $request->boolean('sounds');
            Audit::write(['user_id' => $me, 'agency_id' => $aid, 'action' => 'walkie.sounds', 'entity_type' => 'user', 'entity_id' => $me,
                'payload' => ['walkie_sounds' => $set['sounds']]]);
        }
        $last = null;
        if ($request->has('last')) {
            $k = (string) $request->input('last', '');
            [, , $who] = $this->ctx($request);
            if (($o = Walkie::dmOther($k, $me)) !== null) $ok = in_array($o, Walkie::reach($aid, $me, $who), true);
            else { $ch = Walkie::channels($aid, $me, $who)[$k] ?? null; $ok = $ch && $ch['can_talk'] && ! $ch['emergency']; }
            abort_unless($ok, 422, 'You cannot talk to them from here.');
            $last = $k;
        }
        if (count($set) > 1) {
            if (! DB::table('walkie_prefs')->where('user_id', $me)->exists()) $set['created_at'] = now();
            DB::table('walkie_prefs')->updateOrInsert(['user_id' => $me], $set);
        }
        if ($last !== null) self::setLast($me, $aid, $last);
        $p = DB::table('walkie_prefs')->where('user_id', $me)->first();

        return response()->json(['last' => $last, 'dnd' => Walkie::dnd($me), 'dnd_until' => $p && $p->dnd && $p->dnd_until ? self::local($p->dnd_until, $aid) : null, 'sounds' => Walkie::sounds($me), 'vibrate' => self::vibrate($me)] + Walkie::audio($me));
    }

    /** PUT walkie/settings - agency admins: on/off, listening, retention, emergency channel. */
    public function settings(Request $request): JsonResponse
    {
        [$aid, $me, , $isAdmin] = $this->ctx($request);
        abort_unless($isAdmin, 403, 'Only an agency admin can change this.');
        $before = Walkie::settings($aid);
        $after = Walkie::saveSettings($aid, $request->only(['enabled', 'listen', 'retention_days', 'emergency', 'emergency_name', 'emergency_talkers', 'educators_agency']));
        Audit::write(['user_id' => $me, 'agency_id' => $aid, 'action' => 'walkie.settings', 'entity_type' => 'agency', 'entity_id' => $aid,
            'payload' => ['before' => $before, 'after' => $after]]);

        return response()->json(['settings' => $after]);
    }

    // ---- custom channels (2026-11-28; how they work: Walkie::customFor) ---------------------------------------------

    /** id => name / photo / role label / centres, for the channel member picker. */
    private function peopleInfo(int $aid, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (! $ids) return [];
        $centres = DB::table('centres')->where('agency_id', $aid)->pluck('name', 'id');
        $guests = Walkie::guests($aid);
        $roles = [];
        foreach (DB::table('role_assignments')->whereIn('user_id', $ids)->where('active', 1)->whereIn('role', Walkie::STAFF)
            ->where(fn ($w) => $w->where('agency_id', $aid)->orWhereIn('centre_id', $centres->keys()->all() ?: [0]))->get(['user_id', 'role', 'centre_id']) as $r) {
            $roles[(int) $r->user_id]['r'][$r->role] = true;
            if ($r->centre_id && isset($centres[$r->centre_id])) $roles[(int) $r->user_id]['c'][$centres[$r->centre_id]] = true;
        }
        $out = [];
        foreach (DB::table('users')->whereIn('id', $ids)->orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'preferred_name', 'photo_url', 'sex']) as $u) {
            $rs = array_keys($roles[(int) $u->id]['r'] ?? []);
            usort($rs, fn ($a, $b) => array_search($a, Walkie::STAFF, true) <=> array_search($b, Walkie::STAFF, true));
            $out[(int) $u->id] = ['id' => (int) $u->id, 'name' => trim((($u->preferred_name ?: $u->first_name) ?? '') . ' ' . ($u->last_name ?? '')),
                'photo_url' => $u->photo_url, 'sex' => $u->sex,
                'role' => in_array((int) $u->id, $guests, true) ? 'Super admin' : (self::ROLE_LABEL[$rs[0] ?? ''] ?? ''),
                'centres' => array_keys($roles[(int) $u->id]['c'] ?? [])];
        }

        return $out;
    }

    /** Leak-guard canary people / channels are hidden from real people (they stay in for the canaries themselves). */
    private static function hideCanary(int $me, array $ids): array
    {
        if (\App\Support\LeakGuard::isCanaryUser($me)) return $ids;

        return array_values(array_filter($ids, fn ($i) => ! \App\Support\LeakGuard::isCanaryUser((int) $i)));
    }

    /**
     * GET walkie/channels - Manage channels: the custom channels this person may manage (admins: every one in the
     * agency; directors: those inside their own centres), each with its current members, and the people they may add.
     * Anyone else gets can_manage false and nothing else.
     */
    public function channelList(Request $request): JsonResponse
    {
        [$aid, $me, $who] = $this->ctx($request);
        if (! Walkie::canManage($who) || ! Walkie::settings($aid)['enabled']) {
            return response()->json(['can_manage' => false, 'items' => [], 'people' => [], 'icons' => Walkie::ICONS]);
        }
        $canary = \App\Support\LeakGuard::isCanaryUser($me);
        $rows = DB::table('walkie_channels')->where('agency_id', $aid)->whereNull('deleted_at')->orderBy('name')->get();
        $pick = self::hideCanary($me, Walkie::pickable($aid, $me, $who));
        $info = $this->peopleInfo($aid, $pick);
        $items = [];
        $cache = [];
        foreach ($rows as $c) {
            $scope = Walkie::decodeScope($c->scope_centres);
            if (! Walkie::mayManage($aid, $who, $scope)) continue;
            if (! $canary && $c->created_by && \App\Support\LeakGuard::isCanaryUser((int) $c->created_by)) continue;
            $sk = $scope === null ? '*' : implode(',', $scope);
            $ok = $cache[$sk] ??= Walkie::scopePeople($aid, $scope);
            $saved = Walkie::savedMembers((int) $c->id);
            $valid = self::hideCanary($me, array_values(array_intersect($saved, $ok)));
            $missing = array_values(array_diff($valid, array_keys($info)));
            $more = $missing ? $this->peopleInfo($aid, $missing) : [];
            $members = [];
            foreach ($valid as $u) if ($p = ($info[$u] ?? $more[$u] ?? null)) $members[] = $p;
            usort($members, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
            $items[] = ['id' => (int) $c->id, 'key' => 'custom:' . $c->id, 'name' => (string) $c->name,
                'icon' => in_array($c->icon, Walkie::ICONS, true) ? $c->icon : '📻', 'members' => $members,
                'left_out' => count($saved) - count(array_intersect($saved, $ok)), 'in_it' => in_array($me, $valid, true),
                'agency_wide' => $scope === null, 'updated_at' => self::local($c->updated_at, $aid)];
        }

        return response()->json(['can_manage' => true, 'items' => $items, 'people' => array_values($info), 'icons' => Walkie::ICONS,
            'max_members' => Walkie::MAX_MEMBERS, 'me' => $me]);
    }

    /** The checked name / icon / members of a save. Every member must be someone this manager may add (fails closed). */
    private function channelInput(Request $request, int $aid, int $me, array $who): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $request->input('name', '')));
        abort_unless($name !== '' && mb_strlen($name) <= 60, 422, 'Give the channel a name (up to 60 characters).');
        $icon = (string) $request->input('icon', '📻');
        if (! in_array($icon, Walkie::ICONS, true)) $icon = '📻';
        $raw = $request->input('members', []);
        abort_unless(is_array($raw), 422, 'Choose the people in this channel.');
        $ids = array_values(array_unique(array_filter(array_map('intval', $raw), fn ($v) => $v > 0)));
        abort_unless(count($ids) >= 2, 422, 'A channel needs at least two people.');
        abort_unless(count($ids) <= Walkie::MAX_MEMBERS, 422, 'A channel can have up to ' . Walkie::MAX_MEMBERS . ' people.');
        $ok = self::hideCanary($me, Walkie::pickable($aid, $me, $who));
        abort_unless(! array_diff($ids, $ok), 422, 'Someone in the list cannot be added: only your agency\'s staff you can reach on the walkie.');

        return [$name, $icon, $ids];
    }

    /** Write the member list (adds and removes) and audit the save. */
    private function saveMembers(int $aid, int $me, int $id, string $name, array $ids, string $action, array $before = []): void
    {
        $add = array_values(array_diff($ids, $before));
        $drop = array_values(array_diff($before, $ids));
        if ($drop) DB::table('walkie_channel_members')->where('channel_id', $id)->whereIn('user_id', $drop)->delete();
        foreach (array_chunk($add, 300) as $part) {
            DB::table('walkie_channel_members')->insertOrIgnore(array_map(fn ($u) => ['channel_id' => $id, 'user_id' => $u, 'added_by' => $me, 'created_at' => now()], $part));
        }
        Audit::write(['user_id' => $me, 'agency_id' => $aid, 'action' => $action, 'entity_type' => 'walkie_channel', 'entity_id' => $id,
            'payload' => ['channel' => $name, 'people' => count($ids), 'added' => Walkie::names(array_slice($add, 0, 50)), 'removed' => Walkie::names(array_slice($drop, 0, 50))]]);
    }

    /**
     * "YOU WERE ADDED" (2026-11-28, Anthony: a bell row + phone push, no email). One bell row per person NEWLY added -
     * never the person who added them, never a super admin (agency notices never reach a platform admin; AgencyOutsiders
     * drops outsiders in Notify::write too). Notify::write is the house path: it rings the phone, honours the person's
     * "Walkie-talkie channels" switch (StaffNotifyPrefs topic staff_walkie), the staff-only audience rule and the
     * test-agency block (a test agency gets the bell row, no push). First name of the adder only; tap opens the channel.
     */
    private static function notifyAdded(int $aid, int $me, int $id, string $name, string $icon, array $added): void
    {
        $to = array_values(array_filter(array_unique(array_map('intval', $added)), fn ($u) => $u > 0 && $u !== $me && ! Walkie::isPlatformAdmin($u)));
        if (! $to) return;
        $by = Walkie::firstName($me);
        $title = $by . ' added you to ' . (in_array($icon, Walkie::ICONS, true) ? $icon : '📻') . ' ' . $name;
        $rows = [];
        foreach ($to as $u) {
            $rows[] = ['user_id' => $u, 'agency_id' => $aid, 'type' => 'walkie_channel', 'title' => $title,
                'body' => 'Walkie-talkie channel · tap to open it.',
                'data' => json_encode(['link' => '#walkie?ch=custom:' . $id, 'channel' => 'custom:' . $id]), 'created_at' => now()];
        }
        rescue(fn () => \App\Support\Notify::write($rows), null, true);
    }

    /** POST walkie/channels {name, icon, members[]} - admins (agency-wide) and directors (their centres). */
    public function channelCreate(Request $request): JsonResponse
    {
        [$aid, $me, $who] = $this->ctx($request);
        $this->needOn($aid);
        abort_unless(Walkie::canManage($who), 403, 'Only agency admins and centre directors can make walkie channels.');
        [$name, $icon, $ids] = $this->channelInput($request, $aid, $me, $who);
        abort_unless(DB::table('walkie_channels')->where('agency_id', $aid)->whereNull('deleted_at')->count() < Walkie::MAX_CHANNELS, 422, 'Your agency has the most channels it can have. Delete one first.');
        $scope = Walkie::scopeFor($who);
        $id = DB::transaction(function () use ($aid, $me, $name, $icon, $ids, $scope) {
            $id = (int) DB::table('walkie_channels')->insertGetId(['agency_id' => $aid, 'name' => $name, 'icon' => $icon,
                'scope_centres' => $scope === null ? null : json_encode($scope), 'created_by' => $me, 'updated_by' => $me, 'created_at' => now(), 'updated_at' => now()]);
            $this->saveMembers($aid, $me, $id, $name, $ids, 'walkie.channel_created');

            return $id;
        });
        self::notifyAdded($aid, $me, $id, $name, $icon, $ids);

        return response()->json(['id' => $id, 'key' => 'custom:' . $id, 'name' => $name, 'members' => count($ids)], 201);
    }

    /** PUT walkie/channels/{id} {name, icon, members[]} */
    public function channelUpdate(Request $request, int $id): JsonResponse
    {
        [$aid, $me, $who] = $this->ctx($request);
        $this->needOn($aid);
        $c = Walkie::customRow($aid, $id);
        abort_unless($c && Walkie::mayManage($aid, $who, Walkie::decodeScope($c->scope_centres)), 404, 'That channel was not found.');
        [$name, $icon, $ids] = $this->channelInput($request, $aid, $me, $who);
        // The scope follows who saves it: a director's centres; an admin keeps the channel's scope while everyone fits
        // in it, and makes it agency-wide when they add someone from outside it.
        $old = Walkie::decodeScope($c->scope_centres);
        $scope = $who['kind'] === 'admin' ? ($old !== null && ! array_diff($ids, Walkie::scopePeople($aid, $old)) ? $old : null) : Walkie::scopeFor($who);
        $added = [];
        DB::transaction(function () use ($aid, $me, $id, $name, $icon, $ids, $scope, &$added) {
            $before = DB::table('walkie_channel_members')->where('channel_id', $id)->lockForUpdate()->pluck('user_id')->map(fn ($v) => (int) $v)->all();
            DB::table('walkie_channels')->where('id', $id)->update(['name' => $name, 'icon' => $icon,
                'scope_centres' => $scope === null ? null : json_encode($scope), 'updated_by' => $me, 'updated_at' => now()]);
            $this->saveMembers($aid, $me, $id, $name, $ids, 'walkie.channel_updated', $before);
            $added = array_values(array_diff($ids, $before));
        });
        self::notifyAdded($aid, $me, $id, $name, $icon, $added);   // only people NEW to the channel; a rename tells nobody

        return response()->json(['id' => $id, 'key' => 'custom:' . $id, 'name' => $name, 'members' => count($ids)]);
    }

    /** DELETE walkie/channels/{id} - gone for everyone; its old talks keep their name in Recent talks. */
    public function channelDelete(Request $request, int $id): JsonResponse
    {
        [$aid, $me, $who] = $this->ctx($request);
        $c = Walkie::customRow($aid, $id);
        abort_unless($c && Walkie::mayManage($aid, $who, Walkie::decodeScope($c->scope_centres)), 404, 'That channel was not found.');
        $n = 0;
        DB::transaction(function () use ($aid, $id, &$n) {
            DB::table('walkie_channels')->where('id', $id)->update(['deleted_at' => now(), 'updated_at' => now()]);
            $n = DB::table('walkie_channel_members')->where('channel_id', $id)->delete();
            DB::table('walkie_floor')->where('agency_id', $aid)->where('channel', 'custom:' . $id)->delete();
        });
        Audit::write(['user_id' => $me, 'agency_id' => $aid, 'action' => 'walkie.channel_deleted', 'entity_type' => 'walkie_channel', 'entity_id' => $id,
            'payload' => ['channel' => (string) $c->name, 'people' => $n]]);

        return response()->json(['ok' => true]);
    }

    // ---- the phone's listener (Android app 3.13+) -------------------------------------------------------------------

    /** POST walkie/device {push_token, platform, app_build} - this phone listens; returns its secret (shown once). */
    public function device(Request $request): JsonResponse
    {
        [$aid, $me] = $this->ctx($request);
        $tok = mb_substr(trim((string) $request->input('push_token', '')), 0, 2048);
        abort_unless($tok !== '', 422, 'The phone did not give a push token.');
        $platform = in_array($request->input('platform'), ['android', 'ios'], true) ? (string) $request->input('platform') : 'android';
        $secret = Str::random(48);
        DB::table('walkie_devices')->where('push_token', $tok)->delete();
        DB::table('walkie_devices')->insert(['user_id' => $me, 'platform' => $platform, 'secret_hash' => hash('sha256', $secret), 'push_token' => $tok,
            'app_build' => mb_substr((string) $request->input('app_build', ''), 0, 32) ?: null, 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        Audit::write(['user_id' => $me, 'agency_id' => $aid, 'action' => 'walkie.device', 'entity_type' => 'user', 'entity_id' => $me, 'payload' => ['platform' => $platform, 'listening' => true]]);

        return response()->json(['secret' => $secret]);
    }

    /** POST walkie/device/remove {push_token} - stop listening on this phone. */
    public function deviceRemove(Request $request): JsonResponse
    {
        $me = (int) $request->user()->id;
        $n = DB::table('walkie_devices')->where('user_id', $me)->where('push_token', (string) $request->input('push_token', ''))->delete();

        return response()->json(['removed' => $n]);
    }

    private static function deviceUser(Request $request): object
    {
        $s = (string) $request->header('X-KT-Walkie', '');
        $d = strlen($s) >= 32 ? DB::table('walkie_devices')->where('secret_hash', hash('sha256', $s))->first() : null;
        abort_unless($d, 401, 'This phone is not signed up for the walkie-talkie.');
        $u = DB::table('users')->where('id', $d->user_id)->whereNull('deleted_at')->first(['id', 'status']);
        abort_unless($u && $u->status !== 'deactivated', 401, 'This account is closed.');
        DB::table('walkie_devices')->where('id', $d->id)->update(['last_seen_at' => now()]);

        return $d;
    }

    /** GET walkie/device/wake (header X-KT-Walkie) - the phone's listener: live talks for its person, with keys. */
    public function wake(Request $request): JsonResponse
    {
        $d = self::deviceUser($request);

        return response()->json(['live' => self::liveFor((int) $d->user_id), 'dnd' => Walkie::dnd((int) $d->user_id), 'sounds' => Walkie::sounds((int) $d->user_id), 'vibrate' => self::vibrate((int) $d->user_id)] + Walkie::audio((int) $d->user_id));
    }

    /**
     * THE NO-ANSWER ALERT (2026-11-29, Anthony: "need to add alert option to alert other side if they are not answering
     * the walkie-talkie"). POST walkie/nudge {channel}: the person or channel you are talking to gets a loud ring, a
     * strong vibration, the rainbow edge and "<your first name> is trying to reach you on the walkie-talkie" with Reply
     * and Busy - in an open tab (the doorbell), the Android app (data push, even closed) and other phones (a plain
     * notification). The SAME reach as a talk (Walkie::reach / channels / members: staff only, centre scope, never
     * parents), never the emergency channel and never its push, Do not disturb respected, test agencies send no push.
     * One alert per speaker and target every NUDGE_GAP_SECS (429 with `wait`). Audited as walkie.nudge.
     * Answer: {id, people, phones, no_phone: [first names], dnd}.
     */
    public function nudge(Request $request): JsonResponse
    {
        [$aid, $me, $who] = $this->ctx($request);
        $this->needOn($aid);
        $key = (string) $request->input('channel', '');
        $to = null;
        if (($o = Walkie::dmOther($key, $me)) !== null) {
            abort_unless(in_array($o, Walkie::reach($aid, $me, $who), true), 404, 'That person was not found.');
            $to = $o;
            $label = 'Direct';
        } else {
            $ch = Walkie::channels($aid, $me, $who)[$key] ?? null;
            abort_unless($ch, 404, 'That channel was not found.');
            abort_unless($ch['can_talk'], 403, 'You can listen to this channel but not talk on it.');
            abort_if((bool) $ch['emergency'], 422, 'The emergency channel already alerts everyone when you talk on it.');
            $label = (string) $ch['label'];
        }
        $gate = 'walkie-nudge:' . $aid . ':' . $me . ':' . $key;
        if (! Cache::add($gate, time() + Walkie::NUDGE_GAP_SECS, Walkie::NUDGE_GAP_SECS)) {
            $wait = max(1, (int) Cache::get($gate, time() + Walkie::NUDGE_GAP_SECS) - time());

            return response()->json(['message' => 'You just sent an alert. You can send another in ' . $wait . ' s.', 'wait' => $wait], 429);
        }
        $members = Walkie::members($aid, $key, $me);
        $targets = array_values(array_filter($members, fn ($u) => ! Walkie::dnd((int) $u)));
        $now = now();
        $id = (int) DB::table('walkie_nudges')->insertGetId(['agency_id' => $aid, 'from_user_id' => $me, 'channel' => $key, 'channel_label' => $label,
            'targets' => ',' . implode(',', $targets) . ',', 'recipients' => count($targets), 'created_at' => $now]);
        $from = Walkie::firstName($me);
        $dmFrom = $to ? $me : null;
        $row = fn (int $u) => ['id' => $id, 'from' => $from, 'from_id' => $me, 'label' => $label, 'channel' => $dmFrom ? Walkie::dmKey($u, $dmFrom) : $key, 'ts' => $now->getTimestamp()];
        if ($targets) Walkie::ringNudge($targets, $row);
        $push = $targets ? WalkiePush::nudge($aid, $targets, $id, $me, $label, $row) : ['sent' => 0, 'phones' => []];
        $noPhone = array_values(array_diff($targets, array_map('intval', $push['phones'] ?? [])));
        Audit::write(['user_id' => $me, 'agency_id' => $aid, 'action' => 'walkie.nudge', 'entity_type' => 'walkie_nudge', 'entity_id' => $id,
            'payload' => ['channel' => $to ? 'Direct to ' . Walkie::fullName($to) : $label, 'people' => count($targets), 'do_not_disturb' => count($members) - count($targets)]]);

        return response()->json(['id' => $id, 'people' => count($targets), 'phones' => count($targets) - count($noPhone),
            'no_phone' => array_map(fn ($u) => Walkie::firstName((int) $u), array_slice($noPhone, 0, 5)), 'no_phone_count' => count($noPhone),
            'dnd' => count($members) - count($targets)]);
    }

    /** The alerts sent to me in the last 30 s (walkie/inbox "nudges": a page that missed the doorbell, or an old page). */
    public static function nudgesFor(int $aid, int $me): array
    {
        $out = [];
        foreach (DB::table('walkie_nudges')->where('agency_id', $aid)->where('created_at', '>=', now()->subSeconds(30))->where('targets', 'like', '%,' . $me . ',%')
            ->orderBy('id')->limit(5)->get(['id', 'from_user_id', 'channel', 'channel_label', 'created_at']) as $n) {
            $dm = str_starts_with((string) $n->channel, 'dm:');
            $out[] = ['id' => (int) $n->id, 'from' => Walkie::firstName((int) $n->from_user_id), 'from_id' => (int) $n->from_user_id, 'label' => (string) $n->channel_label,
                'channel' => $dm ? Walkie::dmKey($me, (int) $n->from_user_id) : (string) $n->channel, 'ts' => strtotime((string) $n->created_at)];
        }

        return $out;
    }

    /** POST walkie/nudge/{id}/busy - "Busy, can't talk" on an alert sent to me. */
    public function nudgeBusy(Request $request, int $id): JsonResponse
    {
        [$aid, $me] = $this->ctx($request);

        return response()->json(self::nudgeReply($id, $me, $aid));
    }

    public static function nudgeReply(int $id, int $me, ?int $aid = null): array
    {
        $n = DB::table('walkie_nudges')->where('id', $id)->where('targets', 'like', '%,' . $me . ',%')->first(['id', 'agency_id', 'from_user_id']);
        abort_unless($n && ($aid === null || (int) $n->agency_id === $aid), 404, 'That alert was not found.');
        if (! Cache::add('walkie-nbusy:' . $id . ':' . $me, 1, 600)) return ['ok' => true];
        $sp = (int) $n->from_user_id;
        $list = array_values(array_filter((array) Cache::get('walkie-nreply:' . $sp, []), fn ($x) => ($x['at_ts'] ?? 0) >= time() - 120));
        $list[] = ['n' => $id, 'from' => Walkie::firstName($me), 'at_ts' => time(), 'agency' => (int) $n->agency_id];
        Cache::put('walkie-nreply:' . $sp, array_slice($list, -20), 180);
        Walkie::ring([$sp]);
        $name = Walkie::firstName($me);
        rescue(fn () => app(FcmService::class)->sendToUser($sp, '📻 ' . $name . ' can\'t talk right now', 'Walkie-talkie reply.', '#walkie'), null, false);
        Audit::write(['user_id' => $me, 'agency_id' => (int) $n->agency_id, 'action' => 'walkie.busy', 'entity_type' => 'walkie_nudge', 'entity_id' => $id,
            'payload' => ['to' => Walkie::fullName($sp), 'alert' => true]]);

        return ['ok' => true];
    }

    /** POST walkie/device/nudge-busy {id} (header X-KT-Walkie): Busy on the phone's alert notification. */
    public function wakeNudgeBusy(Request $request): JsonResponse
    {
        $d = self::deviceUser($request);

        return response()->json(self::nudgeReply((int) $request->input('id', 0), (int) $d->user_id));
    }

    /** POST walkie/device/heard {tx, busy} (header X-KT-Walkie) */
    public function wakeHeard(Request $request): JsonResponse
    {
        $d = self::deviceUser($request);

        return response()->json(self::markHeard((int) $request->input('tx', 0), (int) $d->user_id, (bool) $request->boolean('busy'), (bool) $request->boolean('got')));
    }
}
