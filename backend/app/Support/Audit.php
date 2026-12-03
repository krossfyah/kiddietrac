<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The one way an audit row gets written (2026-09-03).
 *
 * Every row used to be inserted straight onto the table at 72 separate call sites,
 * each deciding for itself what to put in `ip_address`, and the common form was
 *
 *     'ip_address' => request() ? request()->ip() : null,
 *
 * There is no request behind a cron, a queue worker or the scheduler, so those rows
 * stored NULL and the audit log showed a blank cell where every other row named
 * where the action came from. 3,424 of the rows on production were blank that way —
 * the nightly digests, the push fan-out, the iLearn integration sync.
 *
 * A blank is not "we don't know": it is the system acting. So say that. Rows with no
 * request behind them are filed under the literal 'system', which reads the same way
 * the actor column already does and, unlike NULL, can be searched and grouped.
 *
 * Anthony, 2026-09-03: "for aduit log add the ip address where actor is system
 * always to keep things consistent".
 */
final class Audit
{
    /** varchar(45) — an IPv6 address is at most 45 characters. */
    private const MAX = 45;

    /**
     * created_at is TIMESTAMP(3); .v is the millisecond that precision exists for.
     *
     * PUBLIC because email_logs is the twin of this table and now carries the same
     * precision. A Carbon handed straight to the query builder is formatted with the
     * connection's default 'Y-m-d H:i:s', which stores .000 into a TIMESTAMP(3) and
     * loses the fraction silently — the column looks widened and records nothing. Every
     * writer that wants a millisecond formats with THIS, so there is one answer to
     * "how does this platform stamp a time" rather than six copies of a format string.
     *
     * Stamped from PHP, never MySQL: the two run about seven hours apart on this host,
     * so a CURRENT_TIMESTAMP(3) default would be precise and wrong.
     */
    public const TS = 'Y-m-d H:i:s.v';

    /**
     * Where the current action is coming from.
     *
     * `request()` is bound even in console context in some Laravel setups, and it
     * answers `ip()` with the loopback or an empty string there — so an empty OR
     * loopback answer with no real server variables behind it is treated as no
     * request at all rather than reported as 127.0.0.1.
     */
    public static function ip(): string
    {
        if (app()->runningInConsole()) {
            return 'system';
        }

        $req = request();
        $ip = $req ? trim((string) $req->ip()) : '';

        return $ip !== '' ? substr($ip, 0, self::MAX) : 'system';
    }

    /**
     * One timestamp, at millisecond precision, or null to let the database stamp it.
     *
     * Accepts what the call sites actually pass: a Carbon or DateTime, a string, or a
     * unix timestamp. Anything unparseable — or absent — returns null, and write()
     * substitutes the current time rather than letting the row fall through to the
     * database's DEFAULT, which runs on a different clock. See write().
     */
    private static function stamp(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if ($v instanceof \DateTimeInterface) {
            return $v->format(self::TS);
        }
        if (is_int($v) || (is_string($v) && ctype_digit($v))) {
            return (new \DateTimeImmutable('@' . (int) $v))
                ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
                ->format(self::TS);
        }
        if (is_string($v)) {
            try {
                return (new \DateTimeImmutable($v))->format(self::TS);
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * Insert one audit row, or a list of them.
     *
     * Only ever fills in a blank `ip_address`; a caller that already knows the
     * address (a webhook naming its sender, an impersonation recording the real
     * admin) keeps whatever it passed.
     */
    /**
     * Set when this request wrote a NAMED entry for what it did ("child.check_in"), as
     * opposed to a side effect (an email, a slow-request note). AuditActivity reads it so
     * the raw request line is not written as a second, duplicate row for the same action.
     */
    public static bool $namedThisRequest = false;

    private const SIDE_EFFECTS = ['email.', 'perf.', 'sms.', 'push.', 'notification', 'voice.', 'fcm.'];

    /* NO SEALED VALUE IN THE AUDIT LOG (2026-11-10, PIPEDA review). AuditActivity records each request's body
       and controllers record what they saved; between them they copied staff bank numbers and children's
       medical notes, allergies and immunizations into this table in plain text (9 bank, 15 medical rows) -
       the values Sensitive keeps encrypted in their own tables, readable here and in every backup. The key
       stays, so the record still says WHAT changed; the value does not. Every Sensitive::COLUMNS column of
       children and contacts is included automatically, so a newly sealed column is never logged in clear. */
    public const SEALED_KEYS = [
        'health_flags', 'health_card_last4', 'immunizations', 'immunization', 'immunization_note',
        'immunization_exemptions', 'medications', 'medication', 'transit_number', 'institution_number',
        'bank_account', 'signature', 'signature_data',
    ];

    public const SEALED = '[sealed]';

    private static ?array $sealedKeys = null;

    /** The payload with every sealed key's value replaced; a JSON string stays a JSON string. $only narrows the keys. */
    public static function seal(mixed $payload, ?array $only = null): mixed
    {
        $keys = self::$sealedKeys ??= array_flip(array_merge(self::SEALED_KEYS,
            array_keys(Sensitive::COLUMNS['children'] ?? []), array_keys(Sensitive::COLUMNS['contacts'] ?? [])));
        if ($only !== null) $keys = array_intersect_key($keys, array_flip($only));
        $data = is_string($payload) ? json_decode($payload, true) : $payload;
        if (! is_array($data)) return $payload;
        $changed = false;
        $walk = function (array $a) use (&$walk, &$changed, $keys): array {
            foreach ($a as $k => $v) {
                // Text and lists only: a true/false switch named "signature" says nothing about anybody.
                if (is_string($k) && isset($keys[strtolower($k)]) && ((is_string($v) && $v !== '' && $v !== self::SEALED) || (is_array($v) && $v !== []))) {
                    $a[$k] = self::SEALED;
                    $changed = true;
                } elseif (is_array($v)) {
                    $a[$k] = $walk($v);
                }
            }
            return $a;
        };
        $data = $walk($data);
        if (! $changed) return $payload;
        return is_string($payload) ? json_encode($data) : $data;
    }

    /**
     * A NAMED ENTRY SAYS WHAT IT IS ABOUT (2026-12-02, "which article?"). A controller's own row that carries no record
     * and no words of its own ("hr.library_acknowledged" with nothing else) gets the record the request is about,
     * from the route (App\Support\AuditSubject), checked against the row's own agency. A row with no agency yet is
     * left alone: it could be filed under any agency later, so nothing is named on it (fail closed).
     */
    private static function withSubject(array $r): array
    {
        try {
            if (! empty($r['entity_id']) || empty($r['agency_id']) || app()->runningInConsole()) return $r;
            $pl = $r['payload'] ?? null;
            $pl = is_string($pl) ? (json_decode($pl, true) ?: []) : (is_array($pl) ? $pl : []);
            foreach (['subject', 'summary', 'name', 'title', 'family_name', 'child', 'person', 'to'] as $k) {
                if (! empty($pl[$k])) return $r;
            }
            $route = request()->route();
            if (! $route || ! $route->parameterNames()) return $r;
            $s = AuditSubject::forRoute($route, (int) $r['agency_id']);
            if ($s === null || $s === '') return $r;
            $pl['subject'] = $s;
            $r['payload'] = json_encode($pl);
        } catch (\Throwable $e) {
        }
        return $r;
    }

    public static function write(array $row): void
    {
        if ($row === []) {
            return;
        }

        $rows = array_is_list($row) ? $row : [$row];
        $ip = null;

        foreach ($rows as $i => $r) {
            if (! is_array($r)) {
                continue;
            }
            /* OLD FIELD NAMES ARE TRANSLATED, UNKNOWN ONES DROPPED (ticket #169, 2026-10-22).
               A caller wrote event/data/centre_id - names from an older audit table - and the
               insert failed on the unknown column, so every agency branding/feature save went
               unrecorded. The row is mapped onto the real columns instead of being lost. */
            if (! isset($r['action']) && isset($r['event'])) { $r['action'] = $r['event']; }
            if (! isset($r['payload']) && isset($r['data'])) {
                $r['payload'] = is_string($r['data']) ? $r['data'] : json_encode($r['data']);
            }
            if (empty($r['agency_id']) && ! empty($r['payload'])) {
                $pl = is_string($r['payload']) ? json_decode($r['payload'], true) : $r['payload'];
                if (is_array($pl) && ! empty($pl['agency_id']) && is_numeric($pl['agency_id'])) {
                    $r['agency_id'] = (int) $pl['agency_id'];
                }
            }
            /* Unknown keys are folded into the payload instead of being dropped (2026-10-31): a caller that wrote
               'summary' or 'subject_type' at the top level lost its whole description. */
            if (empty($r['entity_type']) && ! empty($r['subject_type'])) { $r['entity_type'] = $r['subject_type']; }
            if (empty($r['entity_id']) && ! empty($r['subject_id'])) { $r['entity_id'] = $r['subject_id']; }
            $__cols = ['user_id', 'agency_id', 'action', 'entity_type', 'entity_id', 'payload', 'ip_address', 'user_agent', 'created_at', 'event', 'data', 'subject_type', 'subject_id'];
            $__extra = array_diff_key($r, array_flip($__cols));
            if ($__extra) {
                $__pl = $r['payload'] ?? [];
                $__pl = is_string($__pl) ? (json_decode($__pl, true) ?: []) : (is_array($__pl) ? $__pl : []);
                $r['payload'] = json_encode($__pl + $__extra);
            }
            $r = self::withSubject($r);
            $r = array_intersect_key($r, array_flip(['user_id', 'agency_id', 'action', 'entity_type',
                'entity_id', 'payload', 'ip_address', 'user_agent', 'created_at']));
            $rows[$i] = $r;
            $act = (string) ($r['action'] ?? '');
            if ($act !== '' && ! str_contains($act, ':')) {
                $side = false;
                foreach (self::SIDE_EFFECTS as $p) {
                    if (str_starts_with($act, $p)) { $side = true; break; }
                }
                if (! $side) {
                    self::$namedThisRequest = true;
                }
            }
            if (trim((string) ($r['ip_address'] ?? '')) === '') {
                $rows[$i]['ip_address'] = $ip ??= self::ip();
            }

            /* KEEP THE MILLISECONDS.

               created_at is TIMESTAMP(3) because whole seconds cannot order this log:
               241 of the 300 newest rows share their second, and one holds 25. Nothing
               here normally sets the column — the DEFAULT CURRENT_TIMESTAMP(3) does,
               using the same clock the rows are ordered by — but a caller that passes
               a Carbon (the crash sink passes now()) would have it formatted by
               Laravel as 'Y-m-d H:i:s' and silently truncated back to the second.

               ONE CLOCK, AND IT IS THIS ONE. PHP runs in UTC here; MySQL's session
               timezone is SYSTEM, which on this host is MST — seven hours apart, and
               the column DEFAULT is MySQL's. A row that reaches that default is filed
               seven hours in the past and interleaved into the log as if it happened
               that morning, which in an audit trail is not a display problem but a
               false record of when something happened. Nothing detects it: 20:14 looks
               like a perfectly ordinary timestamp.

               Every one of the 14,729 rows on production is on PHP's clock today, and a
               walk in id order finds none going backwards. Stamping here — the one door
               every audit row goes through — is what keeps it that way no matter what a
               caller passes or forgets. */
            $rows[$i]['created_at'] = self::stamp($r['created_at'] ?? null)
                ?? now()->format(self::TS);
            if (isset($rows[$i]['payload'])) {
                /* An array payload is encoded here, the one door every row goes through (ticket #290,
                   2026-11-27): the walkie-talkie passed arrays and the insert failed with "Array to
                   string conversion", taking the request down with it. */
                if (is_array($rows[$i]['payload']) || is_object($rows[$i]['payload'])) {
                    $rows[$i]['payload'] = json_encode($rows[$i]['payload'], JSON_UNESCAPED_UNICODE);
                }
                $rows[$i]['payload'] = self::seal($rows[$i]['payload']);
            }
        }

        // An audit row must never be the reason a real action fails. This mirrors
        // what the individual call sites did behind their own try/catch.
        try {
            DB::table('audit_logs')->insert($rows);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
