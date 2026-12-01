<?php

namespace App\Support;

use App\Services\EmailTemplate;

/**
 * FAMILY EMAILS THAT WERE HAND-BUILT, NOW IN THE HOUSE FRAME (2026-11-27 sweep, after Anthony: "supplies needed
 * email ... isn't in the typical format - pls full sweep").
 *
 * Each of these used to draw its own <div> card (or the old KiddieTrac-only Blade layout) instead of the
 * EmailTemplate wrapper, so it had no agency branding, a different header and footer, and no dark palette:
 *  - formRequest: "please complete this form" (FormsController::emailToParents)
 *  - invoiceCopy: the copy of an invoice a parent emails to themselves (LedgerController::emailMyInvoice)
 *  - welcomeBack: an archived family restored (App\Support\FamilyRestoredNotice, wbk1201)
 * Pure builders: no mail, no writes. Plain text comes from AddPlainTextPart.
 */
final class FamilyNoticeMail
{
    private static function e($s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    private static function p(string $t, string $extra = ''): string
    {
        return '<p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#1E293B;' . $extra . '">' . $t . '</p>';
    }

    private static function button(?int $agencyId, string $label, string $href): string
    {
        $c = self::e(EmailTemplate::brandColours($agencyId)['primary'] ?? '#1F6080');

        return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:6px 0 16px;"><tr>'
            . '<td bgcolor="' . $c . '" style="background:' . $c . ';border-radius:10px;">'
            . '<a class="kt-btn" href="' . self::e($href) . '" style="display:inline-block;padding:13px 24px;font-size:15px;font-weight:800;color:#FFFFFF;text-decoration:none;border-radius:10px;">'
            . self::e($label) . '</a></td></tr></table>';
    }

    private static function signoff(string $team): string
    {
        return self::p('Thank you,<br><strong>The ' . self::e($team) . ' team</strong>', 'margin:4px 0 0;');
    }

    private static function team(?int $agencyId): string
    {
        return ($agencyId ? FamilyFacingName::agency($agencyId) : '') ?: 'KiddieTrac';
    }

    /**
     * WELCOME BACK (wbk1201, 2026-12-01, Anthony: "when a family is restored ... does an email get sent out to the
     * family"). Sent by App\Support\FamilyRestoredNotice to each guardian when an archived family is restored.
     *
     * @return array{subject:string, html:string}
     */
    public static function welcomeBack(?int $agencyId, ?int $centreId, string $first, string $kidList, string $appUrl,
        ?string $setPasswordUrl = null, ?string $firstDayBack = null): array
    {
        /* MORE DETAIL (wbk1201b, 2026-12-01, Anthony: "write a more detailed email ... should have the links to download the
           apps"; restoring now makes every guardian set a new password, re-confirm their details, add current photos of
           themselves and each child, and sign the Privacy Policy & NDA / privacy notice when not signed or a new version -
           App\Support\RestoreReconfirm). The email says all of that up front, so the sign-in that follows holds no surprises. */
        $org = FamilyFacingName::org($centreId, $agencyId, 'your child care');
        $product = Brand::name($agencyId) ?: 'KiddieTrac';
        $team = self::team($agencyId);
        $agency = $agencyId ? \Illuminate\Support\Facades\DB::table('agencies')->where('id', $agencyId)->first(['contact_email', 'contact_phone']) : null;
        $dayLine = '';
        if ($firstDayBack) {
            try { $dayLine = \Carbon\Carbon::parse($firstDayBack)->format('l, F j, Y'); } catch (\Throwable $e) { $dayLine = ''; }
        }
        $h = fn (string $t) => '<div class="kt-h" style="margin:18px 0 8px;font-size:17px;font-weight:800;color:#0B1F3A;">' . $t . '</div>';
        /* THE COMEBACK CHECKLIST (wbk1201d, 2026-12-01, Anthony: "the 1 to 5 step make this look more exciting its so
           boring"). Each step is its own card: a colour of its own (a solid stripe + an emoji badge, which keep their
           colour in dark mode - only the card face goes dark, via .kt-panel), "STEP n", the title and a time chip. */
        $step = function (int $n, string $emoji, string $accent, string $tint, string $title, string $text, string $chip) {
            return '<table role="presentation" class="kt-panel" cellpadding="0" cellspacing="0" border="0" width="100%" style="width:100%;margin:0 0 12px;background:' . $tint . ';border:1px solid ' . $tint . ';border-radius:16px;border-collapse:separate;overflow:hidden;"><tr>'
                . '<td width="6" bgcolor="' . $accent . '" style="width:6px;background:' . $accent . ';border-radius:16px 0 0 16px;font-size:0;line-height:0;">&nbsp;</td>'
                . '<td valign="top" width="64" style="width:64px;padding:16px 0 16px 14px;">'
                . '<div style="width:48px;height:48px;line-height:48px;border-radius:24px;background:' . $accent . ';text-align:center;font-size:24px;">' . $emoji . '</div></td>'
                . '<td valign="top" style="padding:14px 16px 15px 12px;">'
                . '<div style="font-size:11px;font-weight:800;letter-spacing:1.4px;color:' . $accent . ';text-transform:uppercase;margin:0 0 2px;">Step ' . $n
                . ' &nbsp;<span style="display:inline-block;padding:1px 8px;border-radius:999px;background:' . $accent . ';color:#FFFFFF;font-size:10.5px;letter-spacing:.4px;text-transform:none;font-weight:700;">' . $chip . '</span></div>'
                . '<div style="font-size:16.5px;font-weight:800;color:#0B1F3A;line-height:1.35;margin:0 0 3px;">' . $title . '</div>'
                . '<div style="font-size:14px;line-height:1.55;color:#334155;">' . $text . '</div>'
                . '</td></tr></table>';
        };
        $banner = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="width:100%;margin:20px 0 14px;"><tr>'
            . '<td bgcolor="#1B3A63" style="background:#1B3A63;background-image:linear-gradient(135deg,#6366F1 0%,#0EA5E9 50%,#10B981 100%);border-radius:16px;padding:16px 18px;">'
            . '<div style="font-size:12px;font-weight:800;letter-spacing:1.6px;color:#E0F2FE;text-transform:uppercase;">🚀 Your comeback checklist</div>'
            . '<div style="font-size:20px;font-weight:900;color:#FFFFFF;line-height:1.3;margin:4px 0 2px;">5 quick steps before your first day back</div>'
            . '<div style="font-size:13.5px;color:#F0F9FF;">⏱️ About 5 minutes in total. The app walks you through each one when you sign in.</div>'
            . '</td></tr></table>';

        $apps = PlayBadge::forAgency($agencyId);
        if ($apps === '') {
            $b = Brand::forAgency($agencyId);
            $links = array_filter([
                ! empty($b['play_url']) ? '<a href="' . self::e($b['play_url']) . '" style="color:#1F6FB2;font-weight:700;">Android app (Google Play)</a>' : null,
                ! empty($b['ios_url']) ? '<a href="' . self::e($b['ios_url']) . '" style="color:#1F6FB2;font-weight:700;">iPhone app (App Store)</a>' : null,
            ]);
            $apps = self::p($links ? implode(' &nbsp;·&nbsp; ', $links) : 'Search for <strong>' . self::e($product) . '</strong> in the App Store or Google Play, or use it in your web browser at <a href="' . self::e($appUrl) . '" style="color:#1F6FB2;">' . self::e(preg_replace('#^https?://#', '', $appUrl)) . '</a>.');
        }

        /* PHOTOS (wbk1201c, 2026-12-01, Anthony: "welcome back email should have some nice images small or big"). From
           KiddieTrac's own website photo set, hosted with the other email images (public/email/welcome-back-*.jpg):
           a wide "back together" photo under the greeting, and two small ones beside the app section. Fixed width
           attributes for Outlook, alt text for blocked images, rounded corners. */
        $img = 'https://api.kiddietrac.com/email/welcome-back-';
        $hero = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="width:100%;margin:2px 0 16px;"><tr><td>'
            . '<img src="' . $img . 'hero.jpg" width="520" alt="Two children walking hand in hand" style="display:block;width:100%;max-width:520px;height:auto;border:0;border-radius:14px;"></td></tr></table>';
        $pair = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="width:100%;margin:4px 0 14px;"><tr>'
            . '<td width="50%" valign="top" style="padding-right:6px;"><img src="' . $img . 'art.jpg" width="250" alt="Painting at the art table" style="display:block;width:100%;max-width:250px;height:auto;border:0;border-radius:12px;"></td>'
            . '<td width="50%" valign="top" style="padding-left:6px;"><img src="' . $img . 'story.jpg" width="250" alt="Story time with a picture book" style="display:block;width:100%;max-width:250px;height:auto;border:0;border-radius:12px;"></td>'
            . '</tr></table>';

        $reach = array_filter([
            ! empty($agency->contact_email) ? '<a href="mailto:' . self::e($agency->contact_email) . '" style="color:#1F6FB2;">' . self::e($agency->contact_email) . '</a>' : null,
            ! empty($agency->contact_phone) ? self::e($agency->contact_phone) : null,
        ]);

        $body = self::p('Hi ' . self::e(trim($first) !== '' ? $first : 'there') . ',')
            . self::p('Welcome back to <strong>' . self::e($org) . '</strong>! Your family\'s account is open again, and we are so happy to have '
                . '<strong>' . self::e($kidList) . '</strong> back with us.'
                . ($dayLine !== '' ? ' We look forward to seeing you on <strong>' . self::e($dayLine) . '</strong>.' : ''))
            . $hero
            . EmailTemplate::calloutBox('<strong>Everything is where you left it.</strong> Your messages, photos, daily updates, forms, invoices and records '
                . 'are all still in ' . self::e($product) . '.', 'success')

            . $banner
            . $step(1, '🔐', '#6366F1', '#EEF2FF', 'Set a new password', 'For your security, your old password retired when your account was restored. '
                . ($setPasswordUrl ? 'Tap the button below and pick a fresh one.' : 'Use "Forgot password" on the sign-in page to pick a fresh one.'), '1 min')
            . $step(2, '📇', '#0EA5E9', '#E0F2FE', 'Check your details', 'Phone, address, emergency contacts and everyone allowed to pick up '
                . self::e($kidList) . '. Update anything that has changed.', '1 min')
            . $step(3, '📸', '#F97316', '#FFF7ED', 'Say cheese! Add current photos', 'A clear, recent photo of you and of ' . self::e($kidList)
                . ' so the team knows you at drop-off and pick-up. A new one is needed even if you had one before.', '1 min')
            . $step(4, '✍️', '#10B981', '#ECFDF5', 'Review and sign', 'The Privacy Policy and confidentiality agreement (NDA), and our privacy notice, if you have not signed them yet or they changed since you last did.', '1 min')
            . $step(5, '🩺', '#EC4899', '#FDF2F8', 'Health and care notes', 'Allergies, medical conditions, medication and anything the room needs to keep '
                . self::e($kidList) . ' safe and happy, plus any forms waiting for you.', '1 min')
            . self::p('🎉 <strong>That\'s it, you\'re all set!</strong>' . ($dayLine !== '' ? ' See you on ' . self::e($dayLine) . '.' : ' We can\'t wait to see you.'), 'text-align:center;font-size:15.5px;margin:6px 0 14px;')
            . ($setPasswordUrl
                ? '<div style="height:6px;line-height:6px;font-size:0;">&nbsp;</div>'
                    . self::button($agencyId, 'Set your new password', $setPasswordUrl)
                    . self::p('This link works once and expires in ' . \App\Support\SetPasswordLink::DAYS . ' days. If it has expired, use "Forgot password" on the sign-in page.', 'font-size:13px;color:#64748B;')
                : self::button($agencyId, 'Open ' . $product, $appUrl))

            . $h('Get the app')
            . $pair
            . self::p('Stay connected from your phone: daily updates and photos, messages with your educators, attendance, absences, invoices and payments, all in one place.', 'margin-bottom:6px;')
            . $apps
            . self::p('Prefer a computer? Sign in at <a href="' . self::e($appUrl) . '" style="color:#1F6FB2;">' . self::e(preg_replace('#^https?://#', '', $appUrl)) . '</a> with your email and your new password.', 'font-size:13.5px;color:#475569;margin-top:10px;')

            . $h('Questions?')
            . self::p('We are here to help with days, rooms, billing or anything else'
                . ($reach ? ': ' . implode(' or ', $reach) . '.' : '. Just get in touch with ' . self::e($org) . '.'))
            . self::signoff($team);

        return [
            'subject' => 'Welcome back to ' . $org . ' - a few quick steps before your first day',
            'html' => EmailTemplate::wrap($agencyId, $body, [
                'eyebrow' => '🎉 WELCOME BACK', 'title' => 'Welcome back',
                'subtitle' => 'From ' . $org,
                'preheader' => 'Your family\'s account at ' . $org . ' is open again. Set a new password and add current photos before your first day.',
            ]),
        ];
    }

    /** "Please complete this form". @return array{subject:string, html:string} */
    public static function formRequest(int $agencyId, string $title, ?string $description): array
    {
        $team = self::team($agencyId);
        $body = self::p('Hello,')
            . self::p('Please take a moment to complete <strong>' . self::e($title) . '</strong> for ' . self::e($team) . '. It only takes a few minutes in the app.')
            . ($description ? '<table role="presentation" class="kt-panel" cellpadding="0" cellspacing="0" border="0" width="100%" style="width:100%;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:12px;margin:0 0 16px;"><tr>'
                . '<td style="padding:12px 16px;font-size:14px;line-height:1.55;color:#334155;">' . nl2br(self::e($description)) . '</td></tr></table>' : '')
            . self::button($agencyId, 'Open the form', 'https://app.kiddietrac.com/dashboard.html#forms')
            . self::p('Or sign in to the app and open <strong>Forms</strong>.', 'font-size:13px;color:#64748B;')
            . self::signoff($team);

        return [
            'subject' => 'Please complete: ' . $title . ' — ' . $team,
            'html' => EmailTemplate::wrap($agencyId, $body, [
                'eyebrow' => '📝 FORM TO COMPLETE', 'title' => $title,
                'subtitle' => 'From ' . $team,
                'preheader' => 'Please complete ' . $title . ' for ' . $team . '.',
            ]),
        ];
    }

    /** The copy of an invoice a parent sent to themselves. @return array{subject:string, html:string} */
    public static function invoiceCopy(?int $agencyId, string $number, string $first, float $balance): array
    {
        $team = self::team($agencyId);
        $box = $balance > 0.005
            ? EmailTemplate::calloutBox('Balance due: <strong>$' . number_format($balance, 2) . '</strong>', 'warning')
            : EmailTemplate::calloutBox('This invoice is paid in full. Thank you! 🎉', 'success');
        $body = self::p('Hi ' . self::e($first) . ',')
            . self::p('As you asked, a copy of your invoice <strong>' . self::e($number) . '</strong> from ' . self::e($team) . ' is attached to this email as a PDF.')
            . $box
            . self::button($agencyId, 'View your billing', 'https://app.kiddietrac.com/dashboard.html#billing')
            . self::p('You asked for this copy from your account. If you didn’t, you can ignore this email.', 'font-size:13px;color:#64748B;')
            . self::signoff($team);

        return [
            'subject' => 'Your invoice ' . $number,
            'html' => EmailTemplate::wrap($agencyId, $body, [
                'eyebrow' => '🧾 INVOICE COPY', 'title' => 'Your invoice ' . $number,
                'subtitle' => $balance > 0.005 ? 'Balance due $' . number_format($balance, 2) : 'Paid in full',
                'preheader' => 'A copy of your invoice ' . $number . ' is attached.',
            ]),
        ];
    }

    /**
     * The parent welcome with sign-in details (App\Mail\WelcomeEmail, role parent; sent from FamilyController::invite
     * when a director adds a guardian who has no account yet). It used the old KiddieTrac-only Blade layout
     * (emails.welcome); now the house frame, so a white-label agency's branding, footer and dark palette apply.
     *
     * NO PASSWORD IN THE EMAIL (2026-11-27, Anthony). It printed the temporary password the invite generated. It now
     * carries a one-time "Set your password" link ($setPasswordUrl, App\Support\SetPasswordLink: 7 days, works once,
     * void once used). With no link (an account that already has a password) it says to sign in with it. The centre
     * is named the way families know it (FamilyFacingName), the product by the agency's brand.
     *
     * @return array{subject:string, html:string}
     */
    public static function welcome(?int $agencyId, ?int $centreId, string $first, string $email, ?string $setPasswordUrl,
        ?string $childNames, string $appUrl): array
    {
        $org = FamilyFacingName::org($centreId, $agencyId, 'your child care');
        $product = Brand::name($agencyId) ?: 'KiddieTrac';
        $team = self::team($agencyId);
        $creds = '<table role="presentation" class="kt-panel" cellpadding="0" cellspacing="0" border="0" width="100%" style="width:100%;background:#F1F5F9;border:1px solid #E2E8F0;border-radius:12px;margin:0 0 16px;"><tr>'
            . '<td style="padding:14px 18px;font-size:14px;line-height:1.7;color:#0F172A;">'
            . '<strong>Email:</strong> ' . self::e($email)
            . ($setPasswordUrl ? '<br>Choose your own password with the button below, then sign in with your email and that password.' : '')
            . '</td></tr></table>';
        $body = self::p('Hi ' . self::e($first) . ',')
            . self::p('You\'ve been invited by <strong>' . self::e($org) . '</strong> to use ' . self::e($product) . ', a modern way to stay connected to your child\'s day.')
            . ($childNames ? self::p('Your account is linked to: <strong>' . self::e($childNames) . '</strong>') : '')
            . self::p('Through the parent app, you can see daily updates, get photos, chat with your educators, and view your billing.')
            . '<div class="kt-h" style="margin:6px 0 8px;font-size:17px;font-weight:800;color:#0B1F3A;">Your login</div>'
            . $creds
            . ($setPasswordUrl
                ? self::button($agencyId, 'Set your password', $setPasswordUrl)
                    . self::p('This link works once and expires in ' . \App\Support\SetPasswordLink::DAYS . ' days. If it has expired, use "Forgot password" on the sign-in page or ask '
                        . self::e($org) . ' to send a new invite. If you didn\'t expect this email, you can safely ignore it.', 'font-size:13px;color:#64748B;')
                : self::button($agencyId, 'Log in to ' . $product, $appUrl)
                    . self::p('Sign in with your email and your password. Forgot it? Use "Forgot password" on the sign-in page.', 'font-size:13px;color:#64748B;'))
            . self::signoff($team);

        return [
            'subject' => 'You\'ve been invited to ' . $org . ' on ' . $product,
            'html' => EmailTemplate::wrap($agencyId, $body, [
                'eyebrow' => '👋 WELCOME', 'title' => 'Welcome to ' . $product,
                'subtitle' => 'From ' . $org,
                'preheader' => 'You\'ve been invited to ' . $org . ' on ' . $product . '. Set your password to get started.',
            ]),
        ];
    }
}
