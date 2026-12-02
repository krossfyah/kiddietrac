<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * REFUNDS IN THE STATS AND SUMMARIES (2026-12-02, Anthony: "make sure the agency stats show the refunds as well and
 * any daily summary for admins/directors including parent").
 *
 * One reader for the agency dashboard's Revenue card, its activity feed, the admin/director daily digest and the
 * parent daily summary, so the figures always agree with Refunds > History.
 *
 * A refund belongs to the centre of the family it was paid back to (payments.family_id -> families.centre_id).
 * Counted: succeeded, pending (on its way) and manual (approved, the centre pays it). Failed refunds never count.
 * Times are UTC instants (payment_refunds stores UTC); callers pass agency-day boundaries from AgencyTime.
 */
final class RefundStats
{
    public const COUNTED = ['succeeded', 'pending', 'manual'];

    /**
     * Refunds for families at these centres, refunded in [$fromUtc, $toUtc).
     *
     * @param  int[]  $centreIds
     * @return list<array{id:int,number:string,amount:float,family_id:int,family:string,invoice:string,via:string,
     *                    by:string,at:string,payer_guardian_id:?int,split:bool,taken_off:bool}>
     */
    public static function between(array $centreIds, $fromUtc, $toUtc, int $limit = 200): array
    {
        if (! $centreIds) return [];
        $rows = DB::table('payment_refunds as r')
            ->join('payments as p', 'p.id', '=', 'r.payment_id')
            ->join('families as f', 'f.id', '=', 'p.family_id')
            ->leftJoin('invoices as i', 'i.id', '=', 'p.invoice_id')
            ->leftJoin('external_invoices as x', 'x.id', '=', 'p.external_invoice_id')
            ->whereIn('f.centre_id', array_map('intval', $centreIds))
            ->whereIn('r.status', self::COUNTED)
            ->whereRaw('COALESCE(r.refunded_at, r.created_at) >= ?', [(string) $fromUtc])
            ->whereRaw('COALESCE(r.refunded_at, r.created_at) < ?', [(string) $toUtc])
            ->orderByRaw('COALESCE(r.refunded_at, r.created_at) desc')
            ->limit($limit)
            ->get(['r.id', 'r.amount', 'r.refund_method', 'r.approver_signed_name', 'r.reopens_balance',
                DB::raw('COALESCE(r.refunded_at, r.created_at) as at'), 'p.family_id', 'p.payer_guardian_id', 'p.invoice_id',
                'f.family_name', 'i.invoice_number', 'x.number as ext_number']);

        $out = [];
        foreach ($rows as $r) {
            // A split share's refund is that payer's own business: the family-wide parent email leaves it out.
            $split = false;
            if ($r->payer_guardian_id && $r->invoice_id) {
                try {
                    $inv = DB::table('invoices')->where('id', $r->invoice_id)->first();
                    $split = $inv && BillingSplit::shareFor($inv, (int) $r->payer_guardian_id) !== null;
                } catch (\Throwable $e) {
                    $split = true;   // cannot tell: keep it private
                }
            }
            $out[] = [
                'id' => (int) $r->id,
                'number' => 'RF-' . str_pad((string) $r->id, 6, '0', STR_PAD_LEFT),
                'amount' => round((float) $r->amount, 2),
                'family_id' => (int) $r->family_id,
                'family' => trim((string) $r->family_name),
                'invoice' => (string) ($r->invoice_number ?: $r->ext_number ?: ''),
                'via' => RefundVia::describe($r->refund_method),
                // Staff first names only in anything emailed (no-staff-last-names rule).
                'by' => trim((string) strtok(trim((string) $r->approver_signed_name), ' ')),
                'at' => (string) $r->at,
                'payer_guardian_id' => $r->payer_guardian_id ? (int) $r->payer_guardian_id : null,
                'split' => $split,
                'taken_off' => ! (int) ($r->reopens_balance ?? 1),
            ];
        }
        return $out;
    }

    /** @param int[] $centreIds  @return array{total:float,count:int} */
    public static function totals(array $centreIds, $fromUtc, $toUtc): array
    {
        if (! $centreIds) return ['total' => 0.0, 'count' => 0];
        $q = DB::table('payment_refunds as r')
            ->join('payments as p', 'p.id', '=', 'r.payment_id')
            ->join('families as f', 'f.id', '=', 'p.family_id')
            ->whereIn('f.centre_id', array_map('intval', $centreIds))
            ->whereIn('r.status', self::COUNTED)
            ->whereRaw('COALESCE(r.refunded_at, r.created_at) >= ?', [(string) $fromUtc])
            ->whereRaw('COALESCE(r.refunded_at, r.created_at) < ?', [(string) $toUtc]);
        return ['total' => round((float) (clone $q)->sum('r.amount'), 2), 'count' => (int) (clone $q)->count()];
    }

    /** "the Francis-David Family" / "the Smith family" / "a family". */
    public static function familyWords(string $name): string
    {
        $name = trim($name);
        return $name === '' ? 'a family' : 'the ' . $name . (stripos($name, 'family') === false ? ' family' : '');
    }
}
