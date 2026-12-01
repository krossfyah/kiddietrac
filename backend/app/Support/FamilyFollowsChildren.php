<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * THE FAMILY RECORD FOLLOWS ITS CHILDREN (pmv1201, 2026-12-01).
 *
 * Anthony: Maya's daily enrollment was changed to Amna (she used to be with Sukhman). Her profile said centre Sukhman,
 * room Amna; "Move to another provider" said she was already moved; and she stayed on Sukhman's list, not Amna's.
 * The provider lists (and ~177 other readers: chat scope, billing, exports) read families.centre_id. Only
 * ChildController::transferChild ever moved it; the daily-enrollment save (CareScheduleController::update) moved the
 * child's placements and left the family behind, and transferChild then refused because the child was already in
 * the destination room. One rule, used by both:
 *
 *  - point(): the family record now belongs to this centre (transferChild's "follows the children who moved", even
 *    on a partial move - Anthony's call 2026-08-27). No-op when it already does.
 *  - settledCentre(): the ONE centre every enrolled child of the family is placed at today (open placements), or
 *    null when the children are split across providers / none is placed. The daily-enrollment save moves the family
 *    only then - a split week or a sibling still with the old provider leaves the family where it is, and says so.
 */
final class FamilyFollowsChildren
{
    /** Point the family at $centreId. @return bool true when it changed. Writes no audit (the caller does). */
    public static function point(int $familyId, int $centreId): bool
    {
        if ($familyId <= 0 || $centreId <= 0) return false;

        return DB::table('families')->where('id', $familyId)
            ->where(fn ($w) => $w->whereNull('centre_id')->orWhere('centre_id', '!=', $centreId))
            ->update(['centre_id' => $centreId, 'updated_at' => now()]) > 0;
    }

    /**
     * THE NEW PROVIDER'S WELCOME (pwl1201, 2026-12-01, Anthony: "with assigning the restored family to a new provider did
     * the new provider email get sent out"). A family whose record moves to a new provider gets that provider's welcome
     * (ProviderWelcomeMailer - photo, bio, how to reach them), the same email a move by "Move to another provider" sends.
     * The daily-enrollment save and the "already placed, family left behind" finish moved the family silently. Every
     * guardian with an address; the agency's mail switches apply inside the mailer. @return int emails sent
     */
    public static function welcome(int $familyId, int $centreId, ?int $agencyId): int
    {
        try {
            $guardians = DB::table('guardians as g')->join('users as u', 'u.id', '=', 'g.user_id')
                ->where('g.family_id', $familyId)->whereNull('u.deleted_at')->whereNotNull('u.email')->where('u.email', '!=', '')
                ->get(['u.email', 'u.first_name'])->map(fn ($u) => ['email' => $u->email, 'first_name' => $u->first_name])->all();
            $kids = DB::table('children')->where('family_id', $familyId)->where('enrollment_status', 'enrolled')->whereNull('deleted_at')
                ->get(['first_name', 'preferred_name'])->map(fn ($c) => $c->preferred_name ?: $c->first_name)->all();
            if (! $guardians) return 0;

            return (int) ProviderWelcomeMailer::sendToFamily($centreId, $agencyId, $guardians, $kids);
        } catch (Throwable $e) {
            Log::warning('provider welcome after family move failed', ['family' => $familyId, 'error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * @return array{centre_id: ?int, held_by: string[]} centre_id = the single centre all enrolled, placed children are
     *         at; held_by = the children placed elsewhere (or across several), by first name, when there is none.
     */
    public static function settledCentre(int $familyId): array
    {
        $rows = DB::table('children as ch')
            ->join('enrollments as e', 'e.child_id', '=', 'ch.id')
            ->join('rooms as r', 'r.id', '=', 'e.room_id')
            ->where('ch.family_id', $familyId)->where('ch.enrollment_status', 'enrolled')->whereNull('ch.deleted_at')
            ->whereNull('e.end_date')
            ->get(['ch.id', 'ch.first_name', 'ch.preferred_name', 'r.centre_id']);
        if ($rows->isEmpty()) return ['centre_id' => null, 'held_by' => []];
        $centres = $rows->pluck('centre_id')->map(fn ($v) => (int) $v)->unique()->values();
        if ($centres->count() === 1) return ['centre_id' => (int) $centres[0], 'held_by' => []];

        // Split: name the children who are not all in one place with the rest.
        $byChild = $rows->groupBy('id');
        $count = $rows->countBy(fn ($r) => (int) $r->centre_id)->sortDesc();
        $main = (int) $count->keys()->first();
        $held = [];
        foreach ($byChild as $kidRows) {
            $cs = $kidRows->pluck('centre_id')->map(fn ($v) => (int) $v)->unique();
            if ($cs->count() > 1 || (int) $cs->first() !== $main) {
                $k = $kidRows->first();
                $held[] = trim((string) ($k->preferred_name ?: $k->first_name));
            }
        }

        return ['centre_id' => null, 'held_by' => array_values(array_filter($held))];
    }

    /**
     * After a save that moved a child's placements: move the family when all its children are now at one other centre.
     * @return array{moved: bool, from: ?string, to: ?string, note: ?string}
     */
    public static function afterPlacementChange(int $childId, int $userId, string $via, ?string $ip = null): array
    {
        $out = ['moved' => false, 'from' => null, 'to' => null, 'note' => null];
        try {
            $familyId = (int) DB::table('children')->where('id', $childId)->value('family_id');
            if ($familyId <= 0) return $out;
            $family = DB::table('families')->where('id', $familyId)->first(['id', 'centre_id', 'family_name']);
            if (! $family) return $out;
            $from = $family->centre_id ? DB::table('centres')->where('id', $family->centre_id)->first(['id', 'name', 'agency_id']) : null;
            $settled = self::settledCentre($familyId);
            $to = $settled['centre_id'] ? DB::table('centres')->where('id', $settled['centre_id'])->first(['id', 'name', 'agency_id']) : null;

            if (! $to) {
                // The child moved, the family did not - only worth saying when this child is no longer at the family's centre.
                $childAtFamily = DB::table('enrollments as e')->join('rooms as r', 'r.id', '=', 'e.room_id')
                    ->where('e.child_id', $childId)->whereNull('e.end_date')->where('r.centre_id', (int) $family->centre_id)->exists();
                if (! $childAtFamily && $from) {
                    $out['note'] = 'The family record stays with ' . $from->name
                        . ($settled['held_by'] ? ' because ' . implode(', ', $settled['held_by']) . ' ' . (count($settled['held_by']) === 1 ? 'is' : 'are') . ' placed elsewhere' : '')
                        . '. Use "Move to another provider" on the family when the whole family moves.';
                }
                return $out;
            }
            if ($from && (int) $from->id === (int) $to->id) return $out;
            // Never across agencies (a placement guard already stops that; this is the second lock).
            if ($from && (int) $from->agency_id !== (int) $to->agency_id) return $out;

            if (self::point($familyId, (int) $to->id)) {
                $out = ['moved' => true, 'from' => $from->name ?? null, 'to' => $to->name, 'note' => null];
                Audit::write([
                    'user_id' => $userId ?: null,
                    'agency_id' => (int) $to->agency_id,
                    'action' => 'family.moved_with_children',
                    'entity_type' => 'family',
                    'entity_id' => $familyId,
                    'payload' => json_encode([
                        'summary' => 'Family record moved from ' . ($from->name ?? 'no provider') . ' to ' . $to->name
                            . ' - every child of the family is now placed there',
                        'family_name' => $family->family_name,
                        'from_centre' => $from ? (int) $from->id : null,
                        'to_centre' => (int) $to->id,
                        'via' => $via,
                        'child_id' => $childId,
                        'provider_welcome_emails' => $out['welcome'] = self::welcome($familyId, (int) $to->id, (int) $to->agency_id),
                    ]),
                    'ip_address' => $ip !== null ? substr($ip, 0, 45) : null,
                    'created_at' => now(),
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('family follow failed', ['child' => $childId, 'error' => $e->getMessage()]);
        }

        return $out;
    }
}
