<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * CREDIT ON ACCOUNT: THE PART OF A PAYMENT NO OPEN INVOICE COULD TAKE (2026-12-01).
 *
 * Lina Marcotullio paid $64.00 by e-Transfer for two $31.20 invoices. Anthony: apply it to the two, and the $1.60
 * left is "a credit" for the next one. ExternalPaymentSync now fills the invoices staff picked (due order), then the
 * family's other open invoices (due order, the last one part-paid), and whatever is still left is held here.
 *
 * A credit is never a second concept of money: it is the unplaced remainder of ONE partner payment, keyed exactly
 * like that payment's mirror rows (external_source, external_id = payment-{id}, external_ref = the partner invoice).
 * When the family next has an open invoice, place() writes a payment row with those same keys - the row apply()
 * itself would write on the next push - so a re-push recomputes the same answer and never counts the money twice.
 *
 * Placed: right after a push, before every autopay run and every reminder run (so nobody is charged or chased for
 * money they already sent), and hourly (billing:place-credits). Shown on the family's statement as "Credit on
 * account" until it is used. Sends nothing.
 */
final class FamilyCredits
{
    /** Invoices that can take money: billed, not finished. Paid ones are found by their remaining amount instead. */
    public const NOT_OPEN = ['void', 'draft', 'cancelled', 'refunded'];

    /**
     * The credits one partner invoice's push leaves: [pid => [amount, method, reference, date, notes]]. Rows of that
     * partner invoice not in the list are removed (the payment was unlinked, refunded or fully placed).
     */
    public static function sync(int $agencyId, string $source, int $familyId, string $externalRef, array $byPid): void
    {
        $keep = [];
        foreach ($byPid as $pid => $c) {
            $key = 'payment-' . $pid;
            $keep[] = $key;
            $amt = round((float) $c['amount'], 2);
            $row = DB::table('family_credits')->where('external_source', $source)->where('external_id', $key)
                ->where('external_ref', $externalRef)->first();
            $vals = ['agency_id' => $agencyId, 'family_id' => $familyId, 'amount' => $amt, 'method' => $c['method'],
                'reference_number' => $c['reference'], 'paid_on' => $c['date'], 'notes' => $c['notes'], 'updated_at' => now()];
            if ($row) {
                if (abs((float) $row->amount - $amt) > 0.004 || (int) $row->family_id !== $familyId) {
                    DB::table('family_credits')->where('id', $row->id)->update($vals);
                }
            } elseif ($amt > 0.004) {
                DB::table('family_credits')->insert($vals + ['external_source' => $source, 'external_id' => $key,
                    'external_ref' => $externalRef, 'created_at' => now()]);
                self::audit($agencyId, $familyId, 'credit.on_account', [
                    'external_id' => $key, 'amount' => $amt,
                    'summary' => '$' . number_format($amt, 2) . ' of ' . $c['notes'] . ' kept as credit on account (no open invoice left to take it).',
                ]);
            }
        }
        DB::table('family_credits')->where('external_source', $source)->where('external_ref', $externalRef)
            ->when($keep, fn ($q) => $q->whereNotIn('external_id', $keep))->delete();
        DB::table('family_credits')->where('external_source', $source)->where('external_ref', $externalRef)
            ->where('amount', '<=', 0.004)->delete();
    }

    /** Unused credit for a family. */
    public static function balance(int $familyId): float
    {
        try {
            return round((float) DB::table('family_credits')->where('family_id', $familyId)->sum('amount'), 2);
        } catch (Throwable $e) {
            return 0.0;
        }
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    public static function forFamily(int $familyId)
    {
        try {
            return DB::table('family_credits')->where('family_id', $familyId)->where('amount', '>', 0.004)->orderBy('id')->get();
        } catch (Throwable $e) {
            return collect();
        }
    }

    /** Place every family's credit in one agency (null = all). Returns the number of invoices credited. */
    public static function placeAgency(?int $agencyId = null): int
    {
        try {
            $fams = DB::table('family_credits')->where('amount', '>', 0.004)
                ->when($agencyId, fn ($q) => $q->where('agency_id', $agencyId))->distinct()->pluck('family_id');
        } catch (Throwable $e) {
            return 0;   // table not there yet
        }
        $n = 0;
        foreach ($fams as $f) $n += self::place((int) $f);

        return $n;
    }

    /** Use a family's credit on its open invoices, oldest due first. Returns the number of invoices credited. */
    public static function place(int $familyId): int
    {
        try {
            return DB::transaction(function () use ($familyId) {
                $credits = DB::table('family_credits')->where('family_id', $familyId)->where('amount', '>', 0.004)
                    ->orderBy('id')->lockForUpdate()->get();
                if ($credits->isEmpty()) return 0;
                $open = DB::table('invoices')->where('family_id', $familyId)->whereNotIn('status', array_merge(self::NOT_OPEN, ['paid']))
                    ->whereNotNull('invoice_number')->where('balance_due', '>', 0.004)
                    ->orderBy('due_at')->orderBy('id')->lockForUpdate()->get();
                $left = [];
                foreach ($open as $i) $left[$i->id] = round((float) $i->balance_due, 2);
                $touched = [];
                foreach ($credits as $c) {
                    $have = round((float) $c->amount, 2);
                    foreach ($open as $i) {
                        if ($have <= 0.004) break;
                        $amt = round(min($have, $left[$i->id]), 2);
                        if ($amt <= 0.004) continue;
                        $row = DB::table('payments')->where('external_source', $c->external_source)->where('external_id', $c->external_id)
                            ->where('external_ref', $c->external_ref)->where('invoice_id', $i->id)->first();
                        if ($row) {
                            DB::table('payments')->where('id', $row->id)->update(['amount' => round((float) $row->amount + $amt, 2), 'updated_at' => now()]);
                        } else {
                            DB::table('payments')->insert([
                                'invoice_id' => (int) $i->id, 'family_id' => $familyId, 'amount' => $amt, 'method' => $c->method ?: 'manual',
                                'status' => 'succeeded', 'reference_number' => $c->reference_number,
                                'paid_at' => $c->paid_on ? substr((string) $c->paid_on, 0, 10) . ' 12:00:00' : now(),
                                'notes' => (string) $c->notes, 'external_source' => $c->external_source, 'external_id' => $c->external_id,
                                'external_ref' => $c->external_ref, 'receipt_sent_at' => now(),   // receipted when the money arrived
                                'created_at' => now(), 'updated_at' => now(),
                            ]);
                        }
                        $left[$i->id] = round($left[$i->id] - $amt, 2);
                        $have = round($have - $amt, 2);
                        $touched[(int) $i->id] = true;
                        self::audit((int) $c->agency_id, $familyId, 'credit.applied', [
                            'invoice_id' => (int) $i->id, 'external_id' => $c->external_id, 'amount' => $amt,
                            'summary' => '$' . number_format($amt, 2) . ' credit on account applied to ' . $i->invoice_number . '.',
                        ]);
                    }
                    DB::table('family_credits')->where('id', $c->id)->update(['amount' => max(0.0, $have), 'updated_at' => now()]);
                }
                DB::table('family_credits')->where('family_id', $familyId)->where('amount', '<=', 0.004)->delete();
                foreach (array_keys($touched) as $id) ExternalPaymentSync::recompute($id);

                return count($touched);
            });
        } catch (Throwable $e) {
            Log::warning('family credit placement failed', ['family' => $familyId, 'error' => $e->getMessage()]);

            return 0;
        }
    }

    private static function audit(int $agencyId, int $familyId, string $action, array $payload): void
    {
        try {
            Audit::write(['agency_id' => $agencyId, 'action' => $action, 'entity_type' => 'family', 'entity_id' => $familyId,
                'payload' => json_encode($payload), 'created_at' => now()]);
        } catch (Throwable $e) { /* never fail money over its audit row */ }
    }
}
