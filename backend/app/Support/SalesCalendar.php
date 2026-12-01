<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The sales team's availability (2026-10-23): who is on the team, their weekly hours, and
 * whether ANYONE is free for a given time - which is what the website booking wizard now
 * offers. A person is free when the time sits inside their hours, they have no time off,
 * blocked time or meeting then, and they host no confirmed booking then.
 *
 * Until anyone on the team has set hours, the wizard keeps its old fixed weekday hours
 * (configured() is false) - so switching this on is a matter of setting hours.
 */
class SalesCalendar
{
    private const COLORS = ['#0F766E', '#7C3AED', '#C2410C', '#2563EB', '#BE185D', '#4D7C0F', '#B45309', '#0369A1'];

    /** Everyone on the sales team (platform admins + sales reps), with colour and weekly hours. */
    public static function staff(): array
    {
        $rows = DB::table('role_assignments as r')->join('users as u', 'u.id', '=', 'r.user_id')
            ->whereIn('r.role', ['platform_admin', 'sales_rep'])->where('r.active', true)->whereNull('u.deleted_at')
            ->select('u.id', 'u.first_name', 'u.last_name', 'u.photo_url')->distinct()->orderBy('u.id')->get();
        $hours = DB::table('sales_availability')->whereIn('user_id', $rows->pluck('id')->all() ?: [0])->orderBy('weekday')->orderBy('start_time')->get()->groupBy('user_id');
        return $rows->values()->map(fn ($u, $i) => [
            'id' => (int) $u->id, 'name' => trim($u->first_name . ' ' . $u->last_name), 'first_name' => $u->first_name, 'photo_url' => $u->photo_url,
            'color' => self::COLORS[$i % count(self::COLORS)],
            'hours' => ($hours[$u->id] ?? collect())->map(fn ($h) => ['weekday' => (int) $h->weekday, 'start' => $h->start_time, 'end' => $h->end_time])->values()->all(),
        ])->all();
    }

    private static ?bool $configured = null;
    private static array $avail = [];
    private static array $day = [];

    public static function configured(): bool
    {
        return self::$configured ??= DB::table('sales_availability')->exists();
    }

    /** Is at least one person on the team free for [start, end)? (Carbon in any tz) */
    public static function someoneFree(Carbon $start, Carbon $end, ?int $ignoreBooking = null): bool
    {
        if (! self::configured()) return true;
        $tz = BookingMail::TZ;
        $s = $start->copy()->tz($tz); $e = $end->copy()->tz($tz);
        if ($e->toDateString() !== $s->toDateString()) return false;
        $from = $s->format('H:i'); $to = $e->format('H:i');
        if (! self::$avail) {
            foreach (DB::table('sales_availability')->get() as $h) self::$avail[(int) $h->weekday][] = [(int) $h->user_id, $h->start_time, $h->end_time];
            self::$avail['_'] = true;
        }
        // Everything that makes someone busy that day, loaded once per day (the wizard asks ~8 times a day).
        $date = $s->toDateString();
        if (! isset(self::$day[$date])) {
            $d0 = Carbon::parse($date, $tz)->startOfDay()->utc(); $d1 = Carbon::parse($date, $tz)->endOfDay()->utc();
            $busy = [];
            foreach (DB::table('sales_calendar_events')->where('starts_at', '<', $d1)->where('ends_at', '>', $d0)
                ->where(fn ($q) => $q->whereIn('kind', ['meeting', 'block', 'time_off'])->orWhere(fn ($w) => $w->where('kind', 'where')->where('where', 'out')))
                ->get(['user_id', 'starts_at', 'ends_at']) as $r) $busy[(int) $r->user_id][] = [Carbon::parse($r->starts_at, 'UTC')->timestamp, Carbon::parse($r->ends_at, 'UTC')->timestamp, 0];
            foreach (DB::table('marketing_bookings')->where('status', 'booked')->whereNotNull('host_user_id')->where('starts_at', '<', $d1)->where('ends_at', '>', $d0)
                ->get(['id', 'host_user_id', 'starts_at', 'ends_at']) as $r) $busy[(int) $r->host_user_id][] = [Carbon::parse($r->starts_at, 'UTC')->timestamp, Carbon::parse($r->ends_at, 'UTC')->timestamp, (int) $r->id];
            self::$day[$date] = $busy;
        }
        $a = $start->copy()->utc()->timestamp; $b = $end->copy()->utc()->timestamp;
        foreach (self::$avail[(int) $s->dayOfWeek] ?? [] as [$uid, $hs, $he]) {
            if ($hs > $from || $he < $to) continue;
            $clash = false;
            foreach (self::$day[$date][$uid] ?? [] as [$bs, $be, $bid]) {
                if ($ignoreBooking && $bid === $ignoreBooking) continue;
                if ($a < $be && $b > $bs) { $clash = true; break; }
            }
            if (! $clash) return true;
        }
        return false;
    }

    private static array $hostDay = [];

    /**
     * Is THIS person free for [start, end)? (2026-12-01, personal booking links, App\Support\BookingLinks.)
     * Inside their working hours when they have set any (otherwise the wizard's own weekday hours stand), and no time
     * off / blocked time / meeting / "out" on their Sales calendar, no meeting they organise or attend on the KiddieTrac
     * calendar, and no booking they host that is requested or confirmed.
     */
    public static function hostFree(int $uid, Carbon $start, Carbon $end, ?int $ignoreBooking = null): bool
    {
        $tz = BookingMail::TZ;
        $s = $start->copy()->tz($tz); $e = $end->copy()->tz($tz);
        if ($e->toDateString() !== $s->toDateString()) return false;
        $from = $s->format('H:i'); $to = $e->format('H:i');
        $date = $s->toDateString();
        $key = $uid . '|' . $date;
        if (! isset(self::$hostDay[$key])) {
            $hours = [];
            foreach (DB::table('sales_availability')->where('user_id', $uid)->get() as $h) $hours[(int) $h->weekday][] = [substr((string) $h->start_time, 0, 5), substr((string) $h->end_time, 0, 5)];
            $d0 = Carbon::parse($date, $tz)->startOfDay()->utc(); $d1 = Carbon::parse($date, $tz)->endOfDay()->utc();
            $busy = [];
            $ts = fn ($v) => Carbon::parse($v, 'UTC')->timestamp;
            foreach (DB::table('sales_calendar_events')->where('user_id', $uid)->where('starts_at', '<', $d1)->where('ends_at', '>', $d0)
                ->where(fn ($q) => $q->whereIn('kind', ['meeting', 'block', 'time_off'])->orWhere(fn ($w) => $w->where('kind', 'where')->where('where', 'out')))
                ->get(['starts_at', 'ends_at']) as $r) $busy[] = [$ts($r->starts_at), $ts($r->ends_at), 0];
            foreach (DB::table('marketing_bookings')->where('host_user_id', $uid)->whereIn('status', ['requested', 'booked'])->where('starts_at', '<', $d1)->where('ends_at', '>', $d0)
                ->get(['id', 'starts_at', 'ends_at']) as $r) $busy[] = [$ts($r->starts_at), $ts($r->ends_at), (int) $r->id];
            foreach (DB::table('meetings as m')->where('m.status', 'scheduled')->where('m.starts_at', '<', $d1)->where('m.ends_at', '>', $d0)
                ->where(fn ($q) => $q->where('m.organizer_id', $uid)->orWhereExists(fn ($x) => $x->from('meeting_attendees as ma')->whereColumn('ma.meeting_id', 'm.id')->where('ma.user_id', $uid)))
                ->get(['m.starts_at', 'm.ends_at']) as $r) $busy[] = [$ts($r->starts_at), $ts($r->ends_at), 0];
            self::$hostDay[$key] = ['hours' => $hours, 'busy' => $busy];
        }
        $day = self::$hostDay[$key];
        if ($day['hours']) {
            $in = false;
            foreach ($day['hours'][(int) $s->dayOfWeek] ?? [] as [$hs, $he]) if ($hs <= $from && $he >= $to) { $in = true; break; }
            if (! $in) return false;
        }
        $a = $s->copy()->utc()->timestamp; $b = $e->copy()->utc()->timestamp;
        foreach ($day['busy'] as [$bs, $be, $bid]) {
            if ($ignoreBooking && $bid === $ignoreBooking) continue;
            if ($a < $be && $b > $bs) return false;
        }
        return true;
    }
}
