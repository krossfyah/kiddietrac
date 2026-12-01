<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A RESTORED FAMILY RE-CONFIRMS EVERYTHING (rrc1201, 2026-12-01).
 *
 * Anthony: "restoring an account should force user to reset their password and update their account details including
 * adding parent and child photo (no exceptions)" and "sign off on privacy policy and NDA if they have not done so or if
 * there is a new version".
 *
 * Called by AdminController::restoreFamily for the family's guardian accounts. For each one:
 *  - must_change_password = 1: the password gate (kt-pw-gate.js + EnsurePasswordChanged) makes them choose a new one
 *    at sign-in; setting it from the welcome-back email's set-password link clears it too (setPasswordFromToken);
 *  - onboarded_at = null (and the wizard's resume point cleared): the setup wizard runs again - profile, address and
 *    emergency contact, the family step, the children (photo, allergies, needs), photo permission;
 *  - reconfirm_required_at / reconfirm_family_id / reconfirm_photos: the photos on file NOW are remembered, and an
 *    existing photo no longer counts - the parent's own photo and the photo of every enrolled child of the restored
 *    family must be replaced (a new upload always gets a new file name, so "changed" = "new"). The wizard blanks those
 *    photos and says why; AuthController::updateOnboarding refuses to finish until they are new (pending()).
 *  - The Privacy Policy & NDA (AgreementController) and the agency's privacy notice (PrivacyNoticeController) need no
 *    flag: both ask whoever has not signed / acknowledged the CURRENT version, a decline included, on every sign-in.
 * Platform admins and other outsiders (AgencyOutsiders) are never touched.
 */
final class RestoreReconfirm
{
    /** @return array{users:int, children_photos:int, skipped:int} */
    public static function require(array $guardianUserIds, int $familyId, int $agencyId): array
    {
        $out = ['users' => 0, 'children_photos' => 0, 'skipped' => 0];
        $ids = array_values(array_unique(array_filter(array_map('intval', $guardianUserIds))));
        if (! $ids || $familyId <= 0) return $out;
        $outsiders = AgencyOutsiders::ids();
        $kids = self::enrolledChildren($familyId);
        $out['children_photos'] = count($kids);
        $now = now();
        foreach (DB::table('users')->whereIn('id', $ids)->whereNull('deleted_at')->get(['id', 'photo_url', 'profile_extras']) as $u) {
            if (in_array((int) $u->id, $outsiders, true)) { $out['skipped']++; continue; }
            $extras = json_decode((string) $u->profile_extras, true);
            if (is_array($extras)) unset($extras['onboarding_step']);
            DB::table('users')->where('id', $u->id)->update([
                'must_change_password' => 1,
                'onboarded_at' => null,
                'profile_extras' => is_array($extras) ? json_encode($extras) : $u->profile_extras,
                'reconfirm_required_at' => $now,
                'reconfirm_family_id' => $familyId,
                'reconfirm_photos' => json_encode(['u' => (string) ($u->photo_url ?? ''), 'c' => (object) $kids]),
                'updated_at' => $now,
            ]);
            $out['users']++;
        }
        return $out;
    }

    /** child id => photo on file, for the family's enrolled children. */
    private static function enrolledChildren(int $familyId): array
    {
        $o = [];
        foreach (DB::table('children')->where('family_id', $familyId)->whereNull('deleted_at')
            ->where('enrollment_status', 'enrolled')->whereNull('withdrawn_at')->get(['id', 'photo_url']) as $c) {
            $o[(string) $c->id] = (string) ($c->photo_url ?? '');
        }
        return $o;
    }

    /**
     * What a restored person still owes, or null when nothing (or no restore).
     * @return array{since:string, family_id:int, parent_photo:bool, children:int[]}|null
     */
    public static function pending(int $userId): ?array
    {
        try {
            $u = DB::table('users')->where('id', $userId)->first(['photo_url', 'reconfirm_required_at', 'reconfirm_family_id', 'reconfirm_photos']);
        } catch (Throwable $e) { return null; }
        if (! $u || empty($u->reconfirm_required_at)) return null;
        $snap = json_decode((string) $u->reconfirm_photos, true) ?: [];
        $now = (string) ($u->photo_url ?? '');
        $parent = $now === '' || $now === (string) ($snap['u'] ?? '');
        $children = [];
        $old = is_array($snap['c'] ?? null) ? $snap['c'] : [];
        if ($old) {
            // Only children still enrolled in the family now (one withdrawn since is not owed a photo).
            $live = self::enrolledChildren((int) $u->reconfirm_family_id);
            foreach ($live as $id => $photo) {
                if (! array_key_exists((string) $id, $old)) continue;
                if ($photo === '' || $photo === (string) $old[(string) $id]) $children[] = (int) $id;
            }
        }
        return ['since' => (string) $u->reconfirm_required_at, 'family_id' => (int) $u->reconfirm_family_id,
            'parent_photo' => $parent, 'children' => $children];
    }

    /** The wizard finished with everything new: the restore is re-confirmed. */
    public static function clear(int $userId): void
    {
        DB::table('users')->where('id', $userId)->update(['reconfirm_required_at' => null, 'reconfirm_family_id' => null, 'reconfirm_photos' => null]);
    }
}
