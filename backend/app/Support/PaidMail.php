<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\InvoiceDocument;
use App\Services\PaymentReceipt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * THE PAYER HEARS ABOUT THEIR PAYMENT (2026-10-31, Anthony: "once the invoices are paid you need to send out the
 * invoices with watermark paid and receipt with the new receipt format").
 *
 * Every recorded payment (manual "Record payment", an e-Transfer request marked paid, Helcim, Stripe autopay) sends
 * its payer ONE email:
 *   - the receipt as a PDF (App\Services\PaymentReceipt - the till-roll receipt with the agency letterhead and barcode);
 *   - when that payment settles the invoice (or the payer's share of a split invoice), the invoice itself as a PDF
 *     stamped PAID with the date.
 * A part payment gets the receipt only; its invoice still shows a balance.
 *
 * The payer is the guardian named on the payment; an unattributed payment goes to the family's billing guardians
 * (InvoiceReminders::guardians - the same people invoices go to). One email per payment per address
 * (payment_paid_mails). Agency email switched off = nothing. Never throws: the money is the record, the email is a
 * courtesy.
 */
final class PaidMail
{
    /**
     * "Invoice X paid in full" on the bell of every guardian of the family, plus an acknowledgement to the staff member
     * who recorded it (none for a payment a partner system recorded). Moved here unchanged from
     * InvoiceController::recordPayment (2026-11-02) so ExternalPaymentSync sends the very same notice.
     */
    public static function paidInFullNotice(object $invoice, int $invoiceId, ?int $recorderUserId): void
    {
        $guardianIds = DB::table('guardians')->where('family_id', $invoice->family_id)->pluck('user_id')->all();
        $rows = [];
        $title = 'Invoice ' . $invoice->invoice_number . ' paid in full';
        $bodyPreview = '$' . number_format((float) $invoice->total, 2) . ' · receipt available in your billing tab';
        $now = now();
        foreach ($guardianIds as $gid) {
            $rows[] = [
                'user_id' => (int) $gid,
                'type' => 'payment',
                'title' => $title,
                'body' => $bodyPreview,
                'data' => json_encode([
                    'url' => '/dashboard.html#billing',
                    'invoice_id' => (int) $invoiceId,
                ]),
                'created_at' => $now,
            ];
        }
        if ($recorderUserId) {
            // Also notify the staff member who recorded the payment
            $rows[] = [
                'user_id' => (int) $recorderUserId,
                'type' => 'invoice',
                'title' => 'Payment recorded · ' . $invoice->invoice_number,
                'body' => 'Marked paid in full. ' . $bodyPreview,
                'data' => json_encode([
                    'url' => '/dashboard.html#admin-billing',
                    'invoice_id' => (int) $invoiceId,
                ]),
                'created_at' => $now,
            ];
        }
        if (! empty($rows)) Notify::write($rows);
    }

    /** Call after the payment row is committed. */
    public static function afterPayment(int $paymentId): void
    {
        try {
            self::send($paymentId, null);
        } catch (Throwable $e) {
            Log::warning('paid mail failed', ['payment' => $paymentId, 'error' => $e->getMessage()]);
        }
    }

    /** The newest succeeded payment on a native or external invoice (for callers that insert without an id). */
    public static function afterLatest(?int $invoiceId, ?int $externalInvoiceId = null): void
    {
        try {
            $q = DB::table('payments')->where('status', 'succeeded');
            $invoiceId ? $q->where('invoice_id', $invoiceId) : $q->where('external_invoice_id', (int) $externalInvoiceId);
            $id = $q->max('id');
            if ($id) self::afterPayment((int) $id);
        } catch (Throwable $e) {
            Log::warning('paid mail (latest) failed', ['invoice' => $invoiceId, 'external' => $externalInvoiceId, 'error' => $e->getMessage()]);
        }
    }

    /* ── WHEN THE MONEY DID NOT MOVE, OR CAME BACK (2026-11-06) ──────────────────────────────────────────────────

       Anthony's billing sweep: a failed auto-pay told the office (PaymentAlerts) and, only when Stripe threw, put a bell
       notice on one guardian; a refund - staff-made or the automatic overpay refund - was a bell notice only. Somebody
       who never opens the app heard nothing about their own money. Both now email the payer (the guardian on the
       charge, else the billing guardians), billing-stamped so an invite not yet accepted does not stop them. */

    /** Auto-pay could not take an invoice. $c is an AutopayRunner candidate; $why is Stripe's status or message. Once a day per invoice per address. */
    public static function failed(object $c, string $why): void
    {
        try {
            $aid = (int) ($c->agency_id ?? 0);
            if (! $aid || ! Suppression::agencyNotificationsEnabled($aid)) return;
            $inv = DB::table('invoices')->where('id', $c->id)->first();
            if (! $inv) return;
            $people = InvoiceReminders::guardians($inv, 'native');
            if (! empty($c->payer_guardian_id)) {
                $named = array_values(array_filter($people, fn ($g) => (int) $g['guardian_id'] === (int) $c->payer_guardian_id));
                if ($named) $people = $named;
            }
            if (! $people) return;
            $tz = DB::table('agencies')->where('id', $aid)->value('timezone') ?: 'America/Toronto';
            $today = now($tz)->toDateString();
            $brand = (string) ($c->autopay_card_brand ?? '');
            $brand = ['visa' => 'Visa', 'mastercard' => 'Mastercard', 'amex' => 'Amex', 'discover' => 'Discover'][strtolower($brand)] ?? ($brand !== '' ? ucfirst($brand) : '');
            $how = trim(($brand !== '' ? $brand : 'saved card') . (! empty($c->autopay_card_last4) ? ' ending ' . $c->autopay_card_last4 : ''));
            // The bank wants the parent to approve it themselves: nothing is wrong with the card, so say how to pay instead.
            $draft = preg_match('/requires_action|authenticat/i', $why)
                ? ['advice' => 'Your bank asked for this payment to be approved by you, which auto-pay cannot do. Open your billing page and pay the invoice there - it only takes a moment.']
                : null;
            $agency = (string) (DB::table('agencies')->where('id', $aid)->value('name') ?: 'your childcare provider');
            $am = \App\Services\AgencyMailer::forAgency($aid);
            foreach ($people as $g) {
                $to = (string) $g['email'];
                if ($to === '' || InvoiceReminders::bounced($to)) continue;
                if (DB::table('invoice_reminder_log')->where('invoice_kind', 'native')->where('invoice_id', $inv->id)
                    ->where('recipient', $to)->where('reason', 'payfailed')->where('sent_on', $today)->exists()) continue;
                $mail = TemplatedEmails::paymentFailed($aid, ['name' => (string) ($g['first_name'] ?: 'there'),
                    'amount' => '$' . number_format((float) ($g['pct'] !== null ? $g['balance'] : $c->balance_due), 2), 'how' => $how,
                    'invoice_number' => (string) $c->invoice_number, 'agency_name' => $agency], $draft);
                $am->html($mail['html'], function ($m) use ($to, $g, $mail, $c) {
                    MailScope::billing($m);
                    $m->to($to, $g['name'] ?: null)->subject($mail['subject'] . ' — invoice ' . $c->invoice_number);
                });
                InvoiceReminders::log($aid, 'native', (int) $inv->id, $to, $g['guardian_id'], 'payfailed', 0, $today, [], null);
            }
        } catch (Throwable $e) {
            Log::warning('payment failed email failed', ['invoice' => $c->id ?? null, 'msg' => $e->getMessage()]);
        }
    }

    /**
     * Money given back on a payment. $status is the refund's: 'succeeded' / 'pending' (on its way to the card) or
     * 'manual' (approved; the centre pays it by other means). $reason is shown to the family as written, or nothing.
     */
    /* refund1202 (2026-12-02, Anthony: "the refund receipt should mimic the sale receipt and also cross reference the
       initial invoice that is being refunded with a copy of that original invoice in the email"). Attached: the REFUND
       RECEIPT (PaymentReceipt::refundPdf - the sale receipt's till roll, headed REFUND, naming the invoice and original
       receipt) and a copy of the ORIGINAL INVOICE (the payer's own split copy when it was a share). The header is the
       billing header (invoice_hero): KiddieTrac's artwork, or a white-label agency's own colours.
       $testTo sends ONE copy to that address only ("[TEST]", no family, no copies); $brand ('kt'|'agency') previews a look. */
    public static function refunded(int|object $paymentId, float $amount, ?string $reason, string $status, ?string $testTo = null, ?string $brand = null, ?int $refundId = null, array $opts = []): array
    {
        $sent = [];
        try {
            $p = is_object($paymentId) ? $paymentId : DB::table('payments')->where('id', $paymentId)->first();   // prc1201
            $f = $p ? PaymentReceipt::facts($paymentId) : null;
            if (! $p || ! $f || $amount < 0.01) return $sent;
            $aid = (int) $f['agency_id'];
            if ($testTo === null && ! Suppression::agencyNotificationsEnabled($aid)) return $sent;
            $native = (bool) $p->invoice_id;
            $inv = $native ? DB::table('invoices')->where('id', $p->invoice_id)->first()
                : DB::table('external_invoices')->where('id', $p->external_invoice_id)->first();
            if (! $inv) return $sent;
            $people = self::refundFamily($p, $inv, $native);
            if ($testTo !== null) $people = [['email' => $testTo, 'first_name' => ($people[0]['first_name'] ?? 'there'), 'name' => null, 'guardian_id' => 0]];
            /* EMAIL RECEIPT AGAIN (2026-12-02, Refunds ⋮ "Email receipt again"): $opts resend + parent (the family, only when
               chosen) + extra (other addresses typed in, each its own email) + note (shown above the details). The agency's
               copies went with the first email, so they are not sent again. */
            $resend = ! empty($opts['resend']) && $testTo === null;
            if ($resend) {
                if (empty($opts['parent'])) $people = [];
                $have = array_map(fn ($g) => strtolower((string) $g['email']), $people);
                foreach ((array) ($opts['extra'] ?? []) as $x) {
                    $x = strtolower(trim((string) $x));
                    if ($x === '' || in_array($x, $have, true)) continue;
                    $people[] = ['email' => $x, 'first_name' => null, 'name' => null, 'guardian_id' => 0];
                    $have[] = $x;
                }
            }
            $note = $resend ? trim((string) ($opts['note'] ?? '')) : '';
            if (! $people) return $sent;
            $money = InvoiceMail::money($amount);
            $number = (string) ($f['number'] ?? '');
            $back = in_array($status, ['succeeded', 'pending'], true);
            // The refund's own number and date: its payment_refunds row (a partner refund has none - the receipt's).
            // $refundId: this refund exactly (an edited one is re-sent as "Updated").
            $rr = $refundId ? DB::table('payment_refunds')->where('id', $refundId)->first() : (is_object($paymentId) ? null : DB::table('payment_refunds')->where('payment_id', (int) $p->id)
                ->whereBetween('amount', [$amount - 0.005, $amount + 0.005])->orderByDesc('id')->first());
            $rno = $rr ? 'RF-' . str_pad((string) $rr->id, 6, '0', STR_PAD_LEFT) : 'RF-' . preg_replace('/^R-?/', '', (string) $f['receipt_no']);
            $reopen = ! $rr || (int) ($rr->reopens_balance ?? 1) === 1;   // taken off the invoice, or the invoice stays as billed
            $rwhen = \Illuminate\Support\Carbon::parse($rr->refunded_at ?? $rr->created_at ?? now())->tz(AgencyTime::tz($aid))->format('j F Y');
            $attach = [];
            $rp = PaymentReceipt::refundPdf($paymentId, ['amount' => $amount, 'no' => $rno, 'when' => $rwhen, 'reason' => $reason, 'back' => $back, 'taken_off' => ! $reopen, 'via' => RefundVia::label($rr->refund_method ?? null)]);
            if ($rp) $attach[] = ['data' => $rp, 'name' => 'Refund receipt ' . $rno . '.pdf'];
            $gid = ($native && $p->payer_guardian_id && BillingSplit::shareFor($inv, (int) $p->payer_guardian_id)) ? (int) $p->payer_guardian_id : null;
            $ip = self::invoicePdf($inv, $native ? 'native' : 'external', $gid);
            // The invoice as it now stands: it carries this refund (InvoiceRefunds, 2026-12-02).
            if ($ip) $attach[] = ['data' => $ip, 'name' => 'Invoice ' . self::fileSafe($number !== '' ? $number : 'invoice') . ' - updated with refund.pdf'];
            $method = trim((string) ($f['method'] ?? '')) ?: 'card';
            if (strcasecmp($method, 'card') === 0) $method = 'card';   // "to your card", but "to your Apple Pay"
            $lead = $back
                ? 'We have refunded <strong>' . e($money) . '</strong> to your ' . e($method)
                    . '. Banks usually take 5 to 10 business days to show it on your statement.'
                : 'A refund of <strong>' . e($money) . '</strong> has been approved. <strong>' . e($f['agency']) . '</strong> will '
                    . (RefundVia::words($rr->refund_method ?? null) ? 'send it to you ' . e(RefundVia::words($rr->refund_method)) . '.' : 'arrange the payment with you.');
            $rows = [['Refund', e($money) . ' &middot; ' . e($rwhen)], ['Refund receipt', e($rno)]];
            if (! $back && RefundVia::label($rr->refund_method ?? null)) $rows[] = ['Paid back by', e(RefundVia::label($rr->refund_method))];
            if ($number !== '') $rows[] = ['Invoice refunded', '<strong>' . e($number) . '</strong>' . ($ip ? ' &middot; updated copy attached' : '')];
            $rows[] = ['Original payment', e((string) $f['amount']) . ' &middot; ' . e((string) $f['when']) . ' &middot; ' . e((string) $f['method'])];
            $rows[] = ['Original receipt', e((string) $f['receipt_no'])];
            if (! $reopen) $rows[] = ['Your invoice', e($money) . ' taken off it &middot; nothing more to pay for this refund'];
            $why = trim((string) $reason);
            $am = \App\Services\AgencyMailer::forAgency($aid);
            /* The agency's copy (2026-12-02): admins + the centre's directors (Billing setup > Who gets a copy), plus the
               receipt-copy addresses. A test sends to the one address only. */
            $copies = ($testTo !== null || $resend) ? [] : InvoiceReminders::refundCopies($aid, ! empty($inv->centre_id) ? (int) $inv->centre_id : null,
                (int) ($p->family_id ?? 0) ?: null, array_map(fn ($g) => (string) $g['email'], $people));
            foreach ($people as $g) {
                $to = (string) $g['email'];
                if ($to === '' || ($testTo === null && InvoiceReminders::bounced($to))) continue;
                $body = '<p style="margin:0 0 8px;">Hi ' . e((string) ($g['first_name'] ?: 'there')) . ',</p>'
                    . '<p style="margin:0;">' . $lead . '</p>'
                    . ($why !== '' ? '<p style="margin:12px 0 0;"><strong>Reason:</strong> ' . e($why) . '</p>' : '')
                    . ($note !== '' ? '<p style="margin:12px 0 0;"><strong>Note from ' . e($f['agency']) . ':</strong> ' . nl2br(e($note)) . '</p>' : '')
                    . InvoiceMail::details($rows)
                    . ($attach ? '<p style="margin:0 0 12px;">' . ($rp ? 'Your refund receipt is attached' . ($ip ? ', along with a copy of invoice <strong>' . e($number) . '</strong> it refunds' : '') : 'A copy of invoice <strong>' . e($number) . '</strong> is attached')
                        . '. Keep them for your records.</p>' : '')
                    . '<p class="kt-muted" style="font-size:13px;color:#64748B;margin:0;">Questions about this refund? Reply to this email or contact '
                    . e($f['agency']) . '.</p>';
                $html = \App\Services\EmailTemplate::wrap($aid, $body, [
                    'eyebrow' => 'REFUND',
                    'title' => $back ? 'Your refund is on its way' : 'Your refund has been approved',
                    'subtitle' => $f['agency'],
                    'preheader' => ($back ? $money . ' is on its way back to you' : 'A refund of ' . $money . ' has been approved') . ' from ' . $f['agency'] . '.',
                    'invoice_hero' => InvoiceMail::hero('refund', $number, $money, $back ? 'back to your ' . $method : 'approved',
                        ! empty($inv->centre_id) ? (int) $inv->centre_id : null),
                ] + ($brand !== null ? ['force_brand' => $brand] : []));
                $subject = ($testTo !== null ? '[TEST] ' : '') . ($resend ? 'Copy: ' : ($refundId ? 'Updated: ' : '')) . ($back ? 'Refund of ' . $money : 'Refund approved: ' . $money) . ($number !== '' ? ' — invoice ' . $number : '');
                $bcc = $copies;
                $copies = [];
                $send = function ($m) use ($to, $g, $subject, $bcc, $attach, $testTo) {
                    if ($testTo !== null) MailScope::platform($m); else MailScope::billing($m);
                    $m->to($to, $g['name'] ?: null)->subject($subject);
                    foreach ($bcc as $c) $m->bcc($c);
                    foreach ($attach as $a) $m->attachData($a['data'], $a['name'], ['mime' => 'application/pdf']);
                };
                if ($testTo !== null) \Illuminate\Support\Facades\Mail::html($html, $send); else $am->html($html, $send);
                $sent[] = ['to' => $to, 'subject' => $subject, 'attachments' => array_map(fn ($a) => [$a['name'], strlen($a['data'])], $attach)];
            }
        } catch (Throwable $e) {
            Log::warning('refund email failed', ['payment' => $paymentId, 'msg' => $e->getMessage()]);
        }
        return $sent;
    }

    /**
     * Who a refund email goes to: the invoice's guardians, narrowed to the one who paid when that is known. One rule for
     * the refund email and the "Email receipt again" popup (which lists them). $inv/$native: already loaded, or looked up.
     * @return list<array{email:string,first_name:?string,name:?string,guardian_id:int}>
     */
    public static function refundFamily(object $p, ?object $inv = null, ?bool $native = null): array
    {
        $native ??= (bool) $p->invoice_id;
        $inv ??= $native ? DB::table('invoices')->where('id', $p->invoice_id)->first()
            : DB::table('external_invoices')->where('id', $p->external_invoice_id)->first();
        if (! $inv) return [];
        $people = InvoiceReminders::guardians($inv, $native ? 'native' : 'external');
        if ($p->payer_guardian_id) {
            $named = array_values(array_filter($people, fn ($g) => (int) $g['guardian_id'] === (int) $p->payer_guardian_id));
            if ($named) $people = $named;
        }
        return $people;
    }

    /**
     * The refund receipt for one payment_refunds row (History tab, 2026-12-02): the same document the refund email
     * attaches. @return array{pdf:string,name:string}|null
     */
    public static function refundReceipt(int $refundId): ?array
    {
        $rr = DB::table('payment_refunds')->where('id', $refundId)->first();
        if (! $rr) return null;
        $f = PaymentReceipt::facts((int) $rr->payment_id);
        if (! $f) return null;
        $rno = 'RF-' . str_pad((string) $rr->id, 6, '0', STR_PAD_LEFT);
        $when = \Illuminate\Support\Carbon::parse($rr->refunded_at ?? $rr->created_at)->tz(AgencyTime::tz((int) $f['agency_id']))->format('j F Y');
        $reason = trim(RefundVia::reasonLabel($rr->reason) . (trim((string) $rr->notes) !== '' ? ' — ' . trim((string) $rr->notes) : ''), ' —');
        $pdf = PaymentReceipt::refundPdf((int) $rr->payment_id, ['amount' => (float) $rr->amount, 'no' => $rno, 'when' => $when,
            'reason' => $reason !== '' ? $reason : null, 'back' => in_array((string) $rr->status, ['succeeded', 'pending'], true),
            'taken_off' => ! (int) ($rr->reopens_balance ?? 1), 'via' => RefundVia::label($rr->refund_method)]);
        return $pdf ? ['pdf' => $pdf, 'name' => 'Refund receipt ' . $rno . '.pdf'] : null;
    }

    /**
     * Build (and, unless $dryTo === '', send) the email for one payment. $testTo sends to that one address instead of
     * the family, with "[TEST]" in the subject, and is not recorded as the payer's email.
     *
     * @return list<array{to:string,subject:string,attachments:array}>
     */
    public static function send(int|object $paymentId, ?string $testTo, bool $buildOnly = false): array
    {
        /* prc1201: or a partner payment with no row here (PartnerReceipts) - sent once by its claim in
           external_payment_receipts, so payment_paid_mails (keyed by a row id) is neither read nor written. */
        $virtual = is_object($paymentId);
        $p = $virtual ? $paymentId : DB::table('payments')->where('id', $paymentId)->first();
        if (! $p || (string) $p->status !== 'succeeded' || (float) $p->amount <= 0.004) return [];
        $f = PaymentReceipt::facts($paymentId);
        if (! $f) return [];
        $agencyId = (int) $f['agency_id'];
        if ($testTo === null && ! Suppression::agencyNotificationsEnabled($agencyId)) return [];

        $native = (bool) $p->invoice_id;
        $inv = $native ? DB::table('invoices')->where('id', $p->invoice_id)->first()
            : DB::table('external_invoices')->where('id', $p->external_invoice_id)->first();
        if (! $inv) return [];
        $kind = $native ? 'native' : 'external';

        // Who: the payer named on the payment, else the family's billing guardians.
        $people = InvoiceReminders::guardians($inv, $kind);
        if ($p->payer_guardian_id) {
            $named = array_values(array_filter($people, fn ($g) => (int) $g['guardian_id'] === (int) $p->payer_guardian_id));
            if ($named) $people = $named;
        }
        if ($testTo !== null) {
            $people = $people ? [$people[0]] : [['guardian_id' => null, 'first_name' => 'Jordan', 'name' => 'Jordan', 'email' => $testTo, 'balance' => (float) ($inv->balance_due ?? 0), 'pct' => null]];
        }
        if (! $people) return [];

        $number = (string) ($f['number'] ?? '');
        $receiptPdf = PaymentReceipt::pdf($paymentId);
        /* SEVERAL INVOICES, ONE RECEIPT (rcg1201): ExternalPaymentSync::receiptGroup / PartnerReceipts hand a payment
           with `lines` - each invoice it paid, the amount on it and what is still owing - and any credit on account. */
        $lines = isset($p->lines) && is_array($p->lines) ? array_values($p->lines) : null;
        $credit = round((float) ($p->credit ?? 0), 2);
        /* THE AGENCY'S COPY (rcg1201, Anthony: receipts "bcc info@ilearnhcc.com"). Billing setup > Who gets a copy >
           "Send a copy of every payment receipt to": a hidden copy of the first email of each receipt. */
        $copies = $testTo === null ? InvoiceReminders::receiptCopies($agencyId, array_map(fn ($g) => (string) $g['email'], $people)) : [];
        $out = [];
        foreach ($people as $g) {
            $to = $testTo ?? (string) $g['email'];
            if ($to === '' || ! filter_var($to, FILTER_VALIDATE_EMAIL)) continue;
            if ($testTo === null) {
                if (InvoiceReminders::bounced($to)) continue;
                if (! $virtual && DB::table('payment_paid_mails')->where('payment_id', $paymentId)->where('email', $to)->exists()) continue;
            }
            $share = $lines === null && $native && $g['pct'] !== null && (float) $g['pct'] < 99.99;
            $balance = $lines !== null ? round(array_sum(array_column($lines, 'balance')), 2) : (float) ($g['balance'] ?? ($inv->balance_due ?? 0));
            $settled = $lines !== null ? ($lines && $balance <= 0.004)
                : ($share ? $balance <= 0.004 : ($native ? InvoiceDocument::isSettled((int) $inv->id)
                : ((float) ($inv->balance_due ?? 1) <= 0.004 && (float) ($inv->amount_paid ?? 0) > 0.004)));

            $attach = [];
            if ($receiptPdf) $attach[] = ['data' => $receiptPdf, 'name' => 'Receipt ' . $f['receipt_no'] . '.pdf'];
            $paidOn = $p->paid_at ? substr((string) $p->paid_at, 0, 10) : null;
            if ($lines !== null) {
                // Each invoice this payment finished, marked PAID; a part-paid one is not attached (it is not paid).
                foreach ($lines as $ln) {
                    if ((float) $ln['balance'] > 0.004) continue;
                    $li = DB::table($ln['kind'] === 'native' ? 'invoices' : 'external_invoices')->where('id', (int) $ln['invoice_id'])->first();
                    $pdf = $li ? self::paidInvoicePdf($li, $ln['kind'], null, $paidOn) : null;
                    if ($pdf) $attach[] = ['data' => $pdf, 'name' => 'Invoice ' . self::fileSafe((string) $ln['number']) . ' - PAID.pdf'];
                }
            } elseif ($settled) {
                $pdf = self::paidInvoicePdf($inv, $kind, $share ? (int) $g['guardian_id'] : null, $paidOn);
                if ($pdf) $attach[] = ['data' => $pdf, 'name' => 'Invoice ' . self::fileSafe($number) . ' - PAID.pdf'];
            }

            $note = ($receiptPdf ? 'Your receipt is attached as a PDF' : 'Your receipt is in the app under Billing')
                . ($lines !== null
                    ? (count($attach) > 2 ? ', along with each invoice it paid in full, marked <strong>PAID</strong>.'
                        : (count($attach) === 2 ? ', along with the invoice it paid in full, marked <strong>PAID</strong>.' : '.'))
                    : ($settled ? ($attach && count($attach) > 1 ? ', along with your invoice marked <strong>PAID</strong>.' : '. Your invoice is now paid in full.') : '.'))
                . ' Keep them for your records.';
            $mail = TemplatedEmails::paymentReceipt($agencyId, [
                'name' => (string) ($g['first_name'] ?: 'there'),
                'amount' => $f['amount'],
                'how' => $f['method'],
                'payment_method' => $f['method'],
                'date' => $f['when'],
                'reference' => $f['receipt_no'] . ($f['reference'] !== '' ? ' · ' . $f['reference'] : ''),
                'invoice_number' => $number,
                'balance_now' => $settled ? 0.0 : $balance,
                'balance_text' => '$' . number_format($balance, 2) . ($share ? ' (your share)' : ''),
                'agency_name' => $f['agency'],
                'centre_id' => $inv->centre_id ?? null,
                'attach_note' => $note,
                'paid_in_full' => $settled,
                'lines' => $lines,
                'credit' => $credit,
                'hero_number' => $lines !== null && count($lines) > 1 ? $lines[0]['number'] . ' + ' . (count($lines) - 1) . ' more' : null,
            ]);
            $subject = ($testTo !== null ? '[TEST] ' : '') . ($settled
                ? 'Paid in full — receipt for ' . ($lines !== null && count($lines) > 1 ? 'invoices ' : 'invoice ') . $number
                : $mail['subject']);

            $bcc = $copies;
            $copies = [];   // the office's copy rides on the first email only
            if ($buildOnly) { $out[] = ['to' => $to, 'subject' => $subject, 'html' => $mail['html'], 'attach' => $attach, 'bcc' => $bcc]; continue; }
            $send = function ($m) use ($to, $g, $subject, $attach, $testTo, $bcc) {
                if ($testTo !== null) MailScope::platform($m); else MailScope::billing($m);
                $m->to($to, $testTo !== null ? null : ($g['name'] ?: null))->subject($subject);
                foreach ($bcc as $c) $m->bcc($c);
                foreach ($attach as $a) $m->attachData($a['data'], $a['name'], ['mime' => 'application/pdf']);
            };
            if ($testTo !== null) {
                Mail::html($mail['html'], $send);
            } else {
                \App\Services\AgencyMailer::forAgency($agencyId)->html($mail['html'], $send);
                if (! $virtual) DB::table('payment_paid_mails')->insertOrIgnore(['payment_id' => $paymentId, 'email' => $to,
                    'settled' => $settled ? 1 : 0, 'attachments' => count($attach), 'created_at' => now()]);
            }
            $out[] = ['to' => $to, 'subject' => $subject, 'attachments' => array_map(fn ($a) => [$a['name'], strlen($a['data'])], $attach)];
        }
        return $out;
    }

    /** The invoice PDF stamped PAID: the guardian's own copy for a split share, the agency's document otherwise. */
    public static function paidInvoicePdf(object $inv, string $kind, ?int $guardianId, ?string $paidOn): ?string
    {
        try {
            if ($kind === 'external') return \App\Http\Controllers\Api\InvoiceController::externalPdfFor($inv, true, $paidOn);
            if ($guardianId) {
                $html = SplitInvoiceCopy::html((int) $inv->id, $guardianId);
                if (! $html) return null;
                return self::render(InvoiceDocument::paidStamp($html, $paidOn));
            }
            return InvoiceDocument::pdf((int) $inv->id);      // stamps PAID itself once settled
        } catch (Throwable $e) {
            report($e);
            return null;
        }
    }

    /** The invoice PDF for an unpaid invoice email (reminders): the guardian's copy when split, else the document. */
    public static function invoicePdf(object $inv, string $kind, ?int $guardianId): ?string
    {
        try {
            if ($kind === 'external') return \App\Http\Controllers\Api\InvoiceController::externalPdfFor($inv, false, null);
            if ($guardianId) return SplitInvoiceCopy::pdf((int) $inv->id, $guardianId);
            return InvoiceDocument::pdf((int) $inv->id);
        } catch (Throwable $e) {
            report($e);
            return null;
        }
    }

    public static function fileSafe(string $s): string
    {
        return trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $s), '-') ?: 'invoice';
    }

    private static function render(string $html): ?string
    {
        $dompdf = new KtDompdf(['isRemoteEnabled' => true]);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('letter', 'portrait');
        $dompdf->render();
        $out = $dompdf->output();
        return (is_string($out) && str_starts_with($out, '%PDF')) ? $out : null;
    }
}
