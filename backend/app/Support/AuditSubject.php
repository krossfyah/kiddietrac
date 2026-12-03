<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route as RouteObj;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * WHAT AN AUDIT ROW IS ABOUT (2026-12-02, Anthony: "some of the audit logs are vague, for example read a help
 * article - but which article? - full sweep to add more details to all audit log entries (wire this up for new
 * entries) add a watcher").
 *
 * The request-level rows (AuditActivity) said only the route's sentence: "Read a help article", "Signed a form",
 * "Sent a staff message". The record was in the address all along (help/audit-log/view, managed-forms/17/sign) but
 * only a few numeric kinds were ever turned into names, and a slug never was. This turns EVERY route parameter into
 * the name of what it points at:
 *
 *   forRoute(route, agencyId)        at write time (AuditActivity, before the request runs, so a deleted record is
 *                                     still named) -> payload.subject, which AuditNarrator shows as "verb: subject"
 *   forPath(method, path, agencyId)  at read time, for rows written before this existed
 *   coverage()                       kt:audit-labels: every route parameter must resolve here, or the check fails
 *
 * LEAKS (P0, kiddietrac-data-leakage-rule): a name is given only when the record is PROVEN to be the reading
 * agency's (its agency_id, or its centre's / family's / child's / user's agency) or is the same for everyone
 * (GLOBAL). Anything else gets no name - fail closed. Tokens, codes and phone digits are never written.
 */
class AuditSubject
{
    /** Parameters whose VALUE is already the words ("file/photo", "reports/attendance"). */
    private const LITERAL = ['kind', 'type', 'lang', 'provider', 'key', 'step', 'year', 'date', 'start', 'slug', 'report', 'code_kind'];

    /** Secrets and opaque handles: never written into the log. */
    private const SECRET = ['token', 'hook', 'digits', 'code', 'uid', 'sid', 'req'];

    /** Parameter names that say which record kind they are, wherever they appear. */
    private const TYPED = [
        'child' => 'children', 'childid' => 'children', 'children' => 'children',
        'user' => 'users', 'userid' => 'users', 'u' => 'users',
        'family' => 'families', 'familyid' => 'families',
        'centre' => 'centres', 'centreid' => 'centres',
        'room' => 'rooms',
        'agency' => 'agencies', 'agencyid' => 'agencies',
        'conversation' => 'conversations',
    ];

    /**
     * "segment/{param}" or a full route uri => what it names. A spec is ['t' => table, 'c' => [name columns],
     * 'scope' => how to prove the agency (auto when left out), 'label' => the kind, in words], ['fn' => resolver],
     * ['literal' => true] or ['secret' => true]. Filled for the routes the automatic rules cannot read.
     */
    public const MAP = [
        'help/{slug}' => ['fn' => 'help'],
        'featured/{slug}' => ['fn' => 'help'],
    ];

    /** Tables whose rows are the same for every agency: naming them leaks nothing. */
    private const GLOBAL = ['agency_roles_catalog', 'permissions', 'roles', 'whats_new', 'help_articles', 'languages', 'translations',
        'email_header_seasons', 'courses', 'course_lessons'];

    /** Columns that name a record, best first. */
    private const NAME_COLS = ['name', 'title', 'display_name', 'subject', 'label', 'family_name', 'business_name', 'company_name', 'original_name',
        'file_name', 'filename', 'original_filename', 'invoice_number', 'number', 'reference', 'ref_code', 'heading', 'question',
        'contact_name', 'centre_name', 'org_name', 'organization', 'company', 'email', 'phone_label', 'month', 'period', 'week_start', 'date'];

    /** Never read these tables for a name, whatever the route says (secrets, sealed content). */
    private const NEVER = ['personal_access_tokens', 'user_signatures', 'password_reset_tokens', 'sessions', 'oauth_tokens', 'webauthn_credentials',
        'passkeys', 'api_keys', 'integration_tokens'];

    /** backend/resources/audit-subjects.txt: "<uri>#<param> | <table>[.<col>[+<col>]] | literal | secret | help | none - why". */
    public const FILE = 'audit-subjects.txt';

    private static ?array $registry = null;
    private static array $cols = [];
    private static ?array $tables = null;
    private static array $memo = [];

    /* ── public ─────────────────────────────────────────────────────────────────────────── */

    /** The subject of the request being handled, in words ("Audit log", "Emily Chen · Consent form"), or null. */
    public static function forRoute(?RouteObj $route, ?int $agencyId): ?string
    {
        if (! $route) return null;
        try {
            $parts = [];
            foreach ($route->parameterNames() as $p) {
                $v = $route->parameter($p);
                if (is_object($v)) $v = method_exists($v, 'getKey') ? $v->getKey() : null;
                if ($v === null || $v === '') continue;
                $n = self::one($route->uri(), $p, (string) $v, $agencyId);
                if ($n !== null && $n !== '' && ! in_array($n, $parts, true)) $parts[] = $n;
            }
            return $parts ? mb_substr(implode(' · ', $parts), 0, 200) : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** The same for a row written earlier: its method and path matched back to the route. */
    public static function forPath(string $method, string $path, ?int $agencyId): ?string
    {
        $k = $method . ' ' . $path . ' ' . (int) $agencyId;
        if (array_key_exists($k, self::$memo)) return self::$memo[$k];
        try {
            $route = Route::getRoutes()->match(Request::create('/' . ltrim($path, '/'), strtoupper($method)));
        } catch (Throwable $e) {
            return self::$memo[$k] = null;
        }
        return self::$memo[$k] = self::forRoute($route, $agencyId);
    }

    /**
     * The record a named entry points at ("walkie_transmission" #6, "support_ticket" #406), by the same rules:
     * the table its type names, its name or person or date, and only if it is proven to be $agencyId's.
     */
    public static function forEntity(string $type, int $id, ?int $agencyId): ?string
    {
        if ($id <= 0) return null;
        $t = strtolower(str_replace('-', '_', $type));
        $table = isset(self::tables()[$t]) ? $t : self::tableFor($t);
        if ($table === null) return null;
        $s = self::auto($table);
        if (! $s || ! empty($s['secret']) || ! isset($s['t'])) return null;
        try {
            return self::record($s, $id, $agencyId);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * WHAT A REQUEST WITH NO ID IN ITS ADDRESS WAS ABOUT, FROM ITS BODY (2026-12-03, Anthony: "Lloydene is exporting a
     * table but no idea which section or table or anything"). "Exported a table" + "Children (Excel, 245 rows) on
     * Children"; "Saved the weekly menu" + "Sunny Meadows · week of Dec 1"; "Asked for time off" + "Vacation · Dec 22
     * - Jan 2". Short labelling fields only (title, name, type, status, format...), counts of lists, dates, and the
     * centre / child / family / room / person the body points at - those named only when proven to be $agencyId's,
     * exactly like an address id. Free text (notes, message bodies, html, signatures) never.
     */
    public static function fromBody(array $in, ?int $agencyId): ?string
    {
        if (! $in || isset($in['_truncated'])) return null;
        $parts = [];
        $fmt = ['xlsx' => 'Excel', 'xls' => 'Excel', 'pdf' => 'PDF', 'csv' => 'CSV', 'print' => 'printed', 'docx' => 'Word'];
        $text = 0;
        foreach (self::BODY_TEXT as $k) {
            if ($text >= 3 || ! isset($in[$k]) || ! is_scalar($in[$k]) || is_bool($in[$k])) continue;
            $v = trim((string) $in[$k]);
            if ($v === '' || $v === '[redacted]' || mb_strlen($v) > 90 || preg_match('/<[a-z!\/]|^eyJ|^enc:/i', $v)) continue;
            if ($k === 'format') { $v = $fmt[strtolower($v)] ?? strtoupper($v); }
            elseif (preg_match('/^[a-z][a-z0-9_-]*$/', $v)) { $v = self::words($v); }   // a code: "sick_day" -> "Sick day", "delete" -> "Delete"
            $parts[] = $v;
            $text++;
        }
        $refs = 0;
        foreach (self::BODY_REFS as $k => $table) {
            if ($refs >= 2 || empty($in[$k]) || ! is_scalar($in[$k]) || ! ctype_digit((string) $in[$k])) continue;
            $s = self::auto($table);
            $n = $s ? self::record($s, (int) $in[$k], $agencyId) : null;
            if ($n !== null && $n !== '') { $parts[] = $n; $refs++; }
        }
        if (isset($in['row_count']) && is_numeric($in['row_count'])) {
            $c = (int) $in['row_count'];
            $parts[] = $c . ' ' . ($c === 1 ? 'row' : 'rows');
        } else foreach (self::BODY_LISTS as $k => $word) {
            if (! isset($in[$k]) || ! is_array($in[$k])) continue;
            $c = isset($in[$k]['_count']) ? (int) $in[$k]['_count'] : count($in[$k]);
            if ($c > 0) { $parts[] = $c . ' ' . ($c === 1 ? rtrim($word, 's') : $word); break; }
        }
        $d = fn ($v) => self::when($v);
        if (! empty($in['week_start']) && ($w = $d($in['week_start']))) $parts[] = 'week of ' . $w;
        foreach ([['start_at', 'end_at'], ['start_date', 'end_date'], ['from', 'to'], ['date_from', 'date_to']] as [$a, $b]) {
            if (! empty($in[$a]) && ($x = $d($in[$a]))) { $y = ! empty($in[$b]) ? $d($in[$b]) : null; $parts[] = $y && $y !== $x ? $x . ' – ' . $y : $x; break; }
        }
        if (! empty($in['date']) && is_scalar($in['date']) && ($x = $d($in['date']))) $parts[] = $x;
        if (! empty($in['screen']) && is_string($in['screen']) && mb_strlen($in['screen']) <= 80
            && ! in_array(trim($in['screen']), $parts, true)) $parts[] = 'on ' . trim($in['screen']);
        $parts = array_values(array_unique(array_filter($parts, fn ($p) => $p !== '')));
        return $parts ? mb_substr(implode(' · ', $parts), 0, 160) : null;
    }

    /** "2026-12-01" / "2026-12-01T09:00" -> "Dec 1", with the year only when it is not this year. */
    private static function when($v): ?string
    {
        if (! is_scalar($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $v)) return null;
        try {
            $c = \Illuminate\Support\Carbon::parse(substr((string) $v, 0, 10));
            return $c->format($c->year === now()->year ? 'M j' : 'M j, Y');
        } catch (Throwable $e) {
            return null;
        }
    }

    /** Body fields that LABEL a request (never free text), most telling first. */
    private const BODY_TEXT = ['title', 'name', 'display_name', 'subject', 'file_name', 'filename', 'label', 'report', 'request_type',
        'email_address', 'type', 'kind', 'category', 'stage', 'status', 'action', 'folder', 'audience', 'key', 'format'];

    /** Body ids worth naming, and their table. Named through record(): only when proven to be the reader's agency's. */
    private const BODY_REFS = ['child_id' => 'children', 'family_id' => 'families', 'centre_id' => 'centres', 'room_id' => 'rooms',
        'user_id' => 'users', 'recipient_user_id' => 'users', 'educator_id' => 'users', 'guardian_id' => 'users', 'staff_id' => 'users'];

    /** Lists whose size says what was done ("245 rows", "3 items"). */
    private const BODY_LISTS = ['rows' => 'rows', 'child_ids' => 'children', 'user_ids' => 'people', 'family_ids' => 'families',
        'ids' => 'items', 'keys' => 'items', 'items' => 'items', 'names' => 'names', 'recipients' => 'recipients'];

    /**
     * For kt:audit-labels: every api route parameter and how it is named.
     * @return array<int,array{uri:string,param:string,how:?string}> how = null when nothing names it
     */
    public static function coverage(): array
    {
        $out = [];
        foreach (Route::getRoutes() as $r) {
            $uri = $r->uri();
            if (! str_starts_with($uri, 'api/')) continue;
            foreach ($r->parameterNames() as $p) {
                $s = self::spec($uri, $p);
                $out[] = ['uri' => $uri, 'param' => $p, 'how' => $s ? self::howWords($s) : null];
            }
        }
        return $out;
    }

    /* ── resolving ──────────────────────────────────────────────────────────────────────── */

    private static function one(string $uri, string $param, string $value, ?int $agencyId): ?string
    {
        $s = self::spec($uri, $param);
        if (! $s || ! empty($s['secret'])) return null;
        if (! empty($s['literal'])) return self::words($value);
        if (isset($s['fn'])) return self::{'fn_' . $s['fn']}($value, $agencyId);
        if (! ctype_digit($value) || (int) $value <= 0) return null;
        return self::record($s, (int) $value, $agencyId);
    }

    /** The spec for one parameter of one route, or null when nothing can name it. */
    public static function spec(string $uri, string $param): ?array
    {
        $uri = preg_replace('#^api/(v1/)?#', '', $uri);
        $p = rtrim($param, '?');
        $seg = preg_match('#([^/{}]+)/\{' . preg_quote($param, '#') . '\}#', $uri, $m) ? $m[1] : '';
        $pair = $seg . '/{' . $p . '}';
        if (isset(self::MAP[$uri . '#' . $p])) return self::MAP[$uri . '#' . $p];
        $lp0 = strtolower($p);
        if (isset(self::TYPED[$lp0])) return self::auto(self::TYPED[$lp0]);
        $reg = self::registry();
        if (isset($reg[$uri . '#' . $p])) return self::fromLine($reg[$uri . '#' . $p]);
        if (isset(self::MAP[$pair])) return self::MAP[$pair];
        $lp = strtolower($p);
        if (in_array($lp, self::SECRET, true)) return ['secret' => true];
        if (isset(self::TYPED[$lp])) return self::auto(self::TYPED[$lp]);
        if (in_array($lp, self::LITERAL, true)) return ['literal' => true];
        // "{id}" (or a param named after its segment) under "leave-types": the table the segment names.
        $t = self::tableFor($seg);
        if ($t === null && ! in_array($lp, ['id', 'n', 'i'], true)) $t = self::tableFor($p);
        return $t ? self::auto($t) : null;
    }

    /** The registry: one line per route parameter that the automatic rules would get wrong or cannot read. */
    public static function registry(): array
    {
        if (self::$registry !== null) return self::$registry;
        self::$registry = [];
        $path = resource_path(self::FILE);
        foreach (is_file($path) ? file($path, FILE_IGNORE_NEW_LINES) : [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || ! str_contains($line, '|')) continue;
            [$k, $v] = array_map('trim', explode('|', $line, 2));
            self::$registry[$k] = $v;
        }
        return self::$registry;
    }

    /** "help" | "literal" | "secret" | "none - why" | "table" | "table.col+col". A "none" line is an answered no: never named. */
    private static function fromLine(string $v): ?array
    {
        if ($v === 'literal') return ['literal' => true];
        if ($v === 'secret' || str_starts_with($v, 'none')) return ['secret' => true, 'why' => $v];
        if (preg_match('/^fn:(\w+)$/', $v, $m)) return ['fn' => $m[1]];
        if (! preg_match('/^([a-z0-9_]+)(?:\.([a-z0-9_+]+))?$/', $v, $m)) return null;
        $s = self::auto($m[1], isset($m[2]) ? explode('+', $m[2]) : null);
        return $s;
    }

    /** A table's spec from its columns: what to call a row, and how to prove whose it is. */
    private static function auto(string $table, ?array $force = null): ?array
    {
        if (in_array($table, self::NEVER, true)) return ['secret' => true];
        $c = self::columns($table);
        if (! in_array('id', $c, true)) return null;
        if ($force !== null) {
            if (array_diff($force, $c)) return null;   // a column that is not there: the check says so
            $cols = $force;
        } elseif ($table === 'users' || $table === 'children') $cols = ['first_name', 'last_name'];
        elseif (in_array($table, ['conversations', 'messages', 'staff_messages', 'sms_messages', 'web_chat_messages'], true)) $cols = [];   // what was said stays out of the log
        else {
            $cols = [];
            foreach (self::NAME_COLS as $n) if (in_array($n, $c, true)) { $cols = [$n]; break; }
            if (! $cols && in_array('first_name', $c, true)) $cols = ['first_name', 'last_name'];
        }
        $people = array_values(array_intersect(['child_id', 'user_id', 'family_id', 'educator_id', 'staff_id', 'guardian_id', 'sender_id', 'to_user_id', 'requested_by', 'created_by'], $c));
        $person = $people[0] ?? null;
        // No name and no person: the kind and when it was made ("Headcount · Dec 2, 2026 10:41") - never a bare id.
        $when = null;
        foreach (['created_at', 'occurred_at', 'locked_at', 'sent_at', 'published_at', 'requested_at'] as $wc) if (in_array($wc, $c, true)) { $when = $wc; break; }
        if (! $cols && ! $person && ! $when) return null;
        $scope = $table === 'agencies' ? 'self' : ($table === 'users' ? 'member' : ($table === 'children' ? 'child' : ($table === 'families' ? 'family'
            : (in_array('agency_id', $c, true) ? 'agency_id' : (in_array('centre_id', $c, true) ? 'centre'
            : (in_array('family_id', $c, true) ? 'via_family' : (in_array('child_id', $c, true) ? 'via_child'
            : ($person ? 'via_person' : (in_array($table, self::GLOBAL, true) ? 'global' : 'platform')))))))));
        // 'platform': nothing on the row says whose it is (KiddieTrac's own sales, billing, phone) - named on the platform tab only.
        return ['t' => $table, 'c' => $cols, 'p' => $person, 'ps' => $people, 'w' => $when, 'scope' => $scope, 'label' => self::kind($table)];
    }

    private static function record(array $s, int $id, ?int $agencyId): ?string
    {
        $k = $s['t'] . '#' . $id . '#' . (int) $agencyId;
        if (array_key_exists($k, self::$memo)) return self::$memo[$k];
        $row = DB::table($s['t'])->where('id', $id)->first();
        if (! $row || ! self::owned($s, $row, $agencyId)) return self::$memo[$k] = null;
        $name = '';
        foreach ($s['c'] ?? [] as $c) $name .= ' ' . trim((string) ($row->$c ?? ''));
        $name = trim(preg_replace('/\s+/', ' ', $name));
        if (strlen($name) > 0 && (str_starts_with($name, 'eyJ') || str_starts_with($name, 'enc:'))) $name = '';   // sealed (KT_DATA_KEY)
        foreach ($name === '' ? ($s['ps'] ?? []) : [] as $pc) {
            if (empty($row->$pc)) continue;
            $who = self::person($pc === 'child_id' ? 'children' : ($pc === 'family_id' ? 'families' : 'users'), (int) $row->$pc);
            if ($who !== null) { $name = $who . "'s " . $s['label']; break; }
        }
        if ($name === '' && ! empty($s['w']) && ! empty($row->{$s['w']})) {
            try {
                $tz = $agencyId ? AgencyTime::tz($agencyId) : 'America/Toronto';
                $name = ucfirst($s['label']) . ' · ' . \Illuminate\Support\Carbon::parse($row->{$s['w']})->setTimezone($tz)->format('M j, Y g:i A');
            } catch (Throwable $e) {
            }
        }
        return self::$memo[$k] = ($name !== '' ? mb_substr($name, 0, 120) : null);
    }

    /** Proven to be this agency's record (or the same for everyone). A null agency = the platform's own tab. */
    private static function owned(array $s, object $row, ?int $agencyId): bool
    {
        if ($agencyId === null) return true;
        switch ($s['scope']) {
            case 'global': return true;
            case 'platform': return false;   // agency null returned above: the platform tab only
            case 'self': return (int) $row->id === $agencyId;
            case 'agency_id': return (int) ($row->agency_id ?? 0) === $agencyId
                || ($row->agency_id === null && ! empty($row->centre_id) && self::centreAgency((int) $row->centre_id) === $agencyId)
                // The shared library (agency left empty on a template / catalogue table) is the same for everyone.
                || ($row->agency_id === null && empty($row->centre_id) && preg_match('/template|catalog|library|curriculum|preset|course/', $s['t']));
            case 'centre': return self::centreAgency((int) ($row->centre_id ?? 0)) === $agencyId;
            case 'family': return self::familyAgency((int) $row->id) === $agencyId;
            case 'child': return self::familyAgency((int) ($row->family_id ?? 0)) === $agencyId;
            case 'via_family': return self::familyAgency((int) ($row->family_id ?? 0)) === $agencyId;
            case 'via_child': return self::familyAgency((int) DB::table('children')->where('id', (int) ($row->child_id ?? 0))->value('family_id')) === $agencyId;
            case 'member': return self::member((int) $row->id, $agencyId);
            case 'via_person':
                $v = (int) ($row->{$s['p']} ?? 0);
                return $s['p'] === 'child_id' ? self::familyAgency((int) DB::table('children')->where('id', $v)->value('family_id')) === $agencyId
                    : ($s['p'] === 'family_id' ? self::familyAgency($v) === $agencyId : self::member($v, $agencyId));
        }
        return false;
    }

    /** "hr_shift_swaps" -> "shift swap", "sales_activitys" -> "sales activity". */
    private static function kind(string $table): string
    {
        $w = preg_replace('/^(hr|kt|pfcc|sutq|hcc)_/', '', $table);
        $w = preg_replace(['/ies$/', '/(ches|shes|sses|xes)$/', '/(?<!s)s$/'], ['y', '$1', ''], $w);
        $w = preg_replace('/(ch|sh|ss|x)es$/', '$1', $w);
        return str_replace('_', ' ', $w);
    }

    private static function person(string $table, int $id): ?string
    {
        if ($table === 'families') {
            $n = trim((string) DB::table('families')->where('id', $id)->value('family_name'));
            return $n !== '' ? $n . ' family' : null;
        }
        $r = DB::table($table)->where('id', $id)->first(['first_name', 'last_name']);
        return $r ? self::shortName(trim($r->first_name . ' ' . $r->last_name)) : null;
    }

    /** People are named in full in the agency's own log (it already shows full names everywhere); trimmed only of extra spaces. */
    private static function shortName(string $n): string
    {
        return trim(preg_replace('/\s+/', ' ', $n));
    }

    private static function centreAgency(int $centreId): ?int
    {
        static $c = [];
        if ($centreId <= 0) return null;
        return $c[$centreId] ??= (($v = DB::table('centres')->where('id', $centreId)->value('agency_id')) !== null ? (int) $v : null);
    }

    private static function familyAgency(int $familyId): ?int
    {
        static $c = [];
        if ($familyId <= 0) return null;
        if (! array_key_exists($familyId, $c)) {
            $cid = DB::table('families')->where('id', $familyId)->value('centre_id');
            $c[$familyId] = $cid ? self::centreAgency((int) $cid) : null;
        }
        return $c[$familyId];
    }

    private static function member(int $userId, int $agencyId): bool
    {
        if ($userId <= 0) return false;
        return DB::table('role_assignments as ra')->leftJoin('centres as c', 'c.id', '=', 'ra.centre_id')->where('ra.user_id', $userId)
            ->where(fn ($w) => $w->where('ra.agency_id', $agencyId)->orWhere('c.agency_id', $agencyId))->exists();
    }

    /* ── resolvers for what is not a table row ─────────────────────────────────────────── */

    /** A help article: its title from the article's own front matter (resources/help/<audience>/<slug>.md). */
    private static function fn_help(string $slug, ?int $agencyId): ?string
    {
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,120}$/i', $slug)) return null;
        foreach (glob(resource_path('help') . '/*/' . $slug . '.md') ?: [] as $f) {
            $head = (string) @file_get_contents($f, false, null, 0, 2000);
            if (preg_match('/^title:\s*["\']?(.+?)["\']?\s*$/mi', $head, $m)) return trim($m[1]);
            if (preg_match('/^#\s+(.+)$/m', $head, $m)) return trim($m[1]);
        }
        return null;   // no such article: a slug is a guess, not a name
    }

    /** A document: its title, when its owner (family, child, person, centre or agency) is this agency's. */
    private static function fn_document(string $id, ?int $agencyId): ?string
    {
        if (! ctype_digit($id)) return null;
        $d = DB::table('documents')->where('id', (int) $id)->first(['scope_type', 'scope_id', 'title']);
        if (! $d) return null;
        if ($agencyId !== null) {
            $t = strtolower((string) $d->scope_type);
            $sid = (int) $d->scope_id;
            $ok = str_contains($t, 'famil') ? self::familyAgency($sid) === $agencyId
                : (str_contains($t, 'child') ? self::familyAgency((int) DB::table('children')->where('id', $sid)->value('family_id')) === $agencyId
                : (str_contains($t, 'centre') ? self::centreAgency($sid) === $agencyId
                : (str_contains($t, 'agenc') ? $sid === $agencyId
                : (str_contains($t, 'user') || str_contains($t, 'staff') ? self::member($sid, $agencyId) : false))));
            if (! $ok) return null;
        }
        $n = trim((string) $d->title);
        return $n !== '' ? mb_substr($n, 0, 120) : 'Document';
    }

    /* ── helpers ────────────────────────────────────────────────────────────────────────── */

    /** "leave-types" -> hr_leave_types / leave_types, when exactly one table fits. */
    public static function tableFor(string $seg): ?string
    {
        if ($seg === '') return null;
        $s = strtolower(str_replace('-', '_', $seg));
        $tables = self::tables();
        $cands = array_unique([$s, $s . 's', rtrim($s, 's'), preg_replace('/y$/', 'ies', $s), preg_replace('/ies$/', 'y', $s), $s . 'es']);
        foreach ($cands as $c) if (isset($tables[$c])) return $c;
        $hits = [];
        foreach ($cands as $c) foreach (array_keys($tables) as $t) if (str_ends_with($t, '_' . $c)) $hits[$t] = true;
        return count($hits) === 1 ? array_key_first($hits) : null;
    }

    private static function tables(): array
    {
        if (self::$tables === null) {
            $db = DB::getDatabaseName();
            self::$tables = array_flip(DB::table('information_schema.tables')->where('table_schema', $db)->pluck('TABLE_NAME')->map(fn ($v) => (string) $v)->all());
        }
        return self::$tables;
    }

    private static function columns(string $t): array
    {
        return self::$cols[$t] ??= (isset(self::tables()[$t]) ? Schema::getColumnListing($t) : []);
    }

    private static function words(string $v): string
    {
        return mb_substr(ucfirst(trim(preg_replace('/[_-]+/', ' ', $v))), 0, 80);
    }

    private static function howWords(array $s): string
    {
        if (! empty($s['secret'])) return isset($s['why']) ? 'never named (' . $s['why'] . ')' : 'never named (secret)';
        if (! empty($s['literal'])) return 'its own words';
        if (isset($s['fn'])) return 'resolver ' . $s['fn'];
        return $s['t'] . '.' . implode('+', $s['c'] ?: [$s['p'] ?? '?']) . ' (' . $s['scope'] . ')';
    }
}
