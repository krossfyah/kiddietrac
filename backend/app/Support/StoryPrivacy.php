<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * A CHILD'S STORY IS ABOUT THAT CHILD, FROM THE AGENCY (2026-12-02, Anthony: "some of the parents today stories as example
 * with Natasha (educator) shows the Team at Natasha home child care which it should always refer to the agency name and
 * not educator name and also never mention other kids in the todays story which in this case for Benjamins story it
 * stated Nishan (another child) - full sweep").
 *
 * Two faults, one cause each:
 *  - Group photos put ONE caption on every child in the photo ("...now its a secret hide out according to Nishan"), and
 *    the stories fed captions, notes and observations to the AI as written - so Benjamin's story named Nishan.
 *  - The stories were handed the centre's name, and an iLearn home is named after its provider ("Natasha Satnarine"),
 *    so the AI signed off "the team at Natasha's home child care". FamilyFacingName already held the rule
 *    (provider-named home -> the agency); the AI stories were never moved onto it.
 *
 * Every AI story a family reads goes through here (the day's story in the app, the overnight story, the end-of-day
 * email note, the weekly email note, the app's "This week" recap):
 *   scrub($text, $childId)  other children's names -> "a friend", in what goes IN to the AI and what comes OUT of it,
 *                           and in the templated stories written when the AI is off.
 *   rules($childId, $name)  the instructions every story prompt carries (privacy + who it comes from).
 *   team($childId)          "the iLearn Home Childcare team" / "the Sunny Meadows Childcare team".
 * Names match as whole words, as written, Capitalised or in CAPITALS (a child called "Will" never eats "will"); a
 * surname only counts after a first name ("Brown rice" is not a child); the child's own family's names are never touched.
 */
final class StoryPrivacy
{
    /** Names that are also everyday words: left alone at the start of a sentence ("Hope you…", "Will they…"). */
    private const WORDS = ['will' => 1, 'may' => 1, 'hope' => 1, 'joy' => 1, 'grace' => 1, 'faith' => 1, 'june' => 1,
        'april' => 1, 'august' => 1, 'summer' => 1, 'autumn' => 1, 'winter' => 1, 'sunny' => 1, 'star' => 1, 'sky' => 1,
        'rain' => 1, 'river' => 1, 'story' => 1, 'bill' => 1, 'mark' => 1, 'pat' => 1, 'art' => 1, 'chase' => 1, 'dawn' => 1,
        'eve' => 1, 'angel' => 1, 'honey' => 1, 'bear' => 1, 'brook' => 1, 'rose' => 1, 'lily' => 1, 'ivy' => 1, 'ruby' => 1,
        'amber' => 1, 'olive' => 1, 'hazel' => 1, 'pearl' => 1, 'jade' => 1, 'sage' => 1, 'max' => 1, 'king' => 1];

    /** @var array<int, array{re:?string, at:int}> */
    private static array $memo = [];

    /** The child's family centre and agency: [centreId, agencyId]. */
    public static function home(int $childId): array
    {
        $r = DB::table('children as c')->join('families as f', 'f.id', '=', 'c.family_id')
            ->leftJoin('centres as ce', 'ce.id', '=', 'f.centre_id')
            ->where('c.id', $childId)->first(['f.centre_id', 'ce.agency_id']);

        return [$r && $r->centre_id ? (int) $r->centre_id : null, $r && $r->agency_id ? (int) $r->agency_id : null];
    }

    /** Who the story comes from: "the iLearn Home Childcare team" for a provider-named home, else "the <centre> team". */
    public static function team(int $childId): string
    {
        [$centre, $agency] = self::home($childId);

        return FamilyFacingName::team($centre, $agency);
    }

    /** The organisation alone ("iLearn Home Childcare" / "Sunny Meadows Childcare"), for a "centre" fact. */
    public static function org(int $childId): string
    {
        [$centre, $agency] = self::home($childId);

        return FamilyFacingName::org($centre, $agency, 'the child care centre');
    }

    /** The lines every family story prompt carries. */
    public static function rules(int $childId, string $name): string
    {
        $team = self::team($childId);

        return "PRIVACY AND NAMES (non-negotiable):\n"
            . "- This story is about {$name} ONLY. Never name, describe, quote or single out any other child, even when a name\n"
            . "  appears in the notes, captions or observations (one caption is shared by every child in a group photo).\n"
            . "  Say \"a friend\", \"friends\" or \"the other children\" instead. \"a friend\" in the data stands for another child.\n"
            . "- Never present an educator's name as the name of the program or organisation (never \"the team at <person>\",\n"
            . "  never \"<person>'s home child care\"). The care comes from {$team}; any closing line comes from {$team}.\n";
    }

    /**
     * Family-safe story text: other children's names -> "a friend" ("a friend's" for a possessive, "A friend" at the
     * start of a sentence), and a provider-named home never stands for the organisation ("the team at Natasha's home
     * child care" -> "the iLearn Home Childcare team"; the provider's full name -> her first name).
     */
    public static function scrub(?string $text, int $childId): string
    {
        $text = (string) $text;
        if (trim($text) === '' || $childId <= 0) {
            return $text;
        }
        $text = self::brand($text, $childId);
        $re = self::pattern($childId);
        if ($re === null) {
            return $text;
        }
        $out = preg_replace_callback($re, function ($m) use ($text) {
            [$hit, $at] = $m[0];
            $start = (bool) preg_match('/(^|[.!?:\n]\s*)$/u', substr($text, 0, $at));
            $word = mb_strtolower((string) preg_replace("/['\u{2019}]s$/u", '', (string) preg_split('/\s+/u', $hit)[0]));
            if (isset(self::WORDS[$word]) && $start) {
                return $hit;
            }
            $f = preg_match("/['\u{2019}]s$/u", $hit) ? "a friend's" : 'a friend';

            return $start ? ucfirst($f) : $f;
        }, $text, -1, $count, PREG_OFFSET_CAPTURE);

        return is_string($out) ? $out : $text;
    }

    /** A provider-named home is never the organisation in a family's story. */
    private static function brand(string $text, int $childId): string
    {
        try {
            [$centre, $agency] = self::home($childId);
            if (! $centre || ! FamilyFacingName::isProviderNamed($centre)) {
                return $text;
            }
            $raw = trim((string) DB::table('centres')->where('id', $centre)->value('name'));
            $first = trim((string) preg_split('/\s+/u', $raw)[0]);
            if ($first === '' || mb_strlen($first) < 2) {
                return $text;
            }
            $team = FamilyFacingName::team($centre, $agency);
            $org = FamilyFacingName::org($centre, $agency, '');
            $who = '(?:' . preg_quote($raw, '/') . '|' . preg_quote($first, '/') . ")(?:['\u{2019}]s)?";
            $home = '(?:home\s+child\s*care|home\s+daycare|day\s*care|child\s*care|home)';
            // "the Team at Natasha home child care" / "the team at Natasha Satnarine" -> "the iLearn Home Childcare team"
            $text = (string) preg_replace_callback('/\b(the\s+)?team\s+at\s+' . $who . '(?:\s+' . $home . ')?\b/iu',
                fn ($m) => ($m[0][0] === 'T' ? ucfirst($team) : $team), $text);
            // "Natasha's home child care" -> "iLearn Home Childcare"
            if ($org !== '') {
                $text = (string) preg_replace('/\b' . $who . '\s+home\s+child\s*care\b/iu', $org, $text);
            }
            // "Natasha Satnarine" -> "Natasha" (first names only to families)
            if ($raw !== $first) {
                $text = (string) preg_replace('/\b' . preg_quote($raw, '/') . '\b/u', $first, $text);
            }
        } catch (\Throwable $e) {
        }

        return $text;
    }

    /** scrub() over every string in an array (facts given to the AI as JSON). */
    public static function scrubAll($value, int $childId)
    {
        if (is_string($value)) {
            return self::scrub($value, $childId);
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = self::scrubAll($v, $childId);
            }
        }

        return $value;
    }

    /** True when $text names another child. */
    public static function namesOther(?string $text, int $childId): bool
    {
        return self::scrub($text, $childId) !== (string) $text;
    }

    private static function pattern(int $childId): ?string
    {
        $m = self::$memo[$childId] ?? null;
        if ($m !== null && time() - $m['at'] < 300) {
            return $m['re'];
        }
        $re = null;
        try {
            [, $agency] = self::home($childId);
            $own = DB::table('children')->where('id', $childId)->first(['family_id']);
            if ($agency && $own) {
                $mine = [];
                foreach (DB::table('children')->where('family_id', $own->family_id)->get(['first_name', 'last_name', 'preferred_name']) as $c) {
                    foreach (array_merge(self::tokens($c, false), self::tokens($c, true)) as $t) {
                        $mine[mb_strtolower($t)] = true;
                    }
                }
                $others = DB::table('children as c')->join('families as f', 'f.id', '=', 'c.family_id')
                    ->join('centres as ce', 'ce.id', '=', 'f.centre_id')
                    ->where('ce.agency_id', $agency)->where('c.family_id', '!=', $own->family_id)
                    ->whereNull('c.deleted_at')
                    ->get(['c.first_name', 'c.last_name', 'c.preferred_name']);
                $first = [];
                $last = [];
                foreach ($others as $c) {
                    foreach (self::tokens($c, false) as $t) {
                        if (! isset($mine[mb_strtolower($t)])) { $first[$t] = true; }
                    }
                    foreach (self::tokens($c, true) as $t) {
                        if (! isset($mine[mb_strtolower($t)])) { $last[$t] = true; }
                    }
                }
                if ($first) {
                    $one = self::alts(array_keys($first));
                    $any = self::alts(array_merge(array_keys($first), array_keys($last)));
                    // "Nishan", "Nishan's", "Nishan Kumar" (one friend, not two)
                    $re = '/(?<![\p{L}\p{N}])' . $one . '(?:\s+' . $any . "){0,2}(?:['\u{2019}]s)?(?![\\p{L}\\p{N}])/u";
                }
            }
        } catch (\Throwable $e) {
            $re = null;
        }
        self::$memo[$childId] = ['re' => $re, 'at' => time()];

        return $re;
    }

    /** Alternation of the names as written, Capitalised and in CAPITALS, longest first. */
    private static function alts(array $names): string
    {
        $set = [];
        foreach ($names as $n) {
            foreach ([$n, mb_strtoupper(mb_substr($n, 0, 1)) . mb_substr($n, 1), mb_strtoupper($n)] as $f) {
                if (preg_match('/^\p{Lu}/u', $f)) { $set[$f] = true; }
            }
        }
        $k = array_keys($set);
        usort($k, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return '(?:' . implode('|', array_map(fn ($x) => preg_quote($x, '/'), $k)) . ')';
    }

    /** Name words worth matching (first + preferred, or the surname): 3+ letters, split on spaces and hyphens. */
    private static function tokens(object $c, bool $surname): array
    {
        $out = [];
        foreach ($surname ? [$c->last_name ?? ''] : [$c->first_name ?? '', $c->preferred_name ?? ''] as $v) {
            foreach (preg_split('/[\s\-]+/u', trim((string) $v)) ?: [] as $t) {
                $t = trim($t, " .,'\"()");
                if (mb_strlen($t) >= 3 && preg_match("/^\\p{L}[\\p{L}'\u{2019}]*$/u", $t)) {
                    $out[] = $t;
                }
            }
        }

        return $out;
    }
}
