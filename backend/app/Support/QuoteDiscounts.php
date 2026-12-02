<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\SalesProduct;
use App\Models\SalesQuote;

/**
 * WHAT A PROPOSAL DISCOUNT COMES OFF (2026-12-02, Anthony: "on the lead proposal for little eagles preschool there
 * is a 10% discount but it should not apply on the onetime fee and only on the monthly fee's (or can choose to apply
 * to one-time or monthly (on which of the monthly's) - full sweep").
 *
 * A discount line now carries its own scope on the proposal (sales_quote_items.discount_applies / discount_lines),
 * starting from the catalogue discount's applies_to:
 *   recurring - the monthly / yearly fees (every line that is not a one-time fee)
 *   one-time  - the one-time fees
 *   all       - everything
 *   lines     - only the lines ticked (stored as their positions on the proposal, sales_quote_items.sort)
 * ONE rule for every view: the editor (screen-sales.js discountAmount/recalc mirrors it), the saved amount
 * (recompute), the totals on the proposal, PDF, email and signing page (SalesController::splitTotals), the lead's
 * estimate (annualValueOf) and the customer record (SalesCustomers).
 */
final class QuoteDiscounts
{
    public const SCOPES = ['all', 'recurring', 'one-time', 'lines'];

    /** @return array{products: \Illuminate\Support\Collection, rows: array<int, array>} one row per item, in order */
    public static function analyse(SalesQuote $q): array
    {
        $q->loadMissing('items');
        $ids = $q->items->pluck('product_id')->filter()->unique()->values()->all();
        $prods = $ids ? SalesProduct::whereIn('id', $ids)->get()->keyBy('id') : collect();
        $items = $q->items->sortBy([['sort', 'asc'], ['id', 'asc']])->values();
        $rows = [];
        foreach ($items as $it) {
            $pr = $it->product_id ? $prods->get($it->product_id) : null;
            $isDisc = $pr && ($pr->kind ?? '') === 'discount';
            $rows[] = [
                'item' => $it, 'product' => $pr, 'is_disc' => $isDisc,
                'once' => ! $isDisc && $pr && $pr->unit === 'one-time',
                'pos' => (int) $it->sort,
                'scope' => $isDisc ? self::scopeOf($it, $pr) : null,
            ];
        }
        return ['products' => $prods, 'rows' => $rows];
    }

    /** ['applies' => all|recurring|one-time|lines, 'lines' => int[] positions] */
    public static function scopeOf($item, $product): array
    {
        $a = (string) ($item->discount_applies ?? '');
        if (! in_array($a, self::SCOPES, true)) {
            $c = (string) ($product->applies_to ?? 'all');
            $a = in_array($c, ['recurring', 'one-time'], true) ? $c : 'all';
        }
        $lines = [];
        if ($a === 'lines') {
            foreach (explode(',', (string) ($item->discount_lines ?? '')) as $n) {
                if ($n !== '' && ctype_digit(trim($n))) $lines[] = (int) trim($n);
            }
        }
        return ['applies' => $a, 'lines' => $lines];
    }

    /** Does this (non-discount) row count toward the discount's base? */
    private static function covers(array $scope, array $row): bool
    {
        if ($row['is_disc']) return false;
        switch ($scope['applies']) {
            case 'recurring': return ! $row['once'];
            case 'one-time':  return $row['once'];
            case 'lines':     return in_array($row['pos'], $scope['lines'], true);
            default:          return true;
        }
    }

    /** The recurring and one-time parts of what a discount row applies to. */
    public static function base(array $rows, array $discRow): array
    {
        $rec = 0.0; $once = 0.0;
        foreach ($rows as $r) {
            if (! self::covers($discRow['scope'], $r)) continue;
            $amt = (float) $r['item']->line_total;
            if ($r['once']) $once += $amt; else $rec += $amt;
        }
        return ['recurring' => $rec, 'one_time' => $once];
    }

    /** Split a discount row's amount into [recurring, one_time] in proportion to what it applies to. */
    public static function split(array $rows, array $discRow): array
    {
        $amt = (float) $discRow['item']->line_total;
        $b = self::base($rows, $discRow);
        $pos = max(0.0, $b['recurring']) + max(0.0, $b['one_time']);
        if ($discRow['scope']['applies'] === 'one-time') return [0.0, round($amt, 2)];
        if ($pos <= 0) return [round($amt, 2), 0.0];
        $once = round($amt * max(0.0, $b['one_time']) / $pos, 2);
        return [round($amt - $once, 2), $once];
    }

    /**
     * Work out every discount line's amount from its rate and scope, so the saved figure never depends on the
     * browser that sent it (an app with an old copy of the editor). Lines with no rate of their own keep theirs.
     * Returns the new subtotal.
     */
    public static function recompute(SalesQuote $q): float
    {
        $q->unsetRelation('items');
        $a = self::analyse($q);
        $sub = 0.0;
        foreach ($a['rows'] as $r) {
            if ($r['is_disc'] && in_array($r['item']->discount_type, ['percent', 'amount'], true)) {
                $b = self::base($a['rows'], $r);
                $base = $b['recurring'] + $b['one_time'];
                $v = (float) $r['item']->discount_value;
                $off = $r['item']->discount_type === 'percent' ? $base * $v / 100 : $v;
                $off = round(min(max($off, 0.0), max($base, 0.0)), 2);
                if (abs((float) $r['item']->line_total + $off) >= 0.005 || (float) $r['item']->qty != 1.0) {
                    $r['item']->qty = 1; $r['item']->unit_price = -$off; $r['item']->line_total = -$off;
                    $r['item']->save();
                }
            }
            $sub += (float) $r['item']->line_total;
        }
        $q->unsetRelation('items');
        return round($sub, 2);
    }

    /** Words for where a discount applies (customer record, history). */
    public static function label(array $scope, ?string $period, array $rows = []): string
    {
        $rec = 'the ' . ($period === 'year' ? 'yearly' : 'monthly') . ' fees';
        switch ($scope['applies']) {
            case 'recurring': return $rec;
            case 'one-time':  return 'one-time fees';
            case 'lines':
                $names = [];
                foreach ($rows as $r) {
                    if (! $r['is_disc'] && in_array($r['pos'], $scope['lines'], true)) {
                        $names[] = trim((string) strtok((string) ($r['product']->name ?? $r['item']->description), "\n"));
                    }
                }
                return $names ? implode(', ', $names) : 'chosen lines';
            default: return 'everything';
        }
    }
}
