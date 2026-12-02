<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\PaymentReceipt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * THE REFUND CONFIRMATION PDF (2026-12-02, Anthony: "check if refund sends out an email with the refund referencing
 * the original invoice with a pdf using the billing header").
 *
 * Attached to the refund email (PaidMail::refunded). A letter page in the billing header the invoice emails wear
 * (KiddieTrac's billing artwork, or a white-label agency's own colours, with the agency's logo on a white tile), then
 * the refund and the ORIGINAL INVOICE and payment it reverses. The agency's paper, like the receipt
 * (PaymentReceipt::facts): its name, address, phone and email; never a home provider's own details.
 */
final class RefundDocument
{
    public static function pdf(int|object $paymentId, float $amount, ?string $reason, string $status, ?string $refundedAt = null): ?string
    {
        try {
            $html = self::html($paymentId, $amount, $reason, $status, $refundedAt);
            if (! $html) return null;
            $dompdf = new KtDompdf(['isRemoteEnabled' => true]);
            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->setPaper('letter', 'portrait');
            $dompdf->render();
            $out = $dompdf->output();
            return (is_string($out) && str_starts_with($out, '%PDF')) ? $out : null;
        } catch (Throwable $e) {
            report($e);
            return null;
        }
    }

    public static function fileName(int|object $paymentId): string
    {
        $f = PaymentReceipt::facts($paymentId);
        $n = $f ? (string) $f['number'] : 'invoice';
        return 'Refund - invoice ' . (trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $n), '-') ?: 'invoice') . '.pdf';
    }

    public static function html(int|object $paymentId, float $amount, ?string $reason, string $status, ?string $refundedAt = null): ?string
    {
        $f = PaymentReceipt::facts($paymentId);
        if (! $f) return null;
        $p = is_object($paymentId) ? $paymentId : DB::table('payments')->where('id', $paymentId)->first();
        $x = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $money = fn ($v) => '$' . number_format((float) $v, 2);
        $tz = AgencyTime::tz((int) $f['agency_id']);
        $when = ($refundedAt ? Carbon::parse($refundedAt) : Carbon::now())->tz($tz);
        $back = in_array($status, ['succeeded', 'pending'], true);

        // The original invoice: its date and total, so the page says exactly what is being reversed.
        $inv = null; $invDate = ''; $invTotal = null;
        if ($p) {
            $inv = $p->invoice_id ? DB::table('invoices')->where('id', $p->invoice_id)->first()
                : (! empty($p->external_invoice_id) ? DB::table('external_invoices')->where('id', $p->external_invoice_id)->first() : null);
        }
        if ($inv) {
            $d = $inv->issued_at ?? $inv->invoice_date ?? $inv->issue_date ?? $inv->created_at ?? null;
            if ($d) { try { $invDate = Carbon::parse($d)->format('j F Y'); } catch (Throwable $e) {} }
            foreach (['total', 'total_amount', 'amount_total', 'amount'] as $k) {
                if (isset($inv->$k) && is_numeric($inv->$k)) { $invTotal = (float) $inv->$k; break; }
            }
        }

        // The billing header: KiddieTrac's artwork, or the white-label agency's own colours.
        $b = Brand::forAgency((int) $f['agency_id']);
        $wl = ! empty($b['white_label']);
        $art = '';
        if (! $wl) {
            $png = @file_get_contents(base_path('public/email/billing-hero.png'));
            if ($png) $art = 'background-image:url(data:image/png;base64,' . base64_encode($png) . ');background-size:cover;background-position:center;';
        }
        $c1 = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($b['primary'] ?? '')) ? $b['primary'] : '#1F6080';
        $bandBg = $wl ? $c1 : '#2563EB';
        $logo = $f['logo'] ?? null;
        $tile = $logo
            ? '<div style="display:inline-block;background:#fff;border-radius:10px;padding:7px 11px;"><img src="' . $x($logo) . '" style="height:42px;width:auto;display:block;"></div>'
            : '<div style="display:inline-block;background:#fff;border-radius:10px;width:46px;height:46px;line-height:46px;text-align:center;font-size:22px;font-weight:bold;color:' . $c1 . ';">'
                . $x(mb_strtoupper(mb_substr($f['agency'], 0, 1))) . '</div>';
        $contact = array_filter([$f['agency_phone'] ?? '', $f['agency_email'] ?? '']);

        $row = fn ($l, $v, $strong = false) => '<tr><td style="padding:7px 12px;color:#475569;font-size:12px;border-bottom:1px solid #E2E8F0;width:42%;">' . $x($l) . '</td>'
            . '<td style="padding:7px 12px;font-size:12.5px;border-bottom:1px solid #E2E8F0;' . ($strong ? 'font-weight:bold;color:#0F172A;' : 'color:#0F172A;') . '">' . $v . '</td></tr>';

        $refRows = $row('Refund amount', $x($money($amount)), true)
            . $row('Refund date', $x($when->format('j F Y')))
            . $row('Status', $x($back ? 'Refunded to your ' . (strcasecmp((string) $f['method'], 'card') === 0 ? 'card' : ($f['method'] ?: 'payment method')) : 'Approved - ' . $f['agency'] . ' will arrange the payment'))
            . (trim((string) $reason) !== '' ? $row('Reason', $x(trim((string) $reason))) : '');
        $orgRows = $row('Invoice', $x($f['number']), true)
            . ($invDate !== '' ? $row('Invoice date', $x($invDate)) : '')
            . ($invTotal !== null ? $row('Invoice total', $x($money($invTotal))) : '')
            . $row('Original payment', $x($f['amount'] . ' on ' . $f['when'] . ' (' . $f['method'] . ')'))
            . $row('Receipt', $x($f['receipt_no']))
            . $row('Account', $x($f['family']));

        $box = fn ($title, $rows) => '<div style="margin:18px 0 0;"><div style="font-size:11px;font-weight:bold;letter-spacing:.08em;color:#64748B;margin:0 0 6px;">' . $x($title) . '</div>'
            . '<table width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #E2E8F0;border-radius:8px;border-collapse:separate;">' . $rows . '</table></div>';

        return '<!doctype html><html><head><meta charset="utf-8"><style>'
            . '@page{margin:0;} body{margin:0;font-family:"DejaVu Sans",Helvetica,Arial,sans-serif;color:#0F172A;}'
            . '</style></head><body>'
            // The band
            . '<div style="background-color:' . $bandBg . ';' . $art . 'padding:26px 40px 24px;color:#fff;">'
            . '<table width="100%" cellpadding="0" cellspacing="0"><tr>'
            . '<td style="vertical-align:middle;width:64px;">' . $tile . '</td>'
            . '<td style="vertical-align:middle;padding-left:12px;"><div style="font-size:15px;font-weight:bold;color:#fff;">' . $x($f['agency']) . '</div>'
            . ($contact ? '<div style="font-size:10.5px;color:#fff;margin-top:2px;">' . $x(implode('  ·  ', $contact)) . '</div>' : '')
            . ($f['agency_address'] !== '' ? '<div style="font-size:10.5px;color:#fff;margin-top:1px;">' . $x($f['agency_address']) . '</div>' : '')
            . '</td>'
            . '<td style="vertical-align:middle;text-align:right;"><span style="display:inline-block;background:#5EEAD4;color:#0F172A;font-size:10px;font-weight:bold;letter-spacing:.1em;padding:4px 10px;border-radius:999px;">REFUND</span></td>'
            . '</tr></table>'
            . '<div style="margin-top:20px;font-size:13px;color:#fff;">Refund · Invoice ' . $x($f['number']) . '</div>'
            . '<div style="margin-top:6px;display:inline-block;background:rgba(255,255,255,.18);border:1px solid rgba(255,255,255,.45);border-radius:12px;padding:8px 16px;">'
            . '<span style="font-size:26px;font-weight:bold;color:#fff;">' . $x($money($amount)) . '</span>'
            . '<span style="font-size:12px;color:#fff;padding-left:8px;">' . $x($back ? 'refunded' : 'approved') . '</span></div>'
            . '</div>'
            . '<div style="height:5px;background:#14B8A6;"></div>'
            // The page
            . '<div style="padding:22px 40px 30px;">'
            . '<div style="font-size:20px;font-weight:bold;margin:0 0 4px;">Refund confirmation</div>'
            . '<div style="font-size:12.5px;color:#475569;line-height:1.5;">This confirms a refund of <b>' . $x($money($amount)) . '</b> against invoice <b>' . $x($f['number']) . '</b>'
            . ($back ? '. Banks usually take 5 to 10 business days to show it on your statement.' : '. ' . $x($f['agency']) . ' will arrange the payment with you.') . '</div>'
            . $box('THE REFUND', $refRows)
            . $box('ORIGINAL INVOICE AND PAYMENT', $orgRows)
            . '<div style="margin-top:22px;font-size:11px;color:#64748B;line-height:1.5;">Questions about this refund? Contact ' . $x($f['agency'])
            . ($contact ? ' at ' . $x(implode(' or ', $contact)) : '') . '. Issued ' . $x($when->format('j F Y')) . '.</div>'
            . '</div></body></html>';
    }
}
