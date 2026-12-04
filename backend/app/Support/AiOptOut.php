<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "DON'T USE AI FOR MY CHILD" - THE FAMILY'S CHOICE (2026-12-04).
 *
 * Anthony, on the AI privacy sweep: "Family AI opt-out" - a parent switch so AI is not used on their child's records
 * or photos. One answer per FAMILY (families.ai_opt_out), so it covers every child in it. The primary parent decides
 * (guardians.is_primary; every parent when the family has none), the same rule as photo permission (MediaConsent).
 * Staff and admins can see it, never change it: it is the parent's choice.
 *
 * What it stops, each at its own door (grep AiOptOut::):
 *   - per-child AI writing: observation structuring (AiObservationController), report card drafts
 *     (ReportCardController::draftFor), the day story (DailyEventController::digest, AiDigestService::generate),
 *     the parent's daily email note (ParentDailySummaryCommand), the weekly recap (AiController::weeklyRecap), and
 *     AnthropicService itself as the last line - each falls back to the non-AI version it already had;
 *   - photo tagging: the child is never in the list the AI gets, a photo already tagged with them is not sent,
 *     and an AI answer naming them is ignored (PhotoTagController::classifyPhoto);
 *   - their moments are left out of the educator's AI "day in a few lines" (EducatorDailySummaryCommand);
 *   - the ✨ AI writing help on an incident report about them (AiAssistController::write, child_id).
 * Not covered, on purpose: Play Spark (age bands and counts only, no child), Ask KiddieTrac and the director digest
 * (admin look-ups, not writing about a child), and email translation (the parent chose that language). Names are
 * hidden from the AI everywhere anyway (the masking in AiConfig::registerHttp).
 */
final class AiOptOut
{
    /** @var array<int, bool> family id => opted out (per request) */
    private static array $fam = [];
    /** @var array<int, int> child id => family id (per request) */
    private static array $kidFam = [];

    public const MESSAGE = 'This family has asked that AI isn\'t used for their child. Please write it yourself.';

    public static function ready(): bool
    {
        static $ok = null;

        return $ok ??= Schema::hasColumn('families', 'ai_opt_out');
    }

    public static function family(int $familyId): bool
    {
        if ($familyId <= 0 || ! self::ready()) {
            return false;
        }
        if (! array_key_exists($familyId, self::$fam)) {
            self::$fam[$familyId] = (bool) DB::table('families')->where('id', $familyId)->value('ai_opt_out');
        }

        return self::$fam[$familyId];
    }

    public static function child(int $childId): bool
    {
        return $childId > 0 && in_array($childId, self::childIds([$childId]), true);
    }

    /**
     * The opted-out children among $ids.
     *
     * @param  array<int|string>  $ids
     * @return int[]
     */
    public static function childIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($i) => $i > 0)));
        if (! $ids || ! self::ready()) {
            return [];
        }
        $missing = array_values(array_diff($ids, array_keys(self::$kidFam)));
        if ($missing) {
            foreach (DB::table('children as c')->join('families as f', 'f.id', '=', 'c.family_id')->whereIn('c.id', $missing)
                ->get(['c.id', 'c.family_id', 'f.ai_opt_out']) as $r) {
                self::$kidFam[(int) $r->id] = (int) $r->family_id;
                self::$fam[(int) $r->family_id] = (bool) $r->ai_opt_out;
            }
            foreach ($missing as $m) {
                self::$kidFam[$m] = self::$kidFam[$m] ?? 0;
            }
        }

        return array_values(array_filter($ids, fn ($i) => ! empty(self::$fam[self::$kidFam[$i] ?? 0])));
    }

    /** For a service that writes about one child: refuse before anything is sent. */
    public static function assertAllowed(int $childId): void
    {
        if (self::child($childId)) {
            throw new \RuntimeException('ai_opt_out: ' . self::MESSAGE);
        }
    }

    /** Who decides for a family: its primary parent(s), else every parent. @return int[] */
    public static function deciders(int $familyId): array
    {
        $g = DB::table('guardians')->where('family_id', $familyId)->whereNotNull('user_id')->get(['user_id', 'is_primary']);
        $p = $g->where('is_primary', 1)->pluck('user_id');

        return ($p->isNotEmpty() ? $p : $g->pluck('user_id'))->map(fn ($v) => (int) $v)->unique()->values()->all();
    }

    /** After a save, so the same request reads the new answer. */
    public static function forget(int $familyId): void
    {
        unset(self::$fam[$familyId]);
        self::$kidFam = array_filter(self::$kidFam, fn ($f) => $f !== $familyId);
    }
}
