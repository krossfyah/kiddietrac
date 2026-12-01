<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\AgencyMailer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A FAMILY IS RESTORED: TELL THEM, AND THE OFFICE (wbk1201, 2026-12-01).
 *
 * Anthony: "when a family is restored in the kiddietrac system does an email get sent out to the family and bcc
 * admin/directors and also a bell notification?" - it did not (AdminController::restoreFamily only reopened the
 * records). Chosen: all three. Called after the restore commits, from the Restore button and from a connected
 * system's restore (IntegrationController::restoreFamilyExternal hands over to the same method).
 *
 *  - each guardian (an active account with an address): FamilyNoticeMail::welcomeBack, by first name;
 *  - the agency admins and the directors of the family's centre (CentreScope::managers - never a platform admin or
 *    other outsider): a hidden copy on the FIRST family email only, for those whose "Families restored" staff notice
 *    (StaffNotifyPrefs staff_families) is on for email; a staff member who is a guardian here gets the family's own
 *    email, never a copy;
 *  - the bell: "Welcome back" for the guardians (family_welcome_back), "Family restored" for those staff
 *    (family_restored, held back by Notify::write when their push switch for that topic is off).
 * The agency's "Send notifications and emails" switch and the test-agency suppression still apply to the email.
 */
final class FamilyRestoredNotice
{
    /** @return array{emails:int, copies:int, bells:int} */
    public static function send(int $familyId, int $agencyId, ?string $testTo = null, bool $email = true, ?string $firstDayBack = null,
        array $testBcc = []): array
    {
        $out = ['emails' => 0, 'copies' => 0, 'bells' => 0];
        $family = DB::table('families')->where('id', $familyId)->first(['id', 'family_name', 'centre_id']);
        if (! $family || $agencyId <= 0) return $out;
        $centreId = $family->centre_id ? (int) $family->centre_id : null;

        $kids = DB::table('children')->where('family_id', $familyId)->whereNull('deleted_at')
            ->get(['first_name', 'preferred_name'])
            ->map(fn ($c) => trim((string) ($c->preferred_name ?: $c->first_name)))->filter()->values()->all();
        $kidList = self::names($kids);

        $guardians = DB::table('guardians as g')->join('users as u', 'u.id', '=', 'g.user_id')
            ->where('g.family_id', $familyId)->whereNull('u.deleted_at')
            ->whereNotIn('u.status', ['deactivated', 'suspended'])
            ->get(['u.id', 'u.first_name', 'u.email'])->unique('id')->values();
        $guardianIds = $guardians->pluck('id')->map(fn ($v) => (int) $v)->all();
        $managers = CentreScope::managers($agencyId, $centreId ? [$centreId] : [])
            ->get(['u.id', 'u.first_name', 'u.email'])->unique('id')
            ->reject(fn ($m) => in_array((int) $m->id, $guardianIds, true))->values();

        // ── email ──
        // $email false = the person restoring unticked "Email the family" in the popup: no email, the bells still go.
        if ($testTo !== null || ($email && Suppression::agencyNotificationsEnabled($agencyId))) {
            $copies = $testTo !== null ? array_values($testBcc) : $managers
                ->filter(fn ($m) => filter_var((string) $m->email, FILTER_VALIDATE_EMAIL)
                    && StaffNotifyPrefs::wants((int) $m->id, 'staff_families', 'email', $agencyId))
                ->map(fn ($m) => mb_strtolower(trim((string) $m->email)))->unique()->values()->all();
            $people = $testTo !== null
                ? [(object) ['id' => 0, 'first_name' => (string) ($guardians[0]->first_name ?? 'Jordan'), 'email' => $testTo]]
                : $guardians->all();
            $appUrl = SetPasswordLink::PORTAL;   // the portal (config app.url is the API host)
            foreach ($people as $g) {
                $to = trim((string) $g->email);
                if (! filter_var($to, FILTER_VALIDATE_EMAIL)) continue;
                if ($testTo === null && InvoiceReminders::bounced($to)) continue;
                $copies = array_values(array_filter($copies, fn ($c) => strcasecmp($c, $to) !== 0));
                // A one-time "Set your new password" link per guardian (restoring forces a new password - RestoreReconfirm).
                $setUrl = $testTo !== null ? SetPasswordLink::PORTAL . '/set-password.html?token=SAMPLE-PREVIEW-TOKEN'
                    : SetPasswordLink::issue((int) $g->id, $to);
                $mail = FamilyNoticeMail::welcomeBack($agencyId, $centreId, (string) $g->first_name, $kidList, $appUrl, $setUrl, $firstDayBack);
                $bcc = $copies;
                $copies = [];   // the office's copy rides on the first email only
                $first = trim((string) $g->first_name);
                try {
                    AgencyMailer::forAgency($agencyId)->html($mail['html'], function ($m) use ($to, $first, $mail, $bcc, $testTo) {
                        $m->to($to, $first !== '' ? $first : null)->subject(($testTo !== null ? '[TEST] ' : '') . $mail['subject']);
                        foreach ($bcc as $b) $m->bcc($b);
                        /* It carries the guardian's set-password link, so it reaches a not-yet-claimed account the way a
                           password reset does (SuppressAgencyMail not-onboarded gate; X-KT-Invite, stripped there). */
                        $m->getHeaders()->addTextHeader('X-KT-Invite', '1');
                    });
                    $out['emails']++;
                    $out['copies'] += count($bcc);
                } catch (Throwable $e) {
                    Log::warning('welcome-back email failed', ['family' => $familyId, 'error' => $e->getMessage()]);
                }
            }
        }
        if ($testTo !== null) return $out;

        // ── bell ──
        $org = FamilyFacingName::org($centreId, $agencyId, 'your child care');
        $now = now();
        $rows = [];
        foreach ($guardianIds as $uid) {
            $rows[] = ['user_id' => $uid, 'agency_id' => $agencyId, 'type' => 'family_welcome_back',
                'title' => 'Welcome back to ' . $org, 'body' => 'Your family\'s account is open again. Everything is where you left it.',
                'data' => json_encode(['url' => '/dashboard.html']), 'created_at' => $now];
        }
        $label = trim((string) $family->family_name) !== '' ? trim((string) $family->family_name) : 'A family';
        foreach ($managers as $m) {
            $rows[] = ['user_id' => (int) $m->id, 'agency_id' => $agencyId, 'type' => 'family_restored',
                'title' => 'Family restored · ' . $label,
                'body' => ($kids ? $kidList . ' ' . (count($kids) === 1 ? 'is' : 'are') . ' back. ' : '')
                    . ($out['emails'] > 0 ? 'A welcome-back email went to the family.' : 'No email was sent to the family.'),
                'data' => json_encode(['url' => '/dashboard.html#families', 'family_id' => $familyId]), 'created_at' => $now];
        }
        if ($rows) {
            Notify::write($rows);
            $out['bells'] = count($rows);
        }

        return $out;
    }

    /** "Ava", "Ava and Leo", "Ava, Leo and Mia"; "your child" when none. */
    public static function names(array $names): string
    {
        $names = array_values(array_filter(array_map('trim', $names)));
        if (! $names) return 'your child';
        if (count($names) === 1) return $names[0];
        $last = array_pop($names);

        return implode(', ', $names) . ' and ' . $last;
    }
}
