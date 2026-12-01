<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * RECEIPTS FOR MONEY A PARTNER RECORDED ON ITS OWN INVOICE (2026-12-01).
 *
 * Anthony: "make sure that the paid invoices all leave from kiddietrac and stop the invoices reminders/send from
 * ilearn". iLearn no longer emails parents (its App\Support\ParentBillingMail). A payment it records against one of
 * ITS invoices (mirrored here as an external invoice) used to get iLearn's receipt; a payment naming one of OUR
 * invoices already got ours (ExternalPaymentSync::receipt). Now both come from here, in the same template.
 *
 * These payments are not rows in `payments` - the external invoice carries them as the partner sent them, and a
 * second copy in `payments` would count the money twice in every report that adds both. So the receipt is built from
 * the partner's own figures (a "virtual" payment PaymentReceipt/PaidMail accept) and nothing is written but the claim.
 *
 * ONCE PER PARTNER PAYMENT, EVER: external_payment_receipts (source, "payment-<partner id>") is claimed first - the
 * same key the mirrored path uses, so a payment receipted here and later linked to one of our invoices is not
 * receipted again. Payments that existed before this shipped were claimed as 'backfill' by the migration. A refund
 * is announced once per refunded total ("refund-<id>-<cents>"). Payments older than RECENT_DAYS are never receipted
 * (a backstop against a re-push of history, e.g. the nightly full sync).
 */
final class PartnerReceipts
{
    public const RECENT_DAYS = 14;

    /**
     * @param  list<array<string,mixed>>  $payments  the push's payments
     * @param  list<array<string,mixed>>  $prev      the same invoice's payments as stored before this push
     * @param  list<string>               $appliedIds partner payment ids this push mirrored onto our own invoices
     * @return list<array{payment:string, sent:bool, why:string}>
     */
    public static function forPush(string $source, int $externalInvoiceId, array $payments, array $prev, array $appliedIds, string $label, bool $autoCreated = false): array
    {
        $out = [];
        $inv = DB::table('external_invoices')->where('id', $externalInvoiceId)->first();
        if (! $inv || ! $inv->family_id || in_array(strtolower((string) $inv->status), ['void', 'cancelled', 'draft'], true)) {
            return $out;   // a voided receipt shell: every cent went onto our invoices, which receipted it
        }
        $prevById = [];
        foreach ($prev as $q) {
            if (isset($q['id'])) $prevById[(string) $q['id']] = $q;
        }
        $cut = now()->subDays(self::RECENT_DAYS)->toDateString();
        foreach ($payments as $p) {
            $pid = trim((string) ($p['id'] ?? ''));
            $amount = round((float) ($p['amount'] ?? 0), 2);
            $date = ! empty($p['date']) ? substr((string) $p['date'], 0, 10) : null;
            if ($pid === '' || $amount <= 0.004 || in_array($pid, $appliedIds, true)) continue;
            if (! $date || $date < $cut) { $out[] = ['payment' => $pid, 'sent' => false, 'why' => 'older than ' . self::RECENT_DAYS . ' days']; continue; }

            /* NOT YET (rcg1201, 2026-12-01). A payment on a receipt shell that names OUR invoices is receipted by
               ExternalPaymentSync once it is applied to them. Not applied (yet) - the amounts did not fit, a number was
               mistyped - it is held for a person (PartnerPaymentHold), and no receipt goes out against the shell: Lina got
               "Paid in full — invoice iL-INV-1779383993996", a number that means nothing to her. Not claimed, so the
               receipt follows when it is applied, or here if staff say it is not for one of our invoices. */
            if ($autoCreated && ! empty($p['applies_to']) && empty($p['not_for_invoice'])) {
                $out[] = ['payment' => $pid, 'sent' => false, 'why' => 'held: names ' . implode(', ', (array) $p['applies_to']) . ', not applied yet'];
                continue;
            }

            $virtual = self::virtual($inv, $p, $label);
            /* ONE PAYMENT, SEVERAL OF THE PARTNER'S INVOICES (rcg1201). Each push carries only its own invoice's share;
               paid_total is the whole payment. Until every share has arrived nothing is sent (and nothing claimed) - the
               push that completes it sends one receipt listing each invoice and what is still owing on it. */
            $whole = round((float) ($p['paid_total'] ?? 0), 2);
            $parts = [];
            if ($whole > $amount + 0.01) {
                $parts = self::sharesOf($source, (int) $inv->agency_id, (int) $inv->family_id, $pid);
                if (round(array_sum(array_column($parts, 'applied')), 2) + 0.01 < $whole) {
                    $out[] = ['payment' => $pid, 'sent' => false, 'why' => 'waiting for the rest of the $' . number_format($whole, 2) . ' payment'];
                    continue;
                }
                $virtual->amount = round(array_sum(array_column($parts, 'applied')), 2);
                $virtual->lines = array_map(fn ($x) => array_diff_key($x, ['row' => 1]), $parts);
            }
            if (self::claim($source, 'payment-' . $pid)) {
                try {
                    $sent = PaidMail::send($virtual, null);
                    $done = $parts ? array_column($parts, 'row') : [DB::table('external_invoices')->where('id', $externalInvoiceId)->first()];
                    foreach ($done as $inv2) {
                        if ($inv2 && strtolower((string) $inv2->status) === 'paid') {
                            PaidMail::paidInFullNotice((object) ['family_id' => $inv2->family_id, 'invoice_number' => $inv2->number,
                                'total' => $inv2->total], (int) $inv2->id, null);
                        }
                    }
                    $out[] = ['payment' => $pid, 'sent' => (bool) $sent, 'why' => $sent ? 'receipt sent' : 'nobody to send to'];
                } catch (Throwable $e) {
                    Log::warning('partner receipt failed', ['payment' => $pid, 'error' => $e->getMessage()]);
                    $out[] = ['payment' => $pid, 'sent' => false, 'why' => 'failed'];
                }
            }

            // A refund recorded upstream since the last push: once per refunded total.
            $ref = round((float) ($p['refunded'] ?? 0), 2);
            $was = round((float) ($prevById[$pid]['refunded'] ?? 0), 2);
            if ($ref - $was > 0.004 && self::claim($source, 'refund-' . $pid . '-' . (int) round($ref * 100))) {
                PaidMail::refunded($virtual, round($ref - $was, 2), null, 'succeeded');
                $out[] = ['payment' => $pid, 'sent' => true, 'why' => 'refund notice'];
            }
        }

        return $out;
    }

    /**
     * Every share of one partner payment across this family's partner invoices, as stored by the pushes so far.
     *
     * @return list<array{kind:string,invoice_id:int,number:string,applied:float,balance:float,row:object}>
     */
    public static function sharesOf(string $source, int $agencyId, int $familyId, string $pid): array
    {
        $out = [];
        $rows = DB::table('external_invoices')->where('agency_id', $agencyId)->where('family_id', $familyId)
            ->where('external_source', $source)->whereNotIn('status', ['void', 'cancelled', 'draft'])
            ->where('payments', 'like', '%"id":"' . str_replace(['%', '_'], ['\\%', '\\_'], $pid) . '"%')
            ->orderBy('due_at')->orderBy('id')->get();
        foreach ($rows as $r) {
            $share = 0.0;
            foreach ((array) (json_decode((string) $r->payments, true) ?: []) as $q) {
                if (is_array($q) && (string) ($q['id'] ?? '') === $pid) $share += (float) ($q['amount'] ?? 0);
            }
            if ($share <= 0.004) continue;
            $out[] = ['kind' => 'external', 'invoice_id' => (int) $r->id, 'number' => (string) $r->number,
                'applied' => round($share, 2),
                'balance' => strtolower((string) $r->status) === 'paid' ? 0.0 : round((float) $r->balance_due, 2), 'row' => $r];
        }

        return $out;
    }

    /** The partner payment in the shape PaymentReceipt::facts / PaidMail read (no row exists, nothing is written). */
    public static function virtual(object $inv, array $p, string $label): object
    {
        $pid = (string) ($p['id'] ?? '');
        $ref = trim((string) ($p['reference'] ?? ''));

        return (object) [
            'id' => 0,
            'virtual' => true,
            'receipt_no' => 'R-' . strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $label) ?: 'P', 0, 2)) . '-' . substr($pid, -8),
            'invoice_id' => null,
            'external_invoice_id' => (int) $inv->id,
            'family_id' => (int) $inv->family_id,
            'amount' => round((float) ($p['amount'] ?? 0), 2),
            'method' => ExternalPaymentSync::method((string) ($p['method'] ?? '')),
            'status' => 'succeeded',
            'reference_number' => $ref !== '' ? mb_substr($ref, 0, 120) : null,
            'paid_at' => ! empty($p['date']) ? substr((string) $p['date'], 0, 10) . ' 12:00:00' : now(),
            'created_at' => now(),
            'payer_guardian_id' => null,
        ];
    }

    private static function claim(string $source, string $key): bool
    {
        try {
            return DB::table('external_payment_receipts')->insertOrIgnore([
                'external_source' => $source, 'external_id' => $key, 'payment_id' => null,
                'outcome' => 'sent', 'created_at' => now(),
            ]) > 0;
        } catch (Throwable $e) {
            return false;   // fail closed: no claim, no email
        }
    }
}
