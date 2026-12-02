<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Concerns\ResolvesCentreContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * v22p58 — Partial + multi-refund support on a single payment.
 * Mirrors Procare's same-day-ACH + partial refund behaviour.
 */
final class RefundsController extends Controller
{
    use ResolvesCentreContext;

    public function __construct()
    {
    }

    public function listForPayment(Request $request, int $paymentId): JsonResponse
    {
        // SECURITY (v22p96): a payment's refunds are family-private — load the
        // payment and gate on its family (staff of its centre, the family's
        // guardians, or a platform_admin scoped to that agency). Was readable by
        // payment id for any caller.
        $payment = DB::table('payments')->where('id', $paymentId)->first();
        abort_unless($payment, 404);
        abort_unless($this->canAccessFamilyScoped($request, (int) $payment->family_id), 403);
        $rows = DB::table('payment_refunds')->where('payment_id', $paymentId)
            ->orderByDesc('created_at')->get();
        $totalRefunded = $rows->where('status', '!=', 'failed')->sum('amount');
        return response()->json([
            'data' => $rows,
            'payment' => $payment,
            // How it can be paid back: the original card when its processor is connected, and the agency's own methods.
            'refund_methods' => \App\Support\RefundVia::options(\App\Support\ParentBilling::agencyOfFamily((int) $payment->family_id), $payment),
            'total_refunded' => $totalRefunded,
            'remaining_refundable' => $payment ? max(0, (float) $payment->amount - (float) $totalRefunded) : 0,
        ]);
    }

    /**
     * v22p98 — recent payments in the active agency, so the Refunds screen can
     * offer a picker instead of forcing the admin to type a raw Payment ID.
     * Scoped to the resolved (header-aware) agency's centres.
     */
    public function recentPayments(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        if (! $agencyId) return response()->json(['data' => []]);
        /* The centres this person runs, not every centre in the agency. A director
           at centre 18 was being shown four centre-16 payments complete with family
           names and amounts (2026-09-03). An admin still gets the whole agency. */
        $centreIds = $this->visibleCentreIds($request);
        $rows = DB::table('payments as p')
            ->join('families as f', 'f.id', '=', 'p.family_id')
            ->whereIn('f.centre_id', $centreIds ?: [0])
            ->orderByDesc('p.created_at')
            ->limit(60)
            ->select('p.id', 'p.amount', 'p.created_at', 'p.method', 'p.family_id', 'f.family_name')
            ->get();
        $ids = $rows->pluck('id')->all();
        $refunded = DB::table('payment_refunds')->whereIn('payment_id', $ids ?: [0])
            ->where('status', '!=', 'failed')
            ->groupBy('payment_id')->selectRaw('payment_id, SUM(amount) tot')->pluck('tot', 'payment_id');
        $out = $rows->map(function ($p) use ($refunded) {
            $r = (float) ($refunded[$p->id] ?? 0);
            return [
                'kind' => 'payment',
                'id' => $p->id, 'amount' => (float) $p->amount, 'date' => $p->created_at,
                'method' => $p->method, 'family_name' => $p->family_name,
                'reference' => null,
                'refunded' => $r, 'refundable' => max(0, (float) $p->amount - $r),
            ];
        })->values()->all();

        /* MONEY THAT HAS NO RECEIPT ROW.

           Everything iLearn has received came through the integration, which writes
           external_invoices and no payment row — $40,261.54 across 227 invoices that
           this picker could not see, on the only agency that has any. Offering the
           invoice is the only handle there is on that money; choosing one goes through
           /refunds/invoice, which writes the receipt at that moment.

           An invoice that already HAS a receipt row is skipped: it is listed above as
           the receipt, which carries the real refund history. */
        $haveReceipt = DB::table('payments')->whereNotNull('external_invoice_id')
            ->pluck('external_invoice_id')->all();

        $ext = DB::table('external_invoices as e')
            ->join('families as f', 'f.id', '=', 'e.family_id')
            ->whereIn('f.centre_id', $centreIds ?: [0])
            ->where('e.amount_paid', '>', 0)
            ->whereNotIn('e.status', ['void', 'voided', 'cancelled'])
            ->when($haveReceipt, fn ($q) => $q->whereNotIn('e.id', $haveReceipt))
            ->orderByDesc('e.due_at')
            ->limit(200)
            ->get(['e.id', 'e.number', 'e.amount_paid', 'e.due_at', 'e.source_label', 'f.family_name']);

        foreach ($ext as $e) {
            $out[] = [
                'kind' => 'external',
                'id' => (int) $e->id,
                'amount' => (float) $e->amount_paid,
                'date' => $e->due_at,
                'method' => $e->source_label ?: 'iLearn',
                'family_name' => $e->family_name,
                'reference' => $e->number,
                'refunded' => 0.0,
                'refundable' => round((float) $e->amount_paid, 2),
            ];
        }

        return response()->json(['data' => array_values(array_filter(
            $out, fn ($x) => $x['refundable'] > 0.005
        ))]);
    }

    public function create(Request $request): JsonResponse
    {
        $this->assertMayRefund($request);

        $data = $request->validate([
            'payment_id' => 'required|integer',
            'amount' => 'required|numeric|min:0.01',
            'reason' => 'nullable|string|max:200',
            'notes' => 'nullable|string|max:1000',
            /* What happens to the invoice (2026-12-02, asked on every refund): 'reopen' keeps it as billed, so the
               balance goes back up by the refund; 'reduce' takes the refund off it. Missing = reopen (older apps). */
            'balance' => 'nullable|in:reopen,reduce',
            // How the money goes back (2026-12-02, RefundVia). Missing = as before: the card if it can, else recorded.
            'refund_via' => 'nullable|in:original,interac,cheque,cash,bank_transfer,other',
            /* Required, on every route that reaches here. A refund is the one money
               movement with nobody on the other side confirming it, so it carries the
               deliberate act of somebody putting their name to it — not merely whoever
               happened to be logged in. */
            'signature' => 'required|string|max:400000',
            'signed_name' => 'required|string|max:160',
        ]);

        abort_unless(
            str_starts_with($data['signature'], 'data:image/'),
            422,
            'The signature was not captured. Please sign in the box and try again.'
        );
        $payment = DB::table('payments')->where('id', $data['payment_id'])->first();
        abort_unless($payment, 404);
        $this->assertAccess($request, (int) $payment->family_id);

        /* 'manual' MUST be counted. It is the status every non-Stripe refund gets —
           the entire else-branch below — so leaving it out meant manual refunds did
           not count against the payment and the same money could be refunded over and
           over, each pass reversing more off the invoice than was ever paid. */
        $alreadyRefunded = (float) DB::table('payment_refunds')
            ->where('payment_id', $payment->id)
            ->whereIn('status', ['succeeded', 'pending', 'manual'])
            ->sum('amount');
        $remaining = round((float) $payment->amount - $alreadyRefunded, 2);
        abort_if(
            $data['amount'] > $remaining + 0.005,
            422,
            'Cannot refund $' . number_format((float) $data['amount'], 2)
                . '; only $' . number_format($remaining, 2) . ' of this payment is left to refund.'
        );

        $stripeRefundId = null;
        $status = 'succeeded';
        $via = $data['refund_via'] ?? null;
        if ($via !== null) {
            abort_unless(\App\Support\RefundVia::allowed(\App\Support\ParentBilling::agencyOfFamily((int) $payment->family_id), $payment, $via), 422,
                'That way of paying the refund is not available for this payment. Choose another.');
        }
        $viaCard = $via === null || $via === 'original';   // only then does the money go back through the processor

        /* HELCIM FIRST, because the PROVIDER IS DECIDED BY THE PAYMENT, not by which key
           happens to be configured. (2026-09-21)

           A Helcim charge refunded through the Stripe branch below would find no
           stripe_payment_id, fall through to 'manual', and record a refund that returns no
           money at all - the family is told they have been refunded and nothing arrives.
           payments.method is the only honest discriminator, which is why Helcim charges
           are written as 'helcim_card' rather than the generic 'card'.

           REFUND vs VOID: an unsettled transaction is reversed, not refunded. To the
           cardholder that is the difference between the charge vanishing and the charge
           sitting on their statement next to a credit. Helcim rejects a reverse once the
           batch has closed, so we try it only for a same-day, full-value return and fall
           back to a refund - which is also the only thing that can be partial. */
        if ($viaCard && $payment->method === 'helcim_card' && ! empty($payment->reference_number)) {
            $agencyId = (int) DB::table('families as f')
                ->join('centres as c', 'c.id', '=', 'f.centre_id')
                ->where('f.id', $payment->family_id)->value('c.agency_id');

            if ($agencyId <= 0 || ! \App\Support\Helcim::configured($agencyId)) {
                return response()->json([
                    'error' => 'This payment was taken through Helcim, but Helcim is no longer '
                        . 'configured for this agency, so the money cannot be returned automatically.',
                ], 422);
            }

            $txn = (int) $payment->reference_number;
            $full = abs((float) $data['amount'] - (float) $payment->amount) < 0.005;
            $sameDay = $payment->paid_at
                && \Illuminate\Support\Carbon::parse($payment->paid_at)->isSameDay(now());

            $ref = null;
            $err = null;
            if ($full && $sameDay) {
                [$okRev, $resRev, $errRev] = \App\Support\Helcim::reverse($agencyId, $txn, $request->ip());
                if ($okRev) {
                    $ref = (string) ($resRev['transactionId'] ?? '');
                } else {
                    $err = $errRev;   // kept only for the log; a refund is tried next
                }
            }

            if ($ref === null) {
                [$okRef, $resRef, $errRef] = \App\Support\Helcim::refund(
                    $agencyId, $txn, (float) $data['amount'], $request->ip()
                );
                if (! $okRef) {
                    Log::warning('Helcim refund failed', [
                        'payment' => $payment->id, 'msg' => $errRef, 'reverse_msg' => $err,
                    ]);

                    return response()->json(['error' => $errRef ?: 'Helcim refused the refund.'], 422);
                }
                $ref = (string) ($resRef['transactionId'] ?? '');
            }

            /* Reuses stripe_refund_id as the provider reference column. Not ideal naming,
               but inventing a second column would leave two places to look for "what did
               the provider call this refund" - and refund_method below says which provider
               the reference belongs to. */
            $stripeRefundId = $ref;
            $status = 'succeeded';
        } elseif ($viaCard && str_starts_with((string) $payment->stripe_payment_id, 'pi_')) {
            /* THE AGENCY'S STRIPE (2026-11-05, Stripe end-to-end): this used KiddieTrac's .env key, a placeholder, so every
               refund of a card / Apple Pay / Google Pay payment failed with "Invalid API Key provided: sk_live_". Family
               payments are taken on the centre's own Stripe (AgencyStripe), so the money comes back out of it. */
            $refundAgency = \App\Support\AgencyStripe::agencyForFamily((int) $payment->family_id);
            $stripe = \App\Support\AgencyStripe::client($refundAgency);
            if (! $stripe) {
                return response()->json([
                    'error' => 'This payment was taken through Stripe, but Stripe is no longer set up for this agency, '
                        . 'so the money cannot be returned automatically.',
                ], 422);
            }
            try {
                $cents = (int) round($data['amount'] * 100);
                $refund = $stripe->refunds->create([
                    'payment_intent' => $payment->stripe_payment_id,
                    'amount' => $cents,
                    'reason' => match ($data['reason'] ?? '') {
                        'duplicate' => 'duplicate',
                        'fraud', 'fraudulent' => 'fraudulent',
                        default => 'requested_by_customer',
                    },
                    'metadata' => [
                        'payment_id' => (string) $payment->id,
                        'family_id' => (string) $payment->family_id,
                        'initiated_by_user_id' => (string) $request->user()->id,
                        'notes' => substr((string) ($data['notes'] ?? ''), 0, 500),
                    ],
                ]);
                $stripeRefundId = $refund->id;
                $status = $refund->status === 'succeeded' ? 'succeeded' : 'pending';
            } catch (\Throwable $e) {
                Log::warning('Stripe refund failed', ['payment' => $payment->id, 'msg' => $e->getMessage()]);
                return response()->json(['error' => $e->getMessage()], 422);
            }
        } else {
            // manual refund — admin records it for audit only
            $status = 'manual';
        }

        $id = DB::table('payment_refunds')->insertGetId([
            'payment_id' => $payment->id,
            'amount' => $data['amount'],
            'reason' => $data['reason'] ?? null,
            'stripe_refund_id' => $stripeRefundId,
            /* Which provider actually returned the money - 'stripe' on a Helcim refund
               would send anyone reconciling it to the wrong dashboard. */
            'refund_method' => $stripeRefundId !== null
                ? ($payment->method === 'helcim_card' ? 'helcim' : 'stripe')
                : ($via !== null && $via !== 'original' ? $via : 'manual'),   // how the centre pays it (RefundVia)
            'status' => $status,
            'initiated_by_id' => $request->user()->id,
            'reopens_balance' => ($data['balance'] ?? 'reopen') === 'reduce' ? 0 : 1,
            'refunded_at' => now(),
            'notes' => $data['notes'] ?? null,
            // Who put their name to it, when, and from where.
            'approver_signature_data' => $data['signature'],
            'approver_signed_name' => trim($data['signed_name']),
            'approver_signed_at' => now(),
            'approver_signature_ip' => $request->ip(),
            'approver_signature_location' => \App\Support\SignatureStamp::capture($request)['location'],   // signature stamp (2026-11-27)
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /* The audit row NAMES what was refunded, not that a refund happened. A count is
           useless to somebody asking six months later which money went back. */
        \App\Support\Audit::write([
            'user_id' => $request->user()->id,
            'agency_id' => $this->resolveAgencyId($request),
            'action' => 'refund.created',
            'entity_type' => 'payment_refund',
            'entity_id' => $id,
            'payload' => json_encode([
                'summary' => 'Refunded $' . number_format((float) $data['amount'], 2)
                    . ' of a $' . number_format((float) $payment->amount, 2) . ' receipt'
                    . ($payment->invoice_id ? ' on invoice #' . $payment->invoice_id : '')
                    . ($payment->external_invoice_id ? ' on external invoice #' . $payment->external_invoice_id : '')
                    . ', approved by ' . trim($data['signed_name']),
                'amount' => round((float) $data['amount'], 2),
                'payment_id' => (int) $payment->id,
                'family_id' => (int) $payment->family_id,
                'invoice_id' => $payment->invoice_id ? (int) $payment->invoice_id : null,
                'external_invoice_id' => $payment->external_invoice_id ? (int) $payment->external_invoice_id : null,
                'method' => $payment->method === 'helcim_card'
                    ? 'helcim'
                    : ($stripeRefundId ? 'stripe' : 'manual'),
                'status' => $status,
                'reason' => $data['reason'] ?? null,
                'approved_by' => trim($data['signed_name']),
                'signature_on_file' => true,
            ]),
        ]);

        DB::table('payments')->where('id', $payment->id)->update([
            'refunded_at' => now(),
            'notes' => trim(($payment->notes ?? '') . ' [refund $' . $data['amount'] . ']'),
        ]);

        /* Put the money back on the invoice.

           This did not happen at all before: a fully refunded invoice still read
           `paid` with balance_due 0, so the family appeared to owe nothing while the
           money had been given back to them. Every outstanding-balance figure, every
           statement and every reminder inherited that error.

           Recomputed from the refund total rather than by subtracting one amount, so
           two partial refunds cannot drift, and clamped at zero because a refund must
           never make an invoice look overpaid. */
        /* NATIVE INVOICES ONLY, DELIBERATELY.

           An external invoice's status, amount_paid and balance_due are overwritten by
           the integration sync on every single run — see IntegrationController's upsert.
           A refund written there would be erased the next time iLearn was polled, and
           the money would read as collected again while the refund still sat in the
           audit trail. The ledger re-opens the balance from payment_refunds instead,
           which nothing overwrites. */
        $this->rebalanceInvoice($payment);

        /* Tell the guardians what ACTUALLY happened.
           "Refund processed" went out even when status was `manual` — a refund that is
           recorded and sends nothing, which is what every non-Stripe payment gets. A
           parent reading that has been told their money is on its way when nobody has
           sent it. */
        $moneyReturned = $status === 'succeeded';
        $title = $moneyReturned
            ? 'Refund sent: $' . number_format((float) $data['amount'], 2)
            : 'Refund approved: $' . number_format((float) $data['amount'], 2);
        $tail = $moneyReturned
            ? 'It should reach your account in a few days.'
            : (\App\Support\RefundVia::words($via) ? 'Your centre will send it to you ' . \App\Support\RefundVia::words($via) . '.' : 'Your centre will arrange the payment with you.');
        $reasonText = trim(($data['reason'] ?? '') . (($data['notes'] ?? '') !== '' ? ' — ' . $data['notes'] : ''));

        $gids = DB::table('guardians')->where('family_id', $payment->family_id)->pluck('user_id');
        foreach ($gids as $gid) {
            \App\Support\Notify::write([
                'user_id' => $gid, 'type' => 'refund',
                'title' => $title,
                'body' => trim($reasonText . ($reasonText !== '' ? ' — ' : '') . $tail),
                'data' => json_encode(['link' => '#billing', 'payment_id' => $payment->id]),
                'created_at' => now(),
            ]);
        }
        // ...and by email, so a family that never opens the app still hears (2026-11-06).
        \App\Support\PaidMail::refunded((int) $payment->id, (float) $data['amount'], $reasonText !== '' ? $reasonText : null, (string) $status);

        /* A manual refund has moved NO money. Name who should receive it so the
           screen can offer to send it now, rather than leaving that step to whoever
           remembers. Only offered when it could actually be honoured. */
        $payout = null;
        if ($status === 'manual') {
            $payee = DB::table('guardians as g')
                ->join('users as u', 'u.id', '=', 'g.user_id')
                ->where('g.family_id', $payment->family_id)
                ->whereNull('u.deleted_at')
                ->select('u.id', 'u.first_name', 'u.last_name')
                ->first();
            $agencyId = DB::table('families as f')
                ->join('centres as c', 'c.id', '=', 'f.centre_id')
                ->where('f.id', $payment->family_id)
                ->value('c.agency_id');

            if ($payee && $agencyId && \App\Support\ZumRails::configured((int) $agencyId)) {
                $payout = [
                    'user_id' => (int) $payee->id,
                    'name' => trim($payee->first_name . ' ' . $payee->last_name),
                    'amount' => round((float) $data['amount'], 2),
                ];
            }
        }

        return response()->json([
            'id' => $id,
            'status' => $status,
            'stripe_refund_id' => $stripeRefundId,
            // Present only when nothing has actually been sent and sending is possible.
            'payout' => $payout,
        ], 201);
    }

    /**
     * Only an agency admin or a centre director may return money.
     *
     * Asked as a capability, never by comparing a role string: a null-returning
     * primaryRole() has already flipped four guardian checks at once on this platform,
     * and a role check that fails open on a refund endpoint hands the till to everybody.
     */
    /**
     * GET /refunds/history - every refund issued in the centres this person runs, newest first (2026-12-02, Anthony:
     * "there should be a history table as a subtab to show what refunds were issued"). One page at a time (100 max),
     * searchable by family, invoice or refund number. Times in the agency's timezone.
     */
    public function history(Request $request): JsonResponse
    {
        $this->assertMayRefund($request);
        $agencyId = $this->resolveAgencyId($request);
        $centreIds = $this->visibleCentreIds($request) ?: [0];
        $per = max(10, min(100, (int) $request->query('per', 50)));
        $page = max(1, (int) $request->query('page', 1));
        $q = trim((string) $request->query('q', ''));

        $base = DB::table('payment_refunds as r')
            ->join('payments as p', 'p.id', '=', 'r.payment_id')
            ->join('families as f', 'f.id', '=', 'p.family_id')
            ->leftJoin('invoices as i', 'i.id', '=', 'p.invoice_id')
            ->leftJoin('external_invoices as e', 'e.id', '=', 'p.external_invoice_id')
            ->whereIn('f.centre_id', $centreIds);
        if ($q !== '') {
            $rf = preg_match('/^RF-?0*(\d+)$/i', $q, $mm) ? (int) $mm[1] : null;
            $base->where(function ($w) use ($q, $rf) {
                $w->where('f.family_name', 'like', '%' . $q . '%')
                    ->orWhere('i.invoice_number', 'like', '%' . $q . '%')
                    ->orWhere('e.number', 'like', '%' . $q . '%');
                if ($rf) $w->orWhere('r.id', $rf);
            });
        }
        $total = (clone $base)->count();
        $sum = round((float) (clone $base)->whereIn('r.status', ['succeeded', 'pending', 'manual'])->sum('r.amount'), 2);
        $rows = $base->orderByDesc('r.created_at')->orderByDesc('r.id')->forPage($page, $per)
            ->get(['r.id', 'r.amount', 'r.reason', 'r.notes', 'r.refund_method', 'r.status', 'r.reopens_balance', 'r.refunded_at',
                'r.created_at', 'r.approver_signed_name', 'p.family_id', 'p.id as payment_id', 'f.family_name',
                'i.invoice_number', 'e.number as ext_number']);
        $tz = \App\Support\AgencyTime::tz($agencyId);
        $refs = \App\Support\RefCode::families($rows->pluck('family_id')->map(fn ($v) => (int) $v)->unique()->values()->all());
        $out = [];
        foreach ($rows as $r) {
            $at = \Illuminate\Support\Carbon::parse($r->refunded_at ?: $r->created_at)->tz($tz);
            $out[] = [
                'id' => (int) $r->id,
                'number' => 'RF-' . str_pad((string) $r->id, 6, '0', STR_PAD_LEFT),
                'date' => $at->format('M j, Y'), 'time' => $at->format('g:i a'), 'sort' => $at->toIso8601String(),
                'family' => (string) $r->family_name, 'family_ref' => $refs[(int) $r->family_id] ?? null,
                'invoice' => (string) ($r->invoice_number ?: $r->ext_number ?: ''),
                'amount' => round((float) $r->amount, 2),
                'via' => \App\Support\RefundVia::describe($r->refund_method),
                'invoice_after' => (int) ($r->reopens_balance ?? 1) ? 'Kept as billed' : 'Taken off the invoice',
                'reason' => trim(\App\Support\RefundVia::reasonLabel($r->reason) . (trim((string) $r->notes) !== '' ? ' — ' . trim((string) $r->notes) : ''), ' —'),
                'approved_by' => (string) ($r->approver_signed_name ?? ''),
                'status' => (string) $r->status,
            ];
        }
        return response()->json(['refunds' => $out, 'total' => $total, 'page' => $page, 'per' => $per, 'sum' => $sum]);
    }

    /**
     * GET /refunds/{id} - one refund in full for the View popup (2026-12-02, Anthony: "where does it show the sign off
     * and signature"): the refund, the original invoice and payment, who approved it (name, signature, when, IP, where)
     * and the last edit (who, why, their signature). Plus what an edit may change.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $this->assertMayRefund($request);
        [$r, $p] = $this->refundAndPayment($request, $id);
        $agencyId = \App\Support\ParentBilling::agencyOfFamily((int) $p->family_id);
        $tz = \App\Support\AgencyTime::tz($agencyId);
        $f = \App\Services\PaymentReceipt::facts((int) $p->id);
        $at = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->tz($tz)->format('M j, Y \a\t g:i a') : null;
        $sig = fn ($v) => is_string($v) && str_starts_with($v, 'data:image/') ? $v : null;
        $others = (float) DB::table('payment_refunds')->where('payment_id', $p->id)->where('id', '!=', $r->id)
            ->whereIn('status', ['succeeded', 'pending', 'manual'])->sum('amount');
        $processor = in_array((string) $r->refund_method, ['stripe', 'helcim'], true);
        $editor = $r->edited_by_id ? DB::table('users')->where('id', $r->edited_by_id)->value(DB::raw("TRIM(CONCAT(first_name, ' ', last_name))")) : null;
        return response()->json([
            'id' => (int) $r->id,
            'number' => 'RF-' . str_pad((string) $r->id, 6, '0', STR_PAD_LEFT),
            'amount' => round((float) $r->amount, 2),
            'date' => $at($r->refunded_at ?: $r->created_at),
            'status' => (string) $r->status,
            'via' => \App\Support\RefundVia::describe($r->refund_method),
            'refund_method' => (string) $r->refund_method,
            'reopens_balance' => (bool) ($r->reopens_balance ?? 1),
            'invoice_after' => (int) ($r->reopens_balance ?? 1) ? 'Kept as billed' : 'Taken off the invoice',
            'reason_code' => (string) $r->reason,
            'reason' => \App\Support\RefundVia::reasonLabel($r->reason),
            'notes' => (string) ($r->notes ?? ''),
            'family' => $f['family'] ?? '',
            'original' => [
                'invoice' => $f['number'] ?? '',
                'has_invoice' => (bool) ($p->invoice_id || $p->external_invoice_id),
                'payment' => $f ? $f['amount'] . ' on ' . $f['when'] . ' (' . $f['method'] . ')' : '',
                'receipt' => $f['receipt_no'] ?? '',
            ],
            'approval' => [
                'name' => (string) ($r->approver_signed_name ?? ''),
                'stamp' => \App\Support\SignatureStamp::lines($r->approver_signed_at, $r->approver_signature_ip, $r->approver_signature_location, $agencyId)['lines'] ?? [],
                'signature' => $sig($r->approver_signature_data ?? null),
            ],
            'edit' => $r->edited_at ? [
                'by' => (string) ($editor ?: ''),
                'name' => (string) ($r->edit_signed_name ?? ''),
                'at' => $at($r->edited_at),
                'note' => (string) ($r->edit_note ?? ''),
                'stamp' => \App\Support\SignatureStamp::lines($r->edited_at, $r->edit_signature_ip, $r->edit_signature_location, $agencyId)['lines'] ?? [],
                'signature' => $sig($r->edit_signature_data ?? null),
            ] : null,
            // What an edit may change: money that went back through the card processor stays as the processor did it.
            'can_change_money' => ! $processor && (string) $r->status !== 'failed',
            'max_amount' => round(max(0.0, (float) $p->amount - $others), 2),
            'refund_methods' => array_values(array_filter(\App\Support\RefundVia::options($agencyId, $p), fn ($o) => $o['value'] !== 'original')),
            // Who "Email receipt again" sends to when the family is ticked.
            'receipt_to' => array_map(fn ($g) => ['name' => trim((string) (($g['name'] ?? '') ?: ($g['first_name'] ?? ''))), 'email' => (string) $g['email']],
                \App\Support\PaidMail::refundFamily($p)),
        ]);
    }

    /**
     * PATCH /refunds/{id} - correct a refund. The reason, notes and what happens to the invoice can always change; the
     * amount and how it is paid only when the centre pays it (not a card refund the processor already made). Needs a
     * note saying why and the editor's own name and signature; the original approval is kept. The invoice is
     * re-balanced; the family is emailed the updated refund only when asked.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->assertMayRefund($request);
        [$r, $p] = $this->refundAndPayment($request, $id);
        $d = $request->validate([
            'amount' => 'nullable|numeric|min:0.01',
            'refund_via' => 'nullable|in:interac,cheque,cash,bank_transfer,other',
            'balance' => 'nullable|in:reopen,reduce',
            'reason' => 'nullable|string|max:200',
            'notes' => 'nullable|string|max:1000',
            'edit_note' => 'required|string|min:3|max:500',
            'signature' => 'required|string|max:400000',
            'signed_name' => 'required|string|min:2|max:160',
            'notify' => 'nullable|boolean',
        ]);
        abort_unless(str_starts_with($d['signature'], 'data:image/'), 422, 'The signature was not captured. Please sign in the box and try again.');
        abort_if((string) $r->status === 'failed', 422, 'A failed refund cannot be edited.');
        $processor = in_array((string) $r->refund_method, ['stripe', 'helcim'], true);
        $agencyId = \App\Support\ParentBilling::agencyOfFamily((int) $p->family_id);

        $set = [];
        if (isset($d['amount']) && abs((float) $d['amount'] - (float) $r->amount) >= 0.005) {
            abort_if($processor, 422, 'This refund went back to the card through the processor, so its amount cannot be changed here.');
            $others = (float) DB::table('payment_refunds')->where('payment_id', $p->id)->where('id', '!=', $r->id)
                ->whereIn('status', ['succeeded', 'pending', 'manual'])->sum('amount');
            $max = round((float) $p->amount - $others, 2);
            abort_if((float) $d['amount'] > $max + 0.005, 422, 'At most $' . number_format($max, 2) . ' of this payment can be refunded.');
            $set['amount'] = round((float) $d['amount'], 2);
        }
        if (! empty($d['refund_via']) && $d['refund_via'] !== (string) $r->refund_method) {
            abort_if($processor, 422, 'This refund already went back to the card, so how it was paid cannot be changed.');
            abort_unless(\App\Support\RefundVia::allowed($agencyId, $p, $d['refund_via']), 422, 'That way of paying the refund is not available for this agency.');
            $set['refund_method'] = $d['refund_via'];
        }
        if (! empty($d['balance'])) $set['reopens_balance'] = $d['balance'] === 'reduce' ? 0 : 1;
        if ($request->has('reason')) $set['reason'] = $d['reason'] ?? null;
        if ($request->has('notes')) $set['notes'] = $d['notes'] ?? null;
        $stamp = \App\Support\SignatureStamp::capture($request);
        DB::table('payment_refunds')->where('id', $r->id)->update($set + [
            'edited_by_id' => $request->user()->id, 'edited_at' => now(), 'edit_note' => trim($d['edit_note']),
            'edit_signature_data' => $d['signature'], 'edit_signed_name' => trim($d['signed_name']),
            'edit_signature_ip' => $request->ip(), 'edit_signature_location' => $stamp['location'] ?? null,
            'updated_at' => now(),
        ]);
        $this->rebalanceInvoice($p);

        $sent = [];
        if (! empty($d['notify'])) {
            $n = DB::table('payment_refunds')->where('id', $r->id)->first();
            $why = trim(\App\Support\RefundVia::reasonLabel($n->reason) . (trim((string) $n->notes) !== '' ? ' — ' . trim((string) $n->notes) : ''), ' —');
            $sent = \App\Support\PaidMail::refunded((int) $p->id, (float) $n->amount, $why !== '' ? $why : null, (string) $n->status, null, null, (int) $n->id);
        }
        return response()->json(['ok' => true, 'emailed' => count($sent)]);
    }

    /**
     * POST /refunds/{id}/resend - email the refund receipt again (2026-12-02, Anthony: "kebab add email refund receipt
     * again option to send to parent and use a popup to allow to add any other emails or notes"). The same email as the
     * refund (receipt + updated invoice attached), "Copy:" in the subject: to the family when ticked, and to each other
     * address typed in, with an optional note. A test agency sends nothing.
     */
    public function resend(Request $request, int $id): JsonResponse
    {
        $this->assertMayRefund($request);
        [$r, $p] = $this->refundAndPayment($request, $id);
        $d = $request->validate([
            'to_parent' => 'required|boolean',
            'emails' => 'nullable|array|max:10',
            'emails.*' => 'required|string|email:rfc|max:190',
            'note' => 'nullable|string|max:1000',
        ], ['emails.*.email' => '":input" is not an email address.', 'emails.max' => 'Add at most 10 other email addresses.']);
        abort_if((string) $r->status === 'failed', 422, 'This refund failed, so there is no receipt to send.');
        $extra = array_values(array_unique(array_map(fn ($e) => strtolower(trim((string) $e)), $d['emails'] ?? [])));
        abort_unless(! empty($d['to_parent']) || $extra, 422, 'Tick the family or add at least one email address.');
        $agencyId = \App\Support\ParentBilling::agencyOfFamily((int) $p->family_id);
        abort_unless(\App\Support\Suppression::agencyNotificationsEnabled($agencyId), 422, 'Emails are turned off for this agency, so nothing was sent.');
        $family = ! empty($d['to_parent']) ? array_map(fn ($g) => strtolower((string) $g['email']), \App\Support\PaidMail::refundFamily($p)) : [];
        abort_if(! empty($d['to_parent']) && ! $family && ! $extra, 422, 'This family has no email address on file. Add an address under "Other emails".');

        $why = trim(\App\Support\RefundVia::reasonLabel($r->reason) . (trim((string) $r->notes) !== '' ? ' — ' . trim((string) $r->notes) : ''), ' —');
        $sent = \App\Support\PaidMail::refunded((int) $p->id, (float) $r->amount, $why !== '' ? $why : null, (string) $r->status, null, null, (int) $r->id,
            ['resend' => true, 'parent' => ! empty($d['to_parent']), 'extra' => $extra, 'note' => (string) ($d['note'] ?? '')]);
        $to = array_values(array_map(fn ($s) => (string) $s['to'], $sent));
        $wanted = array_values(array_unique(array_merge($family, $extra)));
        $skipped = array_values(array_diff($wanted, array_map('strtolower', $to)));
        abort_unless($to, 422, $skipped ? 'Nothing was sent: ' . implode(', ', $skipped) . ' could not be emailed (an earlier email to it bounced).'
            : 'The receipt could not be sent just now. Please try again.');
        return response()->json(['ok' => true, 'sent_to' => $to, 'skipped' => $skipped]);
    }

    /** GET /refunds/{id}/invoice - the original invoice the refund came off (the payer's own copy for a split share). */
    public function originalInvoice(Request $request, int $id)
    {
        $this->assertMayRefund($request);
        [, $p] = $this->refundAndPayment($request, $id);
        $native = (bool) $p->invoice_id;
        $inv = $native ? DB::table('invoices')->where('id', $p->invoice_id)->first() : DB::table('external_invoices')->where('id', $p->external_invoice_id)->first();
        abort_unless($inv, 404, 'The original invoice is no longer on file.');
        $gid = ($native && $p->payer_guardian_id && \App\Support\BillingSplit::shareFor($inv, (int) $p->payer_guardian_id)) ? (int) $p->payer_guardian_id : null;
        $pdf = \App\Support\PaidMail::invoicePdf($inv, $native ? 'native' : 'external', $gid);
        abort_unless($pdf, 422, 'The invoice could not be made just now. Please try again.');
        $num = (string) ($native ? $inv->invoice_number : $inv->number);
        return response($pdf, 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Invoice ' . \App\Support\PaidMail::fileSafe($num) . '.pdf"', 'Cache-Control' => 'no-store']);
    }

    /** The refund and its payment, after checking this person may see the family. @return array{0:object,1:object} */
    private function refundAndPayment(Request $request, int $id): array
    {
        $r = DB::table('payment_refunds')->where('id', $id)->first();
        abort_unless($r, 404, 'Not found');
        $p = DB::table('payments')->where('id', $r->payment_id)->first();
        abort_unless($p, 404, 'Not found');
        $this->assertAccess($request, (int) $p->family_id);
        return [$r, $p];
    }

    /** GET /refunds/{id}/receipt - the refund receipt PDF (the one the email attaches). */
    public function receipt(Request $request, int $id)
    {
        $this->assertMayRefund($request);
        $fid = (int) DB::table('payment_refunds as r')->join('payments as p', 'p.id', '=', 'r.payment_id')->where('r.id', $id)->value('p.family_id');
        abort_unless($fid, 404, 'Not found');
        $this->assertAccess($request, $fid);
        $doc = \App\Support\PaidMail::refundReceipt($id);
        abort_unless($doc, 422, 'The refund receipt could not be made just now. Please try again.');
        return response($doc['pdf'], 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $doc['name'] . '"', 'Cache-Control' => 'no-store']);
    }

    /* Put the money back on a KiddieTrac invoice from its refunds (create and edit share this; see create). */
    private function rebalanceInvoice(object $payment): void
    {
        if ($payment->invoice_id) {
            $inv = DB::table('invoices')->where('id', $payment->invoice_id)->first();
            if ($inv) {
                $refundedNow = (float) DB::table('payment_refunds')
                    ->join('payments', 'payments.id', '=', 'payment_refunds.payment_id')
                    ->where('payments.invoice_id', $inv->id)
                    ->whereIn('payment_refunds.status', ['succeeded', 'pending', 'manual'])
                    ->sum('payment_refunds.amount');

                $paidGross = (float) DB::table('payments')
                    ->where('invoice_id', $inv->id)
                    ->where('status', 'succeeded')
                    ->sum('amount');

                $netPaid = max(0.0, round($paidGross - $refundedNow, 2));
                $total = (float) $inv->total;
                // A refund "taken off the invoice" (reopens_balance = 0) lowers what is owed by the same amount.
                $takenOff = (float) DB::table('payment_refunds')
                    ->join('payments', 'payments.id', '=', 'payment_refunds.payment_id')
                    ->where('payments.invoice_id', $inv->id)->where('payment_refunds.reopens_balance', 0)
                    ->whereIn('payment_refunds.status', ['succeeded', 'pending', 'manual'])
                    ->sum('payment_refunds.amount');
                $balance = max(0.0, round($total - $netPaid - $takenOff, 2));

                /* NOT `$status` — that already holds the REFUND's status ('manual' or
                   'succeeded'), and overwriting it made the response, the parent's
                   notification wording and the payout offer all read the invoice's
                   status instead of the refund's. */
                $invStatus = $inv->status;
                if (! in_array($invStatus, ['void', 'draft'], true)) {
                    if ($netPaid <= 0.005) {
                        // Fully given back. `refunded` rather than `sent`, so the history
                        // is not silently rewritten into "was never paid".
                        $invStatus = $refundedNow > 0.005 ? 'refunded' : 'sent';
                    } elseif ($balance > 0.005) {
                        $invStatus = 'partial';
                    } else {
                        $invStatus = 'paid';
                    }
                }

                DB::table('invoices')->where('id', $inv->id)->update([
                    'amount_paid' => $netPaid,
                    'balance_due' => $balance,
                    'status' => $invStatus,
                    'updated_at' => now(),
                ]);
            }
        }
    }

    private function assertMayRefund(Request $request): void
    {
        $u = $request->user();
        // In the agency being worked in (2026-11-05): isAgencyAdmin()/isDirector() asked "anywhere".
        abort_unless(
            $u && array_intersect(\App\Support\AgencyRole::names($request), ['agency_admin', 'centre_director', 'platform_admin']),
            403,
            'Only an agency admin or a centre director can approve a refund.'
        );
    }

    /**
     * Every invoice on this account with money against it, and how much of that money
     * can still be handed back.
     *
     * Both kinds. An external invoice usually has no receipt row at all — that is the
     * whole reason $37,904.48 was unrefundable — so its receipt is described from the
     * invoice's own amount_paid and only actually written when a refund is approved.
     */
    public function refundableInvoices(Request $request): JsonResponse
    {
        $this->assertMayRefund($request);

        $userId = (int) $request->query('user_id', 0);
        abort_if($userId <= 0, 422, 'A user is required.');

        $famIds = DB::table('guardians')->where('user_id', $userId)->pluck('family_id')->all();
        if (! $famIds) {
            return response()->json(['invoices' => []]);
        }
        foreach ($famIds as $fid) {
            $this->assertAccess($request, (int) $fid);
        }

        /* What each receipt has already had taken back. 'manual' counts: it is the
           status every non-Stripe refund gets, and leaving it out is how the same money
           could be refunded repeatedly. */
        $refundedByPayment = DB::table('payment_refunds')
            ->whereIn('status', ['succeeded', 'pending', 'manual'])
            ->groupBy('payment_id')->selectRaw('payment_id, SUM(amount) t')
            ->pluck('t', 'payment_id');

        $payments = DB::table('payments')->whereIn('family_id', $famIds)
            ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'succeeded'); })
            ->get(['id', 'invoice_id', 'external_invoice_id', 'amount', 'method', 'paid_at', 'created_at', 'reference_number']);

        $out = [];

        foreach (DB::table('invoices')->whereIn('family_id', $famIds)
            ->whereNotIn('status', ['void', 'draft'])
            ->get(['id', 'invoice_number', 'total', 'amount_paid', 'balance_due', 'status', 'due_at']) as $i) {
            $rec = [];
            foreach ($payments as $p) {
                if ((int) $p->invoice_id !== (int) $i->id) { continue; }
                $already = (float) ($refundedByPayment[$p->id] ?? 0);
                $rec[] = [
                    'payment_id' => (int) $p->id, 'amount' => (float) $p->amount,
                    'refunded' => $already, 'refundable' => max(0.0, round((float) $p->amount - $already, 2)),
                    'method' => $p->method, 'date' => $p->paid_at ?: $p->created_at,
                    'reference' => $p->reference_number, 'exists' => true,
                ];
            }
            if ($rec) {
                $out[] = $this->invoiceCard('native', (int) $i->id, (string) $i->invoice_number,
                    $i, $rec);
            }
        }

        foreach (DB::table('external_invoices')->whereIn('family_id', $famIds)
            ->whereNotIn('status', ['void', 'voided', 'cancelled'])
            ->where('amount_paid', '>', 0)
            ->get(['id', 'number', 'total', 'amount_paid', 'balance_due', 'status', 'due_at', 'source_label']) as $i) {
            $existing = null;
            foreach ($payments as $p) {
                if ((int) $p->external_invoice_id === (int) $i->id) { $existing = $p; break; }
            }
            if ($existing) {
                $already = (float) ($refundedByPayment[$existing->id] ?? 0);
                $rec = [[
                    'payment_id' => (int) $existing->id, 'amount' => (float) $existing->amount,
                    'refunded' => $already, 'refundable' => max(0.0, round((float) $existing->amount - $already, 2)),
                    'method' => $existing->method, 'date' => $existing->paid_at ?: $existing->created_at,
                    'reference' => $existing->reference_number, 'exists' => true,
                ]];
            } else {
                /* No receipt row yet — it is written only if a refund is actually
                   approved, so nothing is invented for the 227 invoices nobody touches. */
                $rec = [[
                    'payment_id' => null, 'amount' => (float) $i->amount_paid,
                    'refunded' => 0.0, 'refundable' => round((float) $i->amount_paid, 2),
                    'method' => 'external', 'date' => null,
                    'reference' => $i->number, 'exists' => false,
                ]];
            }
            $out[] = $this->invoiceCard('external', (int) $i->id,
                (string) ($i->number ?: ('#' . $i->id)), $i, $rec);
        }

        // How each can be paid back (RefundVia): an integrated invoice's money only ever goes back the agency's ways.
        $rvAgency = \App\Support\ParentBilling::agencyOfFamily((int) $famIds[0]);
        foreach ($out as &$card) {
            $pid = $card['receipts'][0]['payment_id'] ?? null;
            $card['refund_methods'] = \App\Support\RefundVia::options($rvAgency, $pid ? DB::table('payments')->where('id', $pid)->first() : null);
        }
        unset($card);
        usort($out, fn ($a, $b) => strcmp((string) $b['due_at'], (string) $a['due_at']));

        return response()->json(['invoices' => array_values(array_filter(
            $out, fn ($c) => $c['refundable'] > 0.005
        ))]);
    }

    /** One invoice as the refund picker needs it. */
    private function invoiceCard(string $kind, int $id, string $number, object $i, array $receipts): array
    {
        $refundable = 0.0;
        foreach ($receipts as $r) { $refundable += (float) $r['refundable']; }

        return [
            'kind' => $kind, 'id' => $id, 'number' => $number,
            'total' => (float) $i->total,
            'paid' => (float) ($i->amount_paid ?? 0),
            'balance_due' => (float) ($i->balance_due ?? 0),
            'status' => (string) $i->status,
            'due_at' => $i->due_at,
            'source' => $kind === 'external' ? ($i->source_label ?? 'iLearn') : 'KiddieTrac',
            'receipts' => $receipts,
            'refundable' => round($refundable, 2),
        ];
    }

    /**
     * Find invoices by the number printed on them.
     *
     * Returns EVERY match, never the first: 'PINVO-05082026' belongs to eleven different
     * families, and picking one for the user would offer to refund a stranger. Exact
     * matches first; if none, a contains-search so a partial number still finds it.
     */
    public function lookupInvoice(Request $request): JsonResponse
    {
        $this->assertMayRefund($request);

        $q = trim((string) $request->query('number', ''));
        abort_if($q === '', 422, 'Enter an invoice number to look up.');
        abort_if(mb_strlen($q) > 80, 422, 'That does not look like an invoice number.');

        $centreIds = $this->visibleCentreIds($request) ?: [0];

        /* What each receipt has already had taken back. 'manual' counts — it is the
           status every non-Stripe refund gets. */
        $refundedByPayment = DB::table('payment_refunds')
            ->whereIn('status', ['succeeded', 'pending', 'manual'])
            ->groupBy('payment_id')->selectRaw('payment_id, SUM(amount) t')
            ->pluck('t', 'payment_id');

        $out = [];

        // ── external invoices ────────────────────────────────────────────────
        $ext = DB::table('external_invoices as e')
            ->join('families as f', 'f.id', '=', 'e.family_id')
            ->whereIn('f.centre_id', $centreIds)
            ->whereNotIn('e.status', ['void', 'voided', 'cancelled'])
            ->where(fn ($w) => $w->whereRaw('LOWER(e.number) = ?', [mb_strtolower($q)])
                                 ->orWhere('e.number', 'like', '%' . $q . '%'))
            ->orderByRaw('CASE WHEN LOWER(e.number) = ? THEN 0 ELSE 1 END', [mb_strtolower($q)])
            ->limit(25)
            ->get(['e.id', 'e.number', 'e.total', 'e.amount_paid', 'e.balance_due', 'e.status',
                   'e.due_at', 'e.source_label', 'f.family_name']);

        foreach ($ext as $e) {
            $existing = DB::table('payments')->where('external_invoice_id', $e->id)->first(['id', 'amount']);
            $already = $existing ? (float) ($refundedByPayment[$existing->id] ?? 0) : 0.0;
            $received = $existing ? (float) $existing->amount : (float) $e->amount_paid;
            $out[] = [
                'kind' => 'external',
                'id' => (int) $e->id,
                'payment_id' => $existing ? (int) $existing->id : null,
                'number' => (string) ($e->number ?: ('#' . $e->id)),
                'family_name' => $e->family_name,
                'total' => (float) $e->total,
                'amount' => $received,
                'refunded' => $already,
                'refundable' => max(0.0, round($received - $already, 2)),
                'status' => (string) $e->status,
                'date' => $e->due_at,
                'method' => $e->source_label ?: 'iLearn',
            ];
        }

        // ── native invoices ──────────────────────────────────────────────────
        $nat = DB::table('invoices as i')
            ->join('families as f', 'f.id', '=', 'i.family_id')
            ->whereIn('f.centre_id', $centreIds)
            ->whereNotIn('i.status', ['void', 'draft'])
            ->where(fn ($w) => $w->whereRaw('LOWER(i.invoice_number) = ?', [mb_strtolower($q)])
                                 ->orWhere('i.invoice_number', 'like', '%' . $q . '%'))
            ->limit(25)
            ->get(['i.id', 'i.invoice_number', 'i.total', 'i.amount_paid', 'i.balance_due',
                   'i.status', 'i.due_at', 'f.family_name']);

        foreach ($nat as $i) {
            /* A native invoice can have several receipts; the refund comes off ONE of
               them, so the one with the most left is offered and the rest are named. */
            $best = null; $bestLeft = 0.0; $left = 0.0;
            foreach (DB::table('payments')->where('invoice_id', $i->id)
                ->where('status', 'succeeded')->get(['id', 'amount']) as $pay) {
                $done = (float) ($refundedByPayment[$pay->id] ?? 0);
                $rem = round((float) $pay->amount - $done, 2);
                $left += max(0.0, $rem);
                if ($rem > $bestLeft) { $bestLeft = $rem; $best = $pay; }
            }
            $out[] = [
                'kind' => 'native',
                'id' => (int) $i->id,
                'payment_id' => $best ? (int) $best->id : null,
                'number' => (string) $i->invoice_number,
                'family_name' => $i->family_name,
                'total' => (float) $i->total,
                'amount' => (float) ($i->amount_paid ?? 0),
                'refunded' => 0.0,
                'refundable' => round($bestLeft, 2),
                'status' => (string) $i->status,
                'date' => $i->due_at,
                'method' => 'KiddieTrac',
            ];
        }

        /* Nothing refundable is still a MATCH, and says why — "that invoice has no money
           on it" is a useful answer, whereas "not found" for a number the person is
           reading off a page is not. */
        $rvAgency = $this->resolveAgencyId($request);
        foreach ($out as &$m) {
            $m['refund_methods'] = \App\Support\RefundVia::options($rvAgency, ! empty($m['payment_id']) ? DB::table('payments')->where('id', $m['payment_id'])->first() : null);
            $m['reason'] = $m['refundable'] > 0.005 ? null
                : (($m['amount'] ?? 0) > 0.005
                    ? 'Everything received against this invoice has already been refunded.'
                    : 'Nothing has been received against this invoice yet.');
        }
        unset($m);

        return response()->json(['query' => $q, 'matches' => array_values($out)]);
    }

    /**
     * Refund against a chosen invoice.
     *
     * Resolves the receipt the money actually arrived on — writing one for an external
     * invoice that has never had one — and then hands off to create(), so a refund
     * started from an invoice goes through exactly the same guards, write-back,
     * notification and audit as one started from a payment. There is one refund path,
     * not two.
     */
    public function createForInvoice(Request $request): JsonResponse
    {
        $this->assertMayRefund($request);

        $data = $request->validate([
            'kind' => 'required|in:native,external',
            'invoice_id' => 'required|integer',
            'amount' => 'required|numeric|min:0.01',
            'payment_id' => 'nullable|integer',
            'reason' => 'nullable|string|max:200',
            'notes' => 'nullable|string|max:1000',
            'signature' => 'required|string|max:400000',
            'signed_name' => 'required|string|max:160',
        ]);

        $paymentId = $data['payment_id'] ?? null;

        if ($data['kind'] === 'external') {
            $inv = DB::table('external_invoices')->where('id', $data['invoice_id'])->first();
            abort_unless($inv, 404, 'That invoice no longer exists.');
            $this->assertAccess($request, (int) $inv->family_id);

            $existing = DB::table('payments')->where('external_invoice_id', $inv->id)->first();
            if ($existing) {
                $paymentId = (int) $existing->id;
            } else {
                abort_if(
                    (float) $inv->amount_paid <= 0.005,
                    422,
                    'Nothing has been received against this invoice, so there is nothing to refund.'
                );

                /* THE RECEIPT THIS MONEY NEVER HAD.

                   Written now rather than backfilled across 227 rows, and pointed at the
                   external invoice through its own column — never through invoice_id,
                   which is a foreign key to a DIFFERENT table whose ids overlap these
                   (native 9..64, external 2..464), so #22 there is somebody else's
                   invoice entirely. */
                $paymentId = (int) DB::table('payments')->insertGetId([
                    'invoice_id' => null,
                    'external_invoice_id' => (int) $inv->id,
                    'family_id' => (int) $inv->family_id,
                    'amount' => (float) $inv->amount_paid,
                    'method' => 'manual',
                    'status' => 'succeeded',
                    'reference_number' => $inv->number,
                    'paid_at' => $inv->external_updated_at ?: $inv->due_at ?: now(),
                    'notes' => 'Receipt recorded from ' . ($inv->source_label ?: 'the integration')
                        . ' so this invoice could be refunded. The money was received at source.',
                    'recorded_by_id' => $request->user()->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                \App\Support\Audit::write([
                    'user_id' => $request->user()->id,
                    'agency_id' => $this->resolveAgencyId($request),
                    'action' => 'payment.receipt_recorded',
                    'entity_type' => 'payment',
                    'entity_id' => $paymentId,
                    'payload' => json_encode([
                        'summary' => 'Recorded the $' . number_format((float) $inv->amount_paid, 2)
                            . ' receipt already held against ' . ($inv->number ?: ('external invoice #' . $inv->id))
                            . ', so it could be refunded',
                        'external_invoice_id' => (int) $inv->id,
                        'family_id' => (int) $inv->family_id,
                        'amount' => (float) $inv->amount_paid,
                    ]),
                ]);
            }
        } else {
            $inv = DB::table('invoices')->where('id', $data['invoice_id'])->first();
            abort_unless($inv, 404, 'That invoice no longer exists.');
            $this->assertAccess($request, (int) $inv->family_id);

            if (! $paymentId) {
                /* No receipt named, so use the one with the most left on it. Refunding
                   more than a single receipt holds is refused with the real figure
                   rather than silently split across receipts, which would produce refund
                   records nobody asked for. */
                $best = null; $bestLeft = 0.0;
                foreach (DB::table('payments')->where('invoice_id', $inv->id)
                    ->where('status', 'succeeded')->get(['id', 'amount']) as $p) {
                    $done = (float) DB::table('payment_refunds')->where('payment_id', $p->id)
                        ->whereIn('status', ['succeeded', 'pending', 'manual'])->sum('amount');
                    $left = round((float) $p->amount - $done, 2);
                    if ($left > $bestLeft) { $bestLeft = $left; $best = $p; }
                }
                abort_unless($best, 422, 'No payment on this invoice has anything left to refund.');
                $paymentId = (int) $best->id;
            }
        }

        $request->merge(['payment_id' => $paymentId]);

        return $this->create($request);
    }

    private function assertAccess(Request $request, int $familyId): void
    {
        // SECURITY (v22p96): the prior check accepted ANY active staff role on the
        // platform, so a director/admin of agency A — or a switched platform_admin —
        // could refund agency B's payments. Now must be staff of THIS family's
        // centre (or a platform_admin scoped to its agency). Route middleware
        // already keeps guardians off the refund-create action.
        abort_unless($this->canAccessFamilyScoped($request, $familyId), 403);
        /* ...as STAFF, and a director only at their own centres (2026-11-05 leak sweep).
           canAccessFamilyScoped() also says yes to the family's own parent and to any role at the
           centre, so a director elsewhere who was an educator here - or a director refunding their
           own family as its parent - passed. */
        $agencyId = (int) $this->resolveAgencyId($request);
        $famCentre = (int) DB::table('families')->where('id', $familyId)->value('centre_id');
        $famAgency = (int) DB::table('centres')->where('id', $famCentre)->value('agency_id');
        abort_unless($agencyId > 0 && $famAgency === $agencyId
            && \App\Support\CentreScope::canWrite(\App\Support\CentreScope::ids($request, $agencyId), $famCentre), 403);
    }
}
