<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * THE INVOICE SHOWS ITS REFUNDS (2026-12-02, Anthony: "the refund should update the original invoice to show the
 * refund amount as well").
 *
 * A refunded invoice used to look exactly like before the refund (the iLearn copy still said "Paid $220.00"), so a
 * family or an auditor holding the invoice could not see that money went back. Every invoice document now carries a
 * "Refunds" section: each refund (RF number, date, how it was paid back, amount), the total refunded, and what was
 * paid once the refunds are taken out. Added in the shared wrappers, so all twelve native templates, the split
 * guardian copy and the iLearn-synced document stay in step.
 *
 * Counted like everywhere else (RefundStats::COUNTED): succeeded, pending, manual. A split share shows only that
 * payer's own refunds.
 */
final class InvoiceRefunds
{
    /**
     * @return list<array{number:string,amount:float,date:string,via:string,taken_off:bool}>
     */
    public static function rows(string $kind, int $invoiceId, ?int $guardianId = null, ?int $agencyId = null): array
    {
        $col = $kind === 'external' ? 'p.external_invoice_id' : 'p.invoice_id';
        $q = DB::table('payment_refunds as r')->join('payments as p', 'p.id', '=', 'r.payment_id')
            ->where($col, $invoiceId)->whereIn('r.status', RefundStats::COUNTED)
            ->orderByRaw('COALESCE(r.refunded_at, r.created_at)');
        if ($guardianId) $q->where('p.payer_guardian_id', $guardianId);
        $tz = AgencyTime::tz($agencyId);
        $out = [];
        foreach ($q->get(['r.id', 'r.amount', 'r.refund_method', 'r.reopens_balance', DB::raw('COALESCE(r.refunded_at, r.created_at) as at')]) as $r) {
            $out[] = [
                'number' => 'RF-' . str_pad((string) $r->id, 6, '0', STR_PAD_LEFT),
                'amount' => round((float) $r->amount, 2),
                'date' => Carbon::parse((string) $r->at, 'UTC')->tz($tz)->format('M j, Y'),
                // Family-facing: "Recorded" is staff wording for a refund the centre pays out itself.
                'via' => ($v = RefundVia::describe($r->refund_method)) === 'Recorded' ? 'Arranged by the centre' : $v,
                'taken_off' => ! (int) ($r->reopens_balance ?? 1),
            ];
        }
        return $out;
    }

    /** Total of rows(). */
    public static function total(array $rows): float
    {
        return round(array_sum(array_column($rows, 'amount')), 2);
    }

    /**
     * The "Refunds" section. $paidBefore = what was paid on the invoice before any refund (null = leave the
     * before/after lines out). PDF-safe: inline styles, DejaVu, no emoji.
     */
    public static function block(array $rows, ?float $paidBefore = null): string
    {
        if (! $rows) return '';
        $m = fn ($v) => '$' . number_format((float) $v, 2);
        $total = self::total($rows);
        $off = round(array_sum(array_map(fn ($r) => $r['taken_off'] ? $r['amount'] : 0, $rows)), 2);
        $back = round($total - $off, 2);
        $td = 'padding:5px 6px;border-bottom:1px solid #FDE68A;font-size:11px;color:#1E293B;';
        $th = 'padding:5px 6px;border-bottom:1px solid #F59E0B;font-size:9.5px;text-transform:uppercase;letter-spacing:.4px;color:#92400E;text-align:left;';
        $lines = '';
        foreach ($rows as $r) {
            $lines .= '<tr><td style="' . $td . '">' . e($r['date']) . '</td><td style="' . $td . '">' . e($r['number']) . '</td>'
                . '<td style="' . $td . '">' . e($r['via']) . '</td>'
                . '<td style="' . $td . '">' . ($r['taken_off'] ? 'Taken off this invoice' : 'Balance owed again') . '</td>'
                . '<td style="' . $td . 'text-align:right;white-space:nowrap;font-weight:bold;">-' . $m($r['amount']) . '</td></tr>';
        }
        $sum = '<tr><td colspan="4" style="padding:6px;font-size:11.5px;font-weight:bold;color:#92400E;text-align:right;">Total refunded</td>'
            . '<td style="padding:6px;font-size:11.5px;font-weight:bold;color:#92400E;text-align:right;white-space:nowrap;">-' . $m($total) . '</td></tr>';
        if ($paidBefore !== null && $paidBefore > 0.005) {
            $sum .= '<tr><td colspan="4" style="padding:3px 6px;font-size:11px;color:#475569;text-align:right;">Paid before refunds</td>'
                . '<td style="padding:3px 6px;font-size:11px;color:#475569;text-align:right;white-space:nowrap;">' . $m($paidBefore) . '</td></tr>'
                . '<tr><td colspan="4" style="padding:3px 6px;font-size:11.5px;font-weight:bold;color:#0F172A;text-align:right;">Paid after refunds</td>'
                . '<td style="padding:3px 6px;font-size:11.5px;font-weight:bold;color:#0F172A;text-align:right;white-space:nowrap;">' . $m(max(0, $paidBefore - $total)) . '</td></tr>';
        }
        $notes = [];
        if ($off > 0.005) $notes[] = $m($off) . ' was taken off this invoice, so it is not owed again.';
        if ($back > 0.005) $notes[] = $m($back) . ' is owed again on this invoice after the refund.';

        return '<div style="margin:16px 0 10px;padding:10px 12px;border:1px solid #FCD34D;border-radius:8px;background:#FFFBEB;page-break-inside:avoid;">'
            . '<div style="font-size:12.5px;font-weight:bold;color:#92400E;margin-bottom:6px;">Refunds on this invoice</div>'
            . '<table style="width:100%;border-collapse:collapse;"><tr><th style="' . $th . '">Date</th><th style="' . $th . '">Refund</th>'
            . '<th style="' . $th . '">Paid back</th><th style="' . $th . '">Invoice</th><th style="' . $th . 'text-align:right;">Amount</th></tr>'
            . $lines . $sum . '</table>'
            . ($notes ? '<div style="font-size:10.5px;color:#78350F;margin-top:6px;">' . e(implode(' ', $notes)) . '</div>' : '')
            . '</div>';
    }

    /**
     * Put the block right under the invoice's totals, where the money is read: after the totals table (class
     * "totals", else the table holding the last "Balance due"/"Total" line), and after a PAID badge straight below it.
     * Otherwise before the footer line, the card's end, or </body>.
     */
    public static function inject(string $html, string $block): string
    {
        if ($block === '') return $html;
        $at = false;
        // The page body only: a stylesheet can mention <table class="totals"> in a comment (iLearn's does).
        $bodyAt = stripos($html, '<body');
        $bodyAt = $bodyAt === false ? 0 : $bodyAt;
        if (preg_match('/<table[^>]*class=["\'][^"\']*\btotals\b/i', $html, $mm, PREG_OFFSET_CAPTURE, $bodyAt)) {
            $at = stripos($html, '</table>', $mm[0][1]);
        }
        if ($at === false) {
            foreach (['Balance due', 'Amount due', 'Total'] as $word) {
                $w = strripos($html, $word);
                if ($w !== false && ($t = stripos($html, '</table>', $w)) !== false) { $at = $t; break; }
            }
        }
        if ($at !== false) {
            $at += strlen('</table>');
            // A badge that sits straight under the totals ("PAID IN FULL") stays with them.
            if (preg_match('/\G\s*<div[^>]*>\s*<span[^>]*class=["\'][^"\']*\bstamp\b[^>]*>.*?<\/span>\s*<\/div>/is', $html, $sm, 0, $at)) {
                $at += strlen($sm[0]);
            }
            return substr($html, 0, $at) . $block . substr($html, $at);
        }
        foreach (['<div class="foot">', '</div></body>', '</body>'] as $mark) {
            $pos = strripos($html, $mark);
            if ($pos !== false) return substr($html, 0, $pos) . $block . substr($html, $pos);
        }
        return $html . $block;
    }

    /** A diagonal REFUNDED mark for an invoice whose payments all went back (same look as the PAID stamp). */
    public static function stamp(string $html, ?string $date = null): string
    {
        $mark = '<div style="position:fixed;top:36%;left:0;width:100%;text-align:center;z-index:0;transform:rotate(-28deg);'
            . '-webkit-transform:rotate(-28deg);pointer-events:none;"><div style="display:inline-block;color:#B45309;opacity:.22;'
            . 'border:7px solid #B45309;border-radius:18px;padding:10px 42px;text-align:center;">'
            . '<div style="font-size:80px;font-weight:800;letter-spacing:10px;line-height:1;">REFUNDED</div>'
            . ($date ? '<div style="font-size:22px;font-weight:700;letter-spacing:3px;margin-top:6px;">' . e($date) . '</div>' : '')
            . '</div></div>';
        $pos = stripos($html, '<body');
        if ($pos !== false && ($end = strpos($html, '>', $pos)) !== false) {
            return substr($html, 0, $end + 1) . $mark . substr($html, $end + 1);
        }
        return $html . $mark;
    }

    /** A source document that is already a PDF: the refunds go on a page of their own at the end. */
    public static function appendPage(string $pdf, string $block, string $title): string
    {
        try {
            $page = '<!doctype html><html><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,Arial,sans-serif;margin:34px;}</style></head><body>'
                . '<div style="font-size:16px;font-weight:bold;color:#0F172A;margin-bottom:4px;">' . e($title) . '</div>' . $block . '</body></html>';
            $d = new \Dompdf\Dompdf(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
            $d->loadHtml($page, 'UTF-8');
            $d->setPaper('letter');
            $d->render();
            $extra = $d->output();
            $f = new \setasign\Fpdi\Fpdi();
            foreach ([$pdf, $extra] as $src) {
                $n = $f->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($src));
                for ($i = 1; $i <= $n; $i++) {
                    $tpl = $f->importPage($i);
                    $size = $f->getTemplateSize($tpl);
                    $f->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $f->useTemplate($tpl);
                }
            }
            return $f->Output('S');
        } catch (\Throwable $e) {
            report($e);
            return $pdf;   // the invoice itself still goes out
        }
    }
}
