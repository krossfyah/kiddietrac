<?php

namespace App\Http\Controllers\Api;

use App\Http\Concerns\ResolvesCentreContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One ledger per ACCOUNT, whoever they are.
 *
 * The finance screens each answered a different half of the question. Accounting
 * showed invoices owed BY families; Payroll showed money paid TO staff; a family
 * ledger existed but only for families. Nobody could sit down and ask "what is the
 * financial position of this person, whatever their role" — which is the question an
 * accountant actually asks, and the one that spans both directions.
 *
 * So: every account the agency has, with what they owe and what they were paid, and a
 * per-account statement behind it.
 *
 * THE TWO DIRECTIONS ARE ATTACHED DIFFERENTLY, which is the whole reason this needs
 * its own controller rather than another view over invoices:
 *
 *   owed to the agency  -> attached to a FAMILY (invoices, external_invoices,
 *                          payments, payment_refunds)
 *   paid by the agency  -> attached to a USER   (payroll_documents, payee_invoices)
 *
 * A person can be both. A parent who also works here has receivables through their
 * family and payables through their user id, and until now those lived on screens
 * that never met. The ledger keys on the USER and reaches sideways to the family.
 *
 * SCOPE. Agency-scoped through resolveAgencyId() like every other finance endpoint,
 * and restricted to agency_admin / platform_admin rather than the wider finance group
 * — this exposes what every colleague is paid, which a centre director has no reason
 * to see.
 */
class AccountLedgerController extends Controller
{
    use ResolvesCentreContext;

    private const ROLE_LABELS = [
        'guardian' => 'Parent', 'educator' => 'Educator', 'centre_director' => 'Director',
        'agency_admin' => 'Admin', 'platform_admin' => 'Platform admin',
        'home_visitor' => 'Home visitor', 'auditor' => 'Auditor', 'sales_rep' => 'Sales',
    ];

    /** Money that is still owed — everything except settled or cancelled. */
    /** A void was issued and then withdrawn: no balance, no revenue, still history. */
    private function isVoid(?string $status): bool
    {
        return in_array(strtolower(trim((string) $status)), ['void', 'cancelled', 'canceled', 'deleted'], true);
    }

    private function isOpen(?string $status): bool
    {
        return ! in_array(strtolower((string) $status), ['paid', 'void', 'cancelled', 'refunded'], true);
    }

    /**
     * GET /admin/account-ledgers — every account, with both sides of its position.
     */
    public function index(Request $request): JsonResponse
    {
        $agencyId = (int) $this->resolveAgencyId($request);
        if (! $agencyId) {
            return response()->json(['accounts' => [], 'totals' => [], 'meta' => ['page' => 1, 'pages' => 1, 'total' => 0]]);
        }

        /* A director sees only their own centres' accounts (2026-11-05 leak sweep): the list was the whole agency,
           every family's balance and every staff member's pay, for a director of one centre. Admins unchanged. */
        $ledgerScope = \App\Support\CentreScope::ids($request, $agencyId);
        $centreIds = DB::table('centres')->where('agency_id', $agencyId)
            ->when($ledgerScope !== null, fn ($q) => $q->whereIn('id', $ledgerScope ?: [0]))->pluck('id');

        /* Who belongs to this agency. Two routes in, because they are recorded
           differently: staff carry agency_id on the role assignment, while a guardian
           may only be reachable through their family's centre. Taking one and not the
           other is how an account goes missing from a finance list. */
        $byRole = DB::table('role_assignments')->where('agency_id', $agencyId)
            ->when($ledgerScope !== null, fn ($q) => $q->whereIn('role', \App\Support\Visibility::STAFF_ROLES)->whereIn('centre_id', $ledgerScope ?: [0]))
            ->where('active', 1)->pluck('user_id');
        $byFamily = DB::table('guardians as g')->join('families as f', 'f.id', '=', 'g.family_id')
            ->whereIn('f.centre_id', $centreIds)->pluck('g.user_id');
        $userIds = $byRole->merge($byFamily)->unique()->values();

        if ($userIds->isEmpty()) {
            return response()->json(['accounts' => [], 'totals' => [], 'meta' => ['page' => 1, 'pages' => 1, 'total' => 0]]);
        }

        // ── roles, one query ────────────────────────────────────────────────
        $roles = [];
        foreach (DB::table('role_assignments')->whereIn('user_id', $userIds)->where('active', 1)
            ->get(['user_id', 'role']) as $r) {
            $roles[(int) $r->user_id][self::ROLE_LABELS[$r->role] ?? ucfirst(str_replace('_', ' ', $r->role))] = true;
        }

        /* Which family each user is a guardian of — WITHIN THIS AGENCY.
           Joined through families.centre_id rather than taken from guardians alone: a
           person can hold a role here and be a parent somewhere else entirely, and
           without this their other agency's money lands in these books. It did — a
           demo family at agency 6 was contributing $1,610 to iLearn's totals. */
        $famOf = [];
        foreach (DB::table('guardians as g')->join('families as f', 'f.id', '=', 'g.family_id')
            ->whereIn('g.user_id', $userIds)->whereIn('f.centre_id', $centreIds)
            ->get(['g.user_id', 'g.family_id']) as $g) {
            $famOf[(int) $g->user_id][] = (int) $g->family_id;
        }
        $allFamilyIds = collect($famOf)->flatten()->unique()->values()->all() ?: [0];

        /* ── RECEIVABLE, per family ──────────────────────────────────────────
           Computed by exactly the rules the statement uses, because opening a
           statement from this list must not change the numbers:

             billed       live invoices only — a void was issued and then withdrawn,
                          and was never revenue
             voided       its own figure, because 53 missing invoice numbers look
                          like a bug and counting them would invent revenue
             outstanding  what each invoice still owes (stillDue)
             collected    what it no longer owes — NOT amount_paid, which 35 invoices
                          here leave at 0 while marked paid at source, money that
                          then showed as neither outstanding nor collected

           So the four figures tie: billed − outstanding = collected. */
        $billed = []; $paidIn = []; $outstanding = []; $voided = [];

        foreach (DB::table('invoices')->whereIn('family_id', $allFamilyIds)
            ->get(['family_id', 'total', 'amount_paid', 'balance_due', 'status']) as $r) {
            $fid = (int) $r->family_id;
            if ($this->isVoid($r->status)) { $voided[$fid] = ($voided[$fid] ?? 0) + (float) $r->total; continue; }
            $due = $this->stillDue($r);
            $billed[$fid] = ($billed[$fid] ?? 0) + (float) $r->total;
            $outstanding[$fid] = ($outstanding[$fid] ?? 0) + $due;
            $paidIn[$fid] = ($paidIn[$fid] ?? 0) + ((float) $r->total - $due);
        }
        foreach (DB::table('external_invoices')->whereIn('family_id', $allFamilyIds)
            ->get(['family_id', 'total', 'amount_paid', 'balance_due', 'status']) as $r) {
            $fid = (int) $r->family_id;
            if ($this->isVoid($r->status)) { $voided[$fid] = ($voided[$fid] ?? 0) + (float) $r->total; continue; }
            $due = $this->stillDue($r);
            $billed[$fid] = ($billed[$fid] ?? 0) + (float) $r->total;
            $outstanding[$fid] = ($outstanding[$fid] ?? 0) + $due;
            $paidIn[$fid] = ($paidIn[$fid] ?? 0) + ((float) $r->total - $due);
        }

        /* A refund is money handed back, so it un-collects: the family paid it, the
           agency returned it, and the position is as if it had never been settled. */
        foreach (DB::table('payment_refunds as pr')->join('payments as p', 'p.id', '=', 'pr.payment_id')
            ->whereIn('p.family_id', $allFamilyIds)
            ->whereNotIn(DB::raw('LOWER(pr.status)'), ['failed', 'cancelled', 'void'])
            ->get(['p.family_id', 'pr.amount', 'pr.reopens_balance']) as $r) {
            $fid = (int) $r->family_id;
            $paidIn[$fid] = ($paidIn[$fid] ?? 0) - (float) $r->amount;
            if ($r->reopens_balance) $outstanding[$fid] = ($outstanding[$fid] ?? 0) + (float) $r->amount;   // not when taken off the invoice
        }

        // ── PAYABLE, per user, two queries ──────────────────────────────────
        $paidOut = []; $payslips = [];
        foreach (DB::table('payroll_documents')->whereIn('user_id', $userIds)
            ->where('agency_id', $agencyId)->get(['user_id', 'net']) as $r) {
            $uid = (int) $r->user_id;
            $paidOut[$uid] = ($paidOut[$uid] ?? 0) + (float) $r->net;
            $payslips[$uid] = ($payslips[$uid] ?? 0) + 1;
        }
        foreach (DB::table('payee_invoices')->whereIn('payee_user_id', $userIds)
            ->where('agency_id', $agencyId)->get(['payee_user_id', 'amount']) as $r) {
            $uid = (int) $r->payee_user_id;
            $paidOut[$uid] = ($paidOut[$uid] ?? 0) + (float) $r->amount;
        }

        // ── assemble ────────────────────────────────────────────────────────
        $agencyName = DB::table('agencies')->where('id', $agencyId)->value('name');
        $rows = [];
        foreach (DB::table('users')->whereIn('id', $userIds)
            ->get(['id', 'first_name', 'last_name', 'email', 'status']) as $u) {
            $uid = (int) $u->id;
            $fams = $famOf[$uid] ?? [];
            $b = $p = $o = $v = 0.0;
            foreach ($fams as $fid) {
                $b += $billed[$fid] ?? 0; $p += $paidIn[$fid] ?? 0;
                $o += $outstanding[$fid] ?? 0; $v += $voided[$fid] ?? 0;
            }
            $rows[] = [
                'user_id'     => $uid,
                'name'        => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: '(no name)',
                'email'       => $u->email,
                'account'     => $u->status,
                'agency_id'   => $agencyId,
                'agency'      => $agencyName,
                'roles'       => array_keys($roles[$uid] ?? []),
                'family_ids'  => $fams,
                'billed'      => round($b, 2),
                'paid'        => round($p, 2),
                'outstanding' => round($o, 2),
                'voided'      => round($v, 2),
                'paid_out'    => round($paidOut[$uid] ?? 0, 2),
                'payslips'    => (int) ($payslips[$uid] ?? 0),
            ];
        }

        /* PEOPLE THE AGENCY PAYS WHO HAVE NO LOGIN.

           8 payroll documents here carry no user_id — Muib Khan Cpa, Raj Malhi, Snf
           Accounting and one of Lloydene King's — worth $10,780.86, which is exactly
           what the totals were short. They are contractors: paid by the agency, with
           no account to attach it to. Dropping them silently made the ledger disagree
           with payroll for no visible reason.

           Listed by payee name, with no user id, so the money is on the page and in
           the totals. No drill-through, because there is no account to drill into —
           the row says so rather than pretending otherwise. */
        foreach (DB::table('payroll_documents')->where('agency_id', $agencyId)->whereNull('user_id')
            ->select('payee_name', DB::raw('SUM(net) as net'), DB::raw('COUNT(*) as n'))
            ->groupBy('payee_name')->get() as $r) {
            $rows[] = [
                'user_id'     => null,
                'name'        => $r->payee_name ?: '(unnamed payee)',
                'email'       => null,
                'account'     => 'no account',
                'agency_id'   => $agencyId,
                'agency'      => $agencyName,
                'roles'       => ['Contractor'],
                'family_ids'  => [],
                'billed'      => 0.0, 'paid' => 0.0, 'outstanding' => 0.0, 'voided' => 0.0,
                'paid_out'    => round((float) $r->net, 2),
                'payslips'    => (int) $r->n,
            ];
        }

        // ── filter ──────────────────────────────────────────────────────────
        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = array_values(array_filter($rows, fn ($r) => str_contains(mb_strtolower($r['name']), $needle)
                || str_contains(mb_strtolower((string) $r['email']), $needle)));
        }
        if ($role = trim((string) $request->query('role', ''))) {
            $rows = array_values(array_filter($rows, fn ($r) => in_array($role, $r['roles'], true)));
        }
        if ($request->query('only') === 'owing') {
            $rows = array_values(array_filter($rows, fn ($r) => $r['outstanding'] > 0.005));
        }
        if ($request->query('only') === 'paid_out') {
            $rows = array_values(array_filter($rows, fn ($r) => $r['paid_out'] > 0.005));
        }

        // ── sort ────────────────────────────────────────────────────────────
        $sort = (string) $request->query('sort', 'name');
        $dir  = strtolower((string) $request->query('dir', 'asc')) === 'desc' ? -1 : 1;
        usort($rows, function ($a, $b) use ($sort, $dir) {
            $x = $a[$sort] ?? null; $y = $b[$sort] ?? null;
            if (is_numeric($x) && is_numeric($y)) { return $dir * (($x <=> $y)); }

            return $dir * strcasecmp((string) (is_array($x) ? implode(',', $x) : $x),
                                     (string) (is_array($y) ? implode(',', $y) : $y));
        });

        $total = count($rows);
        $perPage = max(1, min(200, (int) $request->query('per_page', 25)));
        $page = max(1, (int) $request->query('page', 1));

        /* Totals are summed once per FAMILY, not once per account.

           A family with two guardians appears on two rows, each correctly showing what
           that family owes — but adding the rows up counts it twice. Five families here
           have two guardians, worth $6,437.76 of phantom debt in the agency total. The
           per-account figures were never wrong; only the sum over them was. */
        $seenFams = [];
        foreach ($rows as $r) { foreach ($r['family_ids'] as $fid) { $seenFams[$fid] = true; } }
        $famKeys = array_keys($seenFams);
        $sumBilled = $sumPaid = $sumOut = $sumVoid = 0.0;
        foreach ($famKeys as $fid) {
            $sumBilled += $billed[$fid] ?? 0;
            $sumPaid   += $paidIn[$fid] ?? 0;
            $sumOut     += $outstanding[$fid] ?? 0;
            $sumVoid   += $voided[$fid] ?? 0;
        }

        return response()->json([
            'accounts' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'totals'   => [
                'accounts'    => $total,
                'billed'      => round($sumBilled, 2),
                'paid'        => round($sumPaid, 2),
                'outstanding' => round($sumOut, 2),
                'voided'      => round($sumVoid, 2),
                'paid_out'    => round(array_sum(array_column($rows, 'paid_out')), 2),
            ],
            'roles' => array_values(array_unique(collect($rows)->pluck('roles')->flatten()->all())),
            'meta'  => ['page' => $page, 'per_page' => $perPage, 'total' => $total,
                        'pages' => max(1, (int) ceil($total / $perPage))],
        ]);
    }

    /**
     * GET /admin/account-ledgers/{userId} — the statement behind one account.
     *
     * Both directions on one running balance, oldest first: a debit is money the
     * account owes the agency, a credit is money that settled it. Payroll appears as
     * its own kind rather than being netted against fees — an educator's pay is not a
     * credit against their child's invoice, and showing it as one would be wrong in
     * every direction that matters.
     */
    public function show(Request $request, int $userId): JsonResponse
    {
        $agencyId = (int) $this->resolveAgencyId($request);
        abort_unless($agencyId, 403);

        $w = $this->window($request);

        return response()->json($this->statement($agencyId, $userId, $w['from'], $w['to'], \App\Support\CentreScope::ids($request, $agencyId)));
    }

    /**
     * The requested statement window, or nulls for all time.
     *
     * Dates only — a statement period is a range of DAYS, and accepting a time here
     * would invite the timezone confusion the rest of this file works to avoid. Given
     * backwards, they are swapped rather than returning an empty document.
     */
    private function window(Request $request): array
    {
        $v = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to'   => 'nullable|date_format:Y-m-d',
        ]);
        $from = $v['from'] ?? null;
        $to   = $v['to'] ?? null;
        if ($from && $to && $from > $to) { [$from, $to] = [$to, $from]; }

        return ['from' => $from, 'to' => $to];
    }

    /**
     * GET /admin/account-ledgers/{userId}/statement.pdf — the same statement, as the
     * document that gets attached to the email. Inline so the browser can preview it;
     * the screen asks for it as a blob and saves it under a real filename.
     */
    public function statementPdf(Request $request, int $userId)
    {
        $agencyId = (int) $this->resolveAgencyId($request);
        abort_unless($agencyId, 403);

        $w = $this->window($request);
        $st = $this->statement($agencyId, $userId, $w['from'], $w['to'], \App\Support\CentreScope::ids($request, $agencyId));
        $pdf = app(\App\Services\AccountStatementPdf::class);

        return response($pdf->render($st), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $pdf->filename($st) . '"',
        ]);
    }

    /* ═══════════════════════════════════════════════════════════════════════
       THE STATEMENT.

       Everything recorded against one account, in both directions, as a dated
       narrative — invoices, receipts, refunds, voids, payroll — plus what is still
       owed and what is still coming.

       WHAT A VOID IS NOT. A voided invoice is not a deleted one and not a paid one:
       it was issued, it is part of the history, and it settles nothing. 53 of
       iLearn's invoices are void, worth $6,163.28. They are listed with their
       original amount showing and a zero effect on the balance — leaving them out
       would make the numbering look wrong, and counting them would invent debt.

       WHY THE CREDIT ON AN INVOICE LINE IS NOT amount_paid. 35 invoices here are
       marked paid at source while carrying amount_paid = 0 — iLearn recorded the
       settlement without recording the figure. Reading amount_paid literally would
       leave $8k of settled invoices sitting on the balance forever. So each invoice
       states what is still DUE (the same rule the accounting screen uses, so the two
       agree), and the credit line is whatever the difference is, described honestly
       as settled at source when that is what happened.
       ═══════════════════════════════════════════════════════════════════════ */
    private function statement(int $agencyId, int $userId, ?string $from = null, ?string $to = null, ?array $centreScope = null): array
    {
        $user = DB::table('users')->where('id', $userId)
            ->first(['id', 'first_name', 'last_name', 'email', 'phone', 'status', 'created_at']);
        abort_unless($user, 404, 'No such account.');

        /* The account must belong to the agency being viewed. Checked here rather than
           trusted from the list that produced the id — a client can ask for any id. */
        /* And, for a director, to one of their centres (2026-11-05 leak sweep): any account in the agency could be
           opened, printed and emailed by a director of one centre. $centreScope null = agency-wide (admins). */
        $centreIds = DB::table('centres')->where('agency_id', $agencyId)
            ->when($centreScope !== null, fn ($q) => $q->whereIn('id', $centreScope ?: [0]))->pluck('id');
        $inAgency = DB::table('role_assignments')->where('user_id', $userId)
                ->where('agency_id', $agencyId)->where('active', 1)
                ->when($centreScope !== null, fn ($q) => $q->whereIn('role', \App\Support\Visibility::STAFF_ROLES)->whereIn('centre_id', $centreScope ?: [0]))
                ->exists()
            || DB::table('guardians as g')->join('families as f', 'f.id', '=', 'g.family_id')
                ->where('g.user_id', $userId)->whereIn('f.centre_id', $centreIds)->exists();
        abort_unless($inAgency, 404, 'No such account in this agency.');

        /* Families restricted to THIS agency, for the same reason as the list: a
           person can hold a role here and be a parent somewhere else entirely, and
           their other agency's money must not appear on this statement. */
        $famIds = DB::table('guardians as g')->join('families as f', 'f.id', '=', 'g.family_id')
            ->where('g.user_id', $userId)->whereIn('f.centre_id', $centreIds)
            ->pluck('g.family_id')->unique()->values()->all() ?: [0];

        $today = \App\Support\AgencyTime::todayDate();
        $entries = [];
        $openItems = [];
        $billed = $credited = $refunded = $voidedTotal = $balance = $overdue = 0.0;
        $overpaid = 0.0;

        // ── INVOICES, both kinds ────────────────────────────────────────────
        /* What the payment rows claim against each native invoice.

           Read BEFORE the invoices are walked, because the invoice loop needs to know
           whether its settled figure is already going to be stated line-by-line further
           down. Only native invoices can appear here: payments.invoice_id carries a
           foreign key to invoices.id, so an external invoice has no payment rows. */
        $paidByInvoice = [];
        foreach (DB::table('payments')->whereIn('family_id', $famIds)
            ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'succeeded'); })
            ->get(['invoice_id', 'external_invoice_id', 'amount']) as $p) {
            $k = self::receiptKey($p->invoice_id, $p->external_invoice_id);
            if ($k === null) { continue; }
            $paidByInvoice[$k] = ($paidByInvoice[$k] ?? 0.0) + (float) $p->amount;
        }
        /* Filled in as the invoices are walked, then used to decide how much of each
           payment row has already been counted. */
        $settledByInvoice = [];

        /* NO DOCUMENT LINKS IN THIS RESPONSE (2026-11-28, Anthony: "account ledgers and trying to view invoices
           doesn't appear to be working"). Rows used to carry doc_url = the raw signed iLearn link, and the screen
           opened it in the portal's document viewer. iLearn answers with X-Frame-Options: SAMEORIGIN and
           frame-ancestors 'self', so the viewer showed a blank "refused to connect" page; and the link is
           self-authenticating and permanent, which InvoiceController::externalDocument exists to keep on this
           server. Rows now say has_doc + source + entity_id, and the screen fetches /invoices/{id}/pdf or
           /invoices/external/{id}/document with the caller's token. */
        $invoiceRows = [];
        foreach (DB::table('invoices')->whereIn('family_id', $famIds)
            ->get(['id', 'invoice_number', 'issued_at', 'due_at', 'total', 'amount_paid',
                   'balance_due', 'status', 'pdf_url']) as $r) {
            $invoiceRows[] = ['row' => $r, 'label' => 'Invoice ' . $r->invoice_number,
                'ref' => $r->invoice_number, 'doc' => true,
                'source' => 'native_invoice', 'entity_id' => (int) $r->id];
        }
        foreach (DB::table('external_invoices')->whereIn('family_id', $famIds)
            ->get(['id', 'number', 'issued_at', 'due_at', 'total', 'amount_paid', 'balance_due',
                   'status', 'source_label', 'description', 'pdf_url', 'external_updated_at',
                   DB::raw(\Illuminate\Support\Facades\Schema::hasColumn('external_invoices', 'applied_to_invoice_id')
                       ? '(SELECT n.invoice_number FROM invoices n WHERE n.id = external_invoices.applied_to_invoice_id) AS applied_to'
                       : 'NULL AS applied_to')]) as $r) {
            $invoiceRows[] = ['row' => $r, 'label' => trim(($r->source_label ?: 'External') . ' invoice ' . $r->number),
                'ref' => $r->number, 'doc' => ! empty($r->pdf_url),
                'source' => 'external_invoice', 'entity_id' => (int) $r->id];
        }

        foreach ($invoiceRows as $iv) {
            $r = $iv['row'];
            $total = (float) $r->total;
            $status = strtolower((string) $r->status);
            $isVoid = $this->isVoid($status);
            $due = $isVoid ? 0.0 : $this->stillDue($r);
            $settled = $isVoid ? 0.0 : round($total - $due, 2);

            if ($isVoid) {
                $voidedTotal += $total;
                $entries[] = [
                    'date' => $r->issued_at, 'kind' => 'void', 'direction' => 'owed',
                    'reference' => $iv['ref'], 'description' => $iv['label'] . ' — voided',
                    'status' => $status, 'debit' => 0.0, 'credit' => 0.0,
                    'original' => $total, 'voided' => true, 'has_doc' => $iv['doc'],
                    'source' => $iv['source'], 'entity_id' => $iv['entity_id'],
                    /* A partner's receipt shell (2026-11-02): its money was applied to our own invoice, which the
                       family actually paid - say where it went rather than "voided". */
                    'note' => ! empty($r->applied_to)
                        ? 'Receipt for the e-Transfer applied to ' . $r->applied_to . ' — not a separate bill.'
                        : 'Issued then voided. Carries no balance.',
                ];
                continue;
            }

            $billed += $total;
            $balance += $due;
            $entries[] = [
                'date' => $r->issued_at, 'kind' => 'invoice', 'direction' => 'owed',
                'reference' => $iv['ref'], 'description' => $iv['label'],
                'status' => $status, 'debit' => $total, 'credit' => 0.0,
                'due_at' => $r->due_at ?? null, 'outstanding' => $due, 'has_doc' => $iv['doc'],
                'source' => $iv['source'], 'entity_id' => $iv['entity_id'],
                'note' => trim((string) ($r->description ?? '')) ?: null,
            ];

            $recorded = (float) ($r->amount_paid ?? 0);
            $over = round($recorded - $total, 2);

            /* Both kinds. An external invoice can now carry a receipt row too, and
               the money it represents has already been counted from the invoice here. */
            $settledByInvoice[
                ($iv['source'] === 'native_invoice' ? 'n:' : 'x:') . $iv['entity_id']
            ] = $settled;

            if ($settled > 0.005) {
                /* Counted ONCE, and from here. The invoice is what the billing system
                   says was settled against it, and it is the same figure the
                   all-accounts list and the outstanding column use. */
                $credited += $settled;

                /* The receipt says more came in than was ever invoiced. Stated on the
                   line and totalled on the account, never netted into the balance:
                   whether that is a credit the family can draw on or a payment
                   recorded twice at source is a decision for the person reading
                   this, and thirteen of these are an exact doubling. */
                $note = null;
                if ($recorded < 0.005) {
                    $note = 'Recorded as settled at source without a payment figure.';
                } elseif ($over > 0.005) {
                    $overpaid += $over;
                    $note = 'Receipt recorded as $' . number_format($recorded, 2) . ' against a $'
                        . number_format($total, 2) . ' invoice — $' . number_format($over, 2)
                        . ' more than was billed.';
                }

                /* SAY IT ONCE. Where payment rows exist for this invoice they are
                   listed individually below, with the method, reference and real date -
                   better information than this line. Emitting both is what stated the
                   same money twice. Only the part no payment row accounts for is
                   summarised here. */
                $key = ($iv['source'] === 'native_invoice' ? 'n:' : 'x:') . $iv['entity_id'];
                $explained = min($settled, (float) ($paidByInvoice[$key] ?? 0.0));
                $unexplained = round($settled - $explained, 2);

                if ($unexplained > 0.005) {
                    $entries[] = [
                        'date' => $r->external_updated_at ?? $r->due_at ?? $r->issued_at,
                        'kind' => 'receipt', 'direction' => 'owed',
                        'reference' => $iv['ref'],
                        'description' => 'Payment received — ' . $iv['ref'],
                        'status' => 'received', 'debit' => 0.0, 'credit' => $unexplained,
                        'overpaid' => $over > 0.005 ? $over : null,
                        'note' => $note,
                    ];
                }
            }

            if ($due > 0.005) {
                $daysLate = $r->due_at ? $today->diffInDays(Carbon::parse($r->due_at), false) : null;
                $late = $daysLate !== null && $daysLate < 0 ? (int) abs($daysLate) : 0;
                if ($late > 0) { $overdue += $due; }
                $openItems[] = [
                    'reference' => $iv['ref'], 'description' => $iv['label'],
                    'issued_at' => $r->issued_at, 'due_at' => $r->due_at ?? null,
                    'total' => $total, 'outstanding' => $due, 'status' => $status,
                    'days_overdue' => $late, 'has_doc' => $iv['doc'],
                    'source' => $iv['source'], 'entity_id' => $iv['entity_id'],
                ];
            }
        }

        // ── RECEIPTS recorded natively ──────────────────────────────────────
        foreach (DB::table('payments as p')->leftJoin('invoices as i', 'i.id', '=', 'p.invoice_id')
            ->whereIn('p.family_id', $famIds)
            ->get(['p.id', 'p.invoice_id', 'p.external_invoice_id', 'p.amount', 'p.method',
                   'p.status', 'p.paid_at', 'p.created_at', 'p.reference_number', 'p.notes',
                   'i.invoice_number']) as $r) {
            $ok = $r->status === null || strtolower((string) $r->status) === 'succeeded';
            $amt = (float) $r->amount;

            /* ALREADY COUNTED, USUALLY. The invoice above has already contributed
               `settled` to the totals, and this row is the detail of how that money
               arrived rather than a second receipt of it. Adding it again is what made
               a $1,680 account report $3,360 collected.

               So only the part of this payment that its invoice does NOT already
               reflect is counted: nothing, normally; the excess where somebody paid
               more than the invoice records; the whole amount where the invoice is not
               on this statement at all. The line itself is always shown either way. */
            $key = self::receiptKey($r->invoice_id ?? null, $r->external_invoice_id ?? null);
            $onThisStatement = $key !== null && array_key_exists($key, $settledByInvoice);

            /* Nothing, when the invoice is here. It has already contributed its settled
               figure, and that figure is what the all-accounts list uses too — counting
               any part of this row again is how the two came to disagree. Where more was
               received than billed, the excess is reported as `overpaid` and noted on the
               invoice line rather than quietly added to what the family has paid. */
            $countable = $onThisStatement ? 0.0 : $amt;
            if ($ok && $countable > 0.005) { $credited += $countable; $balance -= $countable; }
            $entries[] = [
                'date' => $r->paid_at ?: $r->created_at, 'kind' => 'receipt', 'direction' => 'owed',
                'reference' => $r->reference_number ?: ('RCPT-' . $r->id),
                'description' => 'Payment received' . ($r->method ? ' — ' . self::methodLabel($r->method) : '')
                    . ($r->invoice_number ? ' against ' . $r->invoice_number : ''),
                'status' => $r->status, 'debit' => 0.0, 'credit' => $ok ? $amt : 0.0,
                'original' => $ok ? null : $amt,
                'note' => $ok ? (trim((string) $r->notes) ?: null)
                    : 'Not collected — this payment ' . strtolower((string) $r->status) . '.',
            ];
        }

        /* ── REFUNDS ─────────────────────────────────────────────────────────
           Money going back OUT to the account holder, which is not the same event as
           the agency paying a supplier: it reverses a receipt, so it lands on the
           receivable side as a debit and the balance rises again by exactly what was
           handed back. */
        foreach (DB::table('payment_refunds as pr')->join('payments as p', 'p.id', '=', 'pr.payment_id')
            ->whereIn('p.family_id', $famIds)
            ->get(['pr.id', 'pr.amount', 'pr.reason', 'pr.refund_method', 'pr.status',
                   'pr.refunded_at', 'pr.created_at', 'pr.notes', 'p.reference_number', 'pr.reopens_balance']) as $r) {
            $ok = ! in_array(strtolower((string) $r->status), ['failed', 'cancelled', 'void'], true);
            $amt = (float) $r->amount;
            $again = $ok && (bool) $r->reopens_balance;   // taken off the invoice = nothing owed again (2026-12-02)
            if ($ok) { $refunded += $amt; }
            if ($again) { $balance += $amt; }
            $entries[] = [
                'date' => $r->refunded_at ?: $r->created_at, 'kind' => 'refund', 'direction' => 'owed',
                'reference' => $r->reference_number ?: ('REF-' . $r->id),
                'description' => 'Refund' . ($r->refund_method ? ' — ' . self::methodLabel($r->refund_method) : '') . ($ok && ! $again ? ' (taken off the invoice)' : ''),
                'status' => $r->status, 'debit' => $again ? $amt : 0.0, 'credit' => 0.0,
                'note' => trim((string) ($r->reason ?: $r->notes)) ?: null,
            ];
        }

        // ── PAID BY THE AGENCY — its own direction, never netted against fees ──
        $paidOut = 0.0; $payslips = 0;
        foreach (DB::table('payroll_documents')->where('user_id', $userId)->where('agency_id', $agencyId)
            ->get(['id', 'period_start', 'period_end', 'gross', 'net', 'kind', 'created_at']) as $r) {
            $paidOut += (float) $r->net; $payslips++;
            $entries[] = [
                'date' => $r->period_end ?: $r->created_at, 'kind' => 'payroll', 'direction' => 'paid_out',
                'source' => 'payroll', 'entity_id' => (int) $r->id,
                'reference' => ucfirst((string) ($r->kind ?: 'payslip')),
                'description' => 'Payroll' . ($r->period_start
                    ? ' ' . Carbon::parse($r->period_start)->format('j M') . '–' . Carbon::parse($r->period_end)->format('j M Y')
                    : ''),
                'status' => 'paid', 'debit' => 0.0, 'credit' => 0.0,
                'gross' => (float) $r->gross, 'net' => (float) $r->net,
            ];
        }
        foreach (DB::table('payee_invoices')->where('payee_user_id', $userId)->where('agency_id', $agencyId)
            ->get(['id', 'reference', 'amount', 'status', 'period_start', 'period_end', 'kind',
                   'paid_at', 'created_at']) as $r) {
            $paidOut += (float) $r->amount;
            $entries[] = [
                'date' => $r->paid_at ?: $r->period_end ?: $r->created_at,
                'kind' => 'payee_invoice', 'direction' => 'paid_out',
                'source' => 'payee_invoice', 'entity_id' => (int) $r->id,
                'reference' => $r->reference ?: ('#' . $r->id),
                'description' => ucfirst((string) ($r->kind ?: 'Payee invoice')),
                'status' => $r->status, 'debit' => 0.0, 'credit' => 0.0, 'net' => (float) $r->amount,
            ];
        }

        /* ── WHAT IS STILL COMING ────────────────────────────────────────────
           Two different promises, kept apart because they answer different
           questions: an instalment is an agreed amount on an agreed date, while a
           billing schedule is only "we will raise something on the 1st". Unpaid
           instalments already past their date are included and flagged rather than
           dropped — a missed instalment is the single most useful thing on this
           part of the statement. */
        /* The external invoices this account holds, for matching instalments that
           carry no invoice_id of their own. Read once rather than per row. */
        $extForMatch = DB::table('external_invoices')->whereIn('family_id', $famIds)
            ->whereNotIn(DB::raw('LOWER(status)'), ['void', 'voided', 'cancelled'])
            ->get(['id', 'number', 'due_at', 'total', 'pdf_url'])
            ->groupBy(fn ($e) => substr((string) $e->due_at, 0, 10));

        $upcoming = [];
        foreach (DB::table('payment_plan_installments as i')
            ->join('payment_plans as p', 'p.id', '=', 'i.payment_plan_id')
            ->leftJoin('invoices as inv', 'inv.id', '=', 'i.invoice_id')
            ->whereIn('p.family_id', $famIds)
            ->whereNotIn(DB::raw('LOWER(i.status)'), ['paid', 'cancelled', 'void'])
            /* Paid is the INVOICE's word, not the instalment row's: no payment path (Record payment, a partner payment
               mirrored by ExternalPaymentSync) writes payment_plan_installments.status, so a settled instalment read
               "missed" here (Helm iL-INV-202610-0136-01, paid in iLearn 2026-10-09). */
            ->where(fn ($q) => $q->whereNull('inv.id')->orWhereNotIn(DB::raw('LOWER(inv.status)'), ['paid']))
            ->orderBy('i.due_date')
            ->get(['i.id', 'i.due_date', 'i.amount', 'i.status', 'i.invoice_id',
                   'inv.invoice_number', 'inv.pdf_url as invoice_pdf_url', 'inv.total as invoice_total',
                   'p.id as plan_id', 'p.total_amount', 'p.installment_count']) as $r) {
            $d = Carbon::parse($r->due_date);

            /* WHICH INVOICE THIS IS. Raised here → linked outright. Imported from
               iLearn → no link at all, matched on (family, due date), which pairs 399
               of them. A difference in amount is REPORTED, never used to reject: some
               were adjusted at source after the schedule was agreed, and a row that has
               drifted should say so rather than show nothing. */
            $invoice = null;
            if ($r->invoice_id && $r->invoice_number) {
                $invoice = [
                    'kind' => 'native', 'id' => (int) $r->invoice_id,
                    'number' => (string) $r->invoice_number,
                    'has_doc' => true,
                    'differs' => abs((float) $r->invoice_total - (float) $r->amount) >= 0.005,
                    'matched_by' => 'raised here',
                ];
            } else {
                $day = substr((string) $r->due_date, 0, 10);
                $hit = ($extForMatch[$day] ?? collect())
                    ->sortBy(fn ($e) => abs((float) $e->total - (float) $r->amount))->first();
                if ($hit) {
                    $invoice = [
                        'kind' => 'external', 'id' => (int) $hit->id,
                        'number' => (string) ($hit->number ?: ('#' . $hit->id)),
                        'has_doc' => ! empty($hit->pdf_url),
                        'differs' => abs((float) $hit->total - (float) $r->amount) >= 0.005,
                        'matched_by' => 'due date',
                    ];
                }
            }

            $upcoming[] = [
                'kind' => 'installment', 'date' => $r->due_date, 'amount' => (float) $r->amount,
                // "Payment schedule", the name used everywhere else in the portal now.
                'description' => 'Payment schedule',
                'detail' => 'Schedule #' . $r->plan_id . ' — ' . (int) $r->installment_count
                    . ' payments against a $' . number_format((float) $r->total_amount, 2) . ' total',
                'status' => $r->status,
                'days' => (int) $today->diffInDays($d, false),
                'overdue' => $d->lt($today),
                'invoice' => $invoice,
            ];
        }
        foreach (DB::table('billing_schedules')->whereIn('family_id', $famIds)->where('active', 1)
            ->get(['id', 'frequency', 'next_charge_at']) as $r) {
            if (! $r->next_charge_at) { continue; }
            $d = Carbon::parse($r->next_charge_at);
            $upcoming[] = [
                'kind' => 'schedule', 'date' => $r->next_charge_at, 'amount' => null,
                'description' => 'Next ' . strtolower((string) ($r->frequency ?: 'scheduled')) . ' invoice',
                'detail' => 'Raised automatically — the amount is set when it is issued.',
                'status' => 'scheduled',
                'days' => (int) $today->diffInDays($d, false),
                'overdue' => false,
            ];
        }
        usort($upcoming, fn ($a, $b) => strcmp((string) $a['date'], (string) $b['date']));

        // ── order the narrative, then walk the running balance ──────────────
        usort($entries, function ($a, $b) {
            $c = strcmp((string) ($a['date'] ?? ''), (string) ($b['date'] ?? ''));

            return $c !== 0 ? $c : strcmp((string) $a['kind'], (string) $b['kind']);
        });
        $run = 0.0;
        foreach ($entries as $i => $e) {
            if (($e['direction'] ?? '') === 'owed') {
                $run += ($e['debit'] ?? 0) - ($e['credit'] ?? 0);
                $entries[$i]['running_balance'] = round($run, 2);
            }
        }

        /* THE PERIOD, applied after the balance has been walked over everything.

           A statement for a range is an opening balance, the movements, and a closing
           balance — not a filtered list. Clipping first would restart the running
           balance from zero and print a wrong figure on every line, and would hide
           whether the period even started clean. */
        $period = null;
        if ($from || $to) {
            $fromYmd = $from ? substr($from, 0, 10) : null;
            $toYmd   = $to ? substr($to, 0, 10) : null;

            $opening = 0.0;
            $closing = 0.0;
            $kept = [];
            foreach ($entries as $e) {
                $day = substr((string) ($e['date'] ?? ''), 0, 10);
                $before = $fromYmd && $day < $fromYmd;
                $after  = $toYmd && $day > $toYmd;

                if ($before) {
                    // The balance as it stood going INTO the window.
                    if (isset($e['running_balance'])) { $opening = (float) $e['running_balance']; }
                    continue;
                }
                if ($after) { continue; }
                if (isset($e['running_balance'])) { $closing = (float) $e['running_balance']; }
                $kept[] = $e;
            }
            // An empty window closes exactly where it opened.
            if (! $kept) { $closing = $opening; }

            $entries = $kept;
            $period = [
                'from'    => $fromYmd,
                'to'      => $toYmd,
                'opening' => round($opening, 2),
                'closing' => round($closing, 2),
                'movements' => count($kept),
                /* Said explicitly so a document for a past window can never be read as
                   the account's position today. */
                'ends_in_past' => $toYmd ? ($toYmd < $today->toDateString()) : false,
            ];
        }

        $lastReceipt = null;
        foreach (array_reverse($entries) as $e) {
            if ($e['kind'] === 'receipt' && ($e['credit'] ?? 0) > 0.005) {
                $lastReceipt = ['date' => $e['date'], 'amount' => $e['credit'], 'reference' => $e['reference']];
                break;
            }
        }
        $nextUp = null;
        foreach ($upcoming as $u) {
            if (! $u['overdue']) { $nextUp = $u; break; }
        }

        $roles = DB::table('role_assignments')->where('user_id', $userId)->where('active', 1)
            ->where(function ($q) use ($agencyId) {
                $q->where('agency_id', $agencyId)->orWhereNull('agency_id');
            })
            ->pluck('role')
            ->map(fn ($r) => self::ROLE_LABELS[$r] ?? ucfirst(str_replace('_', ' ', $r)))
            ->unique()->values()->all();

        $agency = DB::table('agencies')->where('id', $agencyId)
            ->first(['id', 'name', 'legal_name', 'contact_email', 'contact_phone',
                     'brand_logo_url', 'brand_primary_color', 'timezone']);

        $families = DB::table('families as f')->leftJoin('centres as c', 'c.id', '=', 'f.centre_id')
            ->whereIn('f.id', $famIds)
            ->get(['f.id', 'f.family_name', 'c.name as centre', 'f.primary_phone', 'f.primary_email',
                   'f.address_line1', 'f.address_line2', 'f.city', 'f.province', 'f.postal_code']);

        /* HOW TO REACH THIS PERSON.

           The users table holds a name, an email and a phone that is usually null; a
           guardian's real phone and their address live on the FAMILY, which is also
           where a billing address belongs on a statement. So the person's own details
           win where they exist and the family's fill the gaps.

           Nothing is invented: a field nobody entered is left out entirely, so the
           document omits the line rather than printing an empty label. */
        $fam = $families->first();
        $addr = [];
        if ($fam) {
            foreach ([$fam->address_line1, $fam->address_line2] as $line) {
                $line = trim((string) $line);
                if ($line !== '' && strtolower($line) !== 'null') { $addr[] = $line; }
            }
            $cityLine = trim(implode(' ', array_filter([
                trim((string) $fam->city), trim((string) $fam->province), trim((string) $fam->postal_code),
            ], fn ($v) => $v !== '' && strtolower($v) !== 'null')));
            if ($cityLine !== '') { $addr[] = $cityLine; }
        }
        $contact = array_filter([
            'email'   => $user->email ?: ($fam->primary_email ?? null),
            'phone'   => $user->phone ?: ($fam->primary_phone ?? null),
            'address' => $addr ?: null,
        ], fn ($v) => $v !== null && $v !== '');

        $children = DB::table('children')->whereIn('family_id', $famIds)->whereNull('deleted_at')
            ->get(['id', 'first_name', 'last_name', 'enrollment_status'])
            ->map(fn ($c) => ['id' => (int) $c->id,
                'name' => trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')),
                'status' => $c->enrollment_status])->all();

        return [
            'account' => [
                'user_id'    => (int) $user->id,
                'name'       => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: '(no name)',
                'email'      => $user->email,
                'phone'      => $user->phone ?? null,
                'status'     => $user->status,
                'since'      => $user->created_at,
                'roles'      => $roles,
                'agency'     => $agency->name ?? null,
                'agency_id'  => $agencyId,
                'timezone'   => $agency->timezone ?: config('app.timezone', 'UTC'),
                'family_ids' => array_values(array_filter($famIds)),
                'contact'    => $contact,
                'families'   => $families,
                'children'   => $children,
            ],
            'summary' => [
                'billed'         => round($billed, 2),
                'credited'       => round($credited, 2),
                'refunded'       => round($refunded, 2),
                'voided'         => round($voidedTotal, 2),
                'overpaid'       => round($overpaid, 2),
                'balance'        => round($balance, 2),
                'overdue'        => round($overdue, 2),
                'paid_out'       => round($paidOut, 2),
                'payslips'       => $payslips,
                'open_count'     => count($openItems),
                'upcoming_total' => round(array_sum(array_map(fn ($u) => (float) ($u['amount'] ?? 0), $upcoming)), 2),
                'upcoming_count' => count($upcoming),
                'last_payment'   => $lastReceipt,
                'next_due'       => $nextUp,
                'as_at'          => $today->toDateString(),
            ],
            /* Deliberately NOT clipped to the period: both answer a question about
               now — what is owed today, what falls due next — and a historical window
               would turn them into something that looks like a statement and answers
               nothing. */
            'open_items' => $openItems,
            'upcoming'   => $upcoming,
            'period'     => $period,
            'entries'    => $entries,
        ];
    }

    /**
     * What an invoice still owes, by the same rule the accounting screen uses.
     *
     * balance_due when the row keeps one, and only for a status that is still open —
     * a paid invoice owes nothing regardless of what its columns say, which is what
     * keeps this figure equal to the one on the ledger list and on Accounting. 35
     * invoices here are marked paid while carrying amount_paid = 0, and reading the
     * column literally would leave every one of them owing its full value forever.
     */
    /**
     * Which invoice a receipt belongs to, as 'n:12' or 'x:97'.
     *
     * Kind-prefixed because the two id ranges overlap - native invoices run 9..64 and
     * external ones 2..464, so a bare integer would merge #22 of each into one account's
     * figures. Returns null for a receipt naming neither, which is then counted on its
     * own rather than silently attributed to something.
     */
    private static function receiptKey(mixed $invoiceId, mixed $externalInvoiceId): ?string
    {
        if ($invoiceId !== null && (int) $invoiceId > 0) {
            return 'n:' . (int) $invoiceId;
        }
        if ($externalInvoiceId !== null && (int) $externalInvoiceId > 0) {
            return 'x:' . (int) $externalInvoiceId;
        }

        return null;
    }

    /** GET /admin/invoices/{kind}/{id}/email-recipients - the resend popup's guardians and staff (2026-10-31). */
    public function emailRecipients(Request $request, string $kind, int $id): JsonResponse
    {
        $agencyId = (int) $this->resolveAgencyId($request);
        abort_unless($agencyId, 403);
        abort_unless(in_array($kind, ['native', 'external'], true), 422, 'Unknown invoice kind.');
        $inv = $kind === 'external'
            ? DB::table('external_invoices')->where('id', $id)->first()
            : DB::table('invoices')->where('id', $id)->first();
        abort_unless($inv, 404, 'That invoice no longer exists.');
        $fam = DB::table('families as f')->join('centres as c', 'c.id', '=', 'f.centre_id')
            ->where('f.id', $inv->family_id)->first(['c.agency_id', 'f.centre_id', 'f.family_name']);
        abort_unless($fam && (int) $fam->agency_id === $agencyId, 404, 'That invoice no longer exists.');
        $centreId = $kind === 'native' && ! empty($inv->centre_id) ? (int) $inv->centre_id : ((int) $fam->centre_id ?: null);
        /* A director only for their own centres' families (2026-11-05 leak sweep): any invoice in the agency, with its
           guardians' emails and balances, was open to a director of one centre. */
        abort_unless(\App\Support\CentreScope::canWrite(\App\Support\CentreScope::ids($request, $agencyId), $fam->centre_id), 404, 'That invoice no longer exists.');
        $g = \App\Support\InvoiceReminders::guardians($inv, $kind);

        return response()->json([
            'number' => $kind === 'external' ? ($inv->number ?: '#' . $inv->id) : $inv->invoice_number,
            'family' => $fam->family_name,
            'total' => round((float) $inv->total, 2),
            'balance' => round((float) ($inv->balance_due ?? $inv->total), 2),
            'guardians' => array_map(fn ($x) => ['name' => $x['name'], 'email' => $x['email'], 'balance' => round($x['balance'], 2), 'pct' => $x['pct'], 'bounced' => \App\Support\InvoiceReminders::bounced($x['email'])], $g),
            'staff' => array_map(fn ($x) => ['user_id' => $x['user_id'], 'name' => $x['name'], 'email' => $x['email'], 'role' => $x['role'], 'default' => $x['default']],
                \App\Support\InvoiceReminders::staffChoices($agencyId, $centreId)),
            'enabled' => \App\Support\Suppression::agencyNotificationsEnabled($agencyId),
        ]);
    }

    /**
     * Email one invoice to a named address, with the document attached.
     *
     * `kind` says which table: an external invoice belongs to the billing system that
     * issued it, a native one to this platform, and their ids OVERLAP (native 9..64,
     * external 2..464) — so the kind is required rather than guessed, or #22 fetches a
     * different family's invoice.
     */
    public function emailInvoice(Request $request, string $kind, int $id): JsonResponse
    {
        $agencyId = (int) $this->resolveAgencyId($request);
        abort_unless($agencyId, 403);
        abort_unless(in_array($kind, ['native', 'external'], true), 422, 'Unknown invoice kind.');

        $data = $request->validate([
            'to' => 'nullable|email|max:180',
            'to_list' => 'nullable|array|max:8',
            'to_list.*' => 'email|max:180',
            'cc_users' => 'nullable|array|max:40',
            'cc_users.*' => 'integer',
            'message' => 'nullable|string|max:800',
        ]);
        /* WHO IT GOES TO (2026-10-31, Anthony: "the resend invoices should allow to cc admins/director as default in the
           popup or can untick"). The popup sends the guardians it ticked (to_list) and the staff it ticked (cc_users);
           the old single `to` still works. Staff are copied BLIND, and only people with an active staff role in this
           agency can be - an id from anywhere else is dropped, never mailed. */
        $toList = array_values(array_unique(array_filter(array_map(fn ($e) => mb_strtolower(trim((string) $e)),
            array_merge((array) ($data['to_list'] ?? []), [$data['to'] ?? ''])))));
        abort_if(! $toList, 422, 'Choose at least one person to send it to.');

        $inv = $kind === 'external'
            ? DB::table('external_invoices')->where('id', $id)->first()
            : DB::table('invoices')->where('id', $id)->first();
        abort_unless($inv, 404, 'That invoice no longer exists.');

        // Tenant check on the FAMILY, not on the id the client sent.
        $famAgency = DB::table('families as f')->join('centres as c', 'c.id', '=', 'f.centre_id')
            ->where('f.id', $inv->family_id)->value('c.agency_id');
        abort_unless((int) $famAgency === $agencyId, 404, 'That invoice no longer exists.');
        /* A director only for their own centres' families (2026-11-05 leak sweep): a director of one centre could
           email any family's invoice in the agency. */
        abort_unless(\App\Support\CentreScope::canWrite(\App\Support\CentreScope::ids($request, $agencyId),
            DB::table('families')->where('id', $inv->family_id)->value('centre_id')), 404, 'That invoice no longer exists.');

        /* The public demo agencies keep email switched off, yet their invoice email still goes to the mail layer: it is never
           delivered there (SuppressAgencyMail cancels every demo send) and the demo phone's Mail app shows the copy (2026-10-31). */
        if (! \App\Support\PublicDemo::isAgency($agencyId) && ! \App\Support\Suppression::agencyNotificationsEnabled($agencyId)) {
            return response()->json([
                'sent' => false,
                'reason' => 'Email is switched off for this agency (Settings → "Send notifications and emails").',
            ], 409);
        }

        $number = (string) ($kind === 'external' ? ($inv->number ?: '#' . $inv->id) : $inv->invoice_number);
        $total = (float) $inv->total;
        $due = $inv->due_at ? Carbon::parse($inv->due_at)->format('j F Y') : null;
        $agency = DB::table('agencies')->where('id', $agencyId)->first(['name']);
        $agencyName = $agency->name ?? 'your childcare provider';
        $family = DB::table('families')->where('id', $inv->family_id)->value('family_name');

        /* THE OFFICIAL DOCUMENT WHERE THERE IS ONE. An external invoice's pdf_url is the
           file the family was actually sent; drawing our own would hand them a second,
           differently-worded invoice for the same money. Falls back rather than fails. */
        $pdfBytes = null;
        if (! empty($inv->pdf_url)) {
            try {
                $res = \Illuminate\Support\Facades\Http::timeout(20)
                    ->withOptions(['curl' => [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]])
                    ->get((string) $inv->pdf_url);
                $body = $res->successful() ? (string) $res->body() : '';
                // A login page is a 200 too — an HTML file named .pdf is worse than none.
                if ($body !== '' && str_starts_with($body, '%PDF')) { $pdfBytes = $body; }
            } catch (\Throwable $e) {
                report($e);
            }
        }
        /* InvoicePdfRenderer RETURNS HTML, despite its name — renderFromInvoiceId()
           ends in `return $this->renderHtml(...)`. This assigned that straight into
           $pdfBytes and attached it as `invoice-….pdf` with mime application/pdf, so
           every native invoice ever emailed from this screen went out as an HTML file
           wearing a .pdf extension: a parent's reader refuses to open it.

           The line directly above guards the EXTERNAL path against exactly this — "a
           login page is a 200 too — an HTML file named .pdf is worse than none" — and
           the native path had no such check. InvoiceController does the conversion
           correctly twelve hundred lines away; this is the same idiom, and dompdf has
           been a dependency all along. (2026-09-17) */
        if ($pdfBytes === null && $kind === 'native') {
            /* Through the selector, so the agency gets the template it has chosen —
               KiddieTrac's or iLearn's — rather than whichever renderer this call site
               happens to name. InvoiceDocument::pdf() returns null for anything that is
               not really a PDF, which is the mistake this line used to make. */
            $pdfBytes = \App\Services\InvoiceDocument::pdf($id);
        }

        /* One last look before it goes out, whichever path produced it. Sending no
           attachment with a line saying so beats sending a file that will not open. */
        if ($pdfBytes !== null && ! str_starts_with((string) $pdfBytes, '%PDF')) {
            $pdfBytes = null;
        }

        /* KiddieTrac's invoice header with the agency's logo and centre (2026-10-31) - the same letter as every other
           "here is your invoice" email (App\Support\InvoiceMail::issued). */
        $payInfo = [];
        try { $payInfo = \App\Support\ParentBilling::payInfo($agencyId); } catch (\Throwable $e) {}
        /* Greet the person each letter goes to by THEIR first name (2026-10-31: it said "Hi Gonzalez" - the family name). */
        $firstByEmail = DB::table('guardians as g')->join('users as u', 'u.id', '=', 'g.user_id')
            ->where('g.family_id', $inv->family_id)->whereNotNull('u.email')
            ->get(['u.email', 'u.first_name'])
            ->mapWithKeys(fn ($r) => [mb_strtolower(trim((string) $r->email)) => trim((string) $r->first_name)])->all();
        $mailOpts = [
            'number' => $number, 'total' => $total, 'balance' => isset($inv->balance_due) ? (float) $inv->balance_due : null,
            'due' => $inv->due_at ? substr((string) $inv->due_at, 0, 10) : null, 'first_name' => null,
            'agency_name' => $agencyName, 'note' => trim((string) ($data['message'] ?? '')), 'attached' => $pdfBytes !== null,
            'centre_id' => DB::table('families')->where('id', $inv->family_id)->value('centre_id'),
            'interac' => $payInfo['interac']['email'] ?? null, 'kind' => 'resend',
        ];

        $copies = [];
        $ccIds = array_values(array_unique(array_map('intval', (array) ($data['cc_users'] ?? []))));
        if ($ccIds) {
            $copies = DB::table('role_assignments as r')->join('users as u', 'u.id', '=', 'r.user_id')
                ->where('r.agency_id', $agencyId)->where('r.active', 1)->where('r.role', '!=', 'guardian')
                ->whereIn('u.id', $ccIds)->whereNull('u.deleted_at')->whereNotNull('u.email')
                ->distinct()->pluck('u.email')->map(fn ($e) => mb_strtolower(trim((string) $e)))->filter()->values()->all();
            $copies = array_values(array_diff($copies, $toList));
        }
        $subject = 'Invoice ' . $number . ' — ' . $agencyName;
        $sentAt = now();
        $to = implode(', ', $toList);

        /* SPLIT FAMILIES (2026-10-31): each ticked guardian gets their OWN copy - INV-1234-A / -B with their share -
           through SplitInvoiceCopy; any other address (typed in) gets the family invoice as before. */
        $splitG = [];
        if ($kind === 'native' && class_exists(\App\Support\SplitInvoiceCopy::class) && \App\Support\SplitInvoiceCopy::isSplitInvoice($id)) {
            foreach (\App\Support\InvoiceReminders::guardians($inv, 'native') as $gg) { $splitG[$gg['email']] = (int) $gg['guardian_id']; }
        }
        $copiesSent = false;
        foreach ($toList as $i => $addr) {
            if (isset($splitG[$addr])) {
                $res = \App\Support\SplitInvoiceCopy::send($id, $splitG[$addr], $addr, (int) $request->user()->id, [], $copiesSent ? [] : $copies);
                if (empty($res['sent'])) {
                    return response()->json(['sent' => false, 'reason' => $res['reason'] ?? 'Not sent.'], 409);
                }
                \App\Support\InvoiceReminders::log($agencyId, $kind, $id, $addr, $splitG[$addr], 'resend', 0, now()->toDateString(),
                    $copiesSent ? [] : $copies, (int) $request->user()->id);
                $copiesSent = true;
                continue;
            }
            try {
                [, $html] = \App\Support\InvoiceMail::issued($agencyId, ['first_name' => ($firstByEmail[mb_strtolower(trim((string) $addr))] ?? '') ?: null] + $mailOpts);
                \App\Services\AgencyMailer::forAgency($agencyId)->html($html,
                    function ($m) use ($addr, $family, $subject, $pdfBytes, $number, $copies, $i, $copiesSent) {
                        \App\Support\MailScope::billing($m);   // reaches a billing guardian whose invite is not accepted yet (2026-11-06)
                        $m->to($addr, $family ?: null)->subject($subject);
                        // The office copy rides on the first email only - one copy per resend, not one per guardian.
                        if (! $copiesSent) { foreach ($copies as $c) { $m->bcc($c); } }
                        if ($pdfBytes !== null) {
                            $m->attachData($pdfBytes, 'invoice-' . preg_replace('/[^A-Za-z0-9._-]/', '-', $number) . '.pdf',
                                ['mime' => 'application/pdf']);
                        }
                    });
                \App\Support\InvoiceReminders::log($agencyId, $kind, $id, $addr, null, 'resend', 0, now()->toDateString(),
                    $copiesSent ? [] : $copies, (int) $request->user()->id);
                $copiesSent = true;
            } catch (\Throwable $e) {
                report($e);

                return response()->json(['sent' => false, 'reason' => 'The mail server refused it: ' . $e->getMessage()], 502);
            }
        }

        /* What happened, not what was attempted — the suppression listener can hold this
           back after the mailer has accepted it. */
        $verdict = DB::table('email_logs')
            ->whereRaw('LOWER(to_email) = ?', [mb_strtolower($toList[0])])
            ->where('created_at', '>=', $sentAt->copy()->subMinutes(2))
            ->orderByDesc('id')->first(['status', 'error']);
        $blocked = $verdict && strtolower((string) $verdict->status) === 'suppressed';
        /* The public demo never delivers mail: a copy captured for the demo phone's Mail app is the delivery there. */
        $demoInbox = null;
        if ($blocked && \App\Support\PublicDemo::isAgency($agencyId)) {
            $demoUid = (int) DB::table('users')->whereRaw('LOWER(email) = ?', [mb_strtolower($toList[0])])->value('id');
            if ($demoUid && DB::table('web_demo_mail')->where('user_id', $demoUid)->where('created_at', '>=', $sentAt->copy()->subMinutes(2))->exists()) {
                $blocked = false;
                $demoInbox = (string) (DB::table('users')->where('id', $demoUid)->value('first_name') ?: 'the parent');
            }
        }

        \App\Support\Audit::write([
            'user_id' => $request->user()->id,
            'agency_id' => $agencyId,
            'action' => 'invoice.emailed',
            'entity_type' => $kind === 'external' ? 'external_invoice' : 'invoice',
            'entity_id' => $id,
            'payload' => json_encode([
                'summary' => ($blocked ? 'Tried to email' : 'Emailed') . ' invoice ' . $number
                    . ' for $' . number_format($total, 2) . ' to ' . $to
                    . ($blocked ? ' — held back by a mail switch' : ''),
                'to' => $to, 'invoice' => $number, 'kind' => $kind, 'total' => $total,
                'attachment' => $pdfBytes !== null, 'delivered' => ! $blocked, 'copies' => $copies,
            ]),
        ]);

        return response()->json([
            'sent' => ! $blocked,
            'to' => $toList,
            'copies' => count($copies),
            'attachment' => $pdfBytes !== null,
            'reason' => $blocked
                ? 'The mail layer held it back: ' . ($verdict->error ?: 'a delivery switch is off for this recipient.')
                : null,
            'message' => $demoInbox !== null ? 'Sent to ' . $demoInbox . "'s inbox" : null,
        ]);
    }

    private function stillDue(object $r): float
    {
        if (! $this->isOpen($r->status)) {
            return 0.0;
        }
        $bal = $r->balance_due ?? null;
        if ($bal !== null) {
            return max(0.0, round((float) $bal, 2));
        }

        return max(0.0, round((float) $r->total - (float) ($r->amount_paid ?? 0), 2));
    }

    private static function methodLabel(?string $m): string
    {
        return [
            'stripe_card' => 'card', 'stripe_ach' => 'bank transfer', 'interac' => 'Interac',
            'eft' => 'EFT', 'card' => 'card', 'cash' => 'cash', 'cheque' => 'cheque',
            'manual' => 'recorded manually',
        ][strtolower((string) $m)] ?? str_replace('_', ' ', (string) $m);
    }

    /* ═══════════════════════════════════════════════════════════════════════
       POST /admin/account-ledgers/{userId}/email — send the statement out.

       The same statement the screen shows, wrapped in the agency's own branding
       rather than KiddieTrac's: EmailTemplate::wrap already resolves an agency's
       logo, primary colour, address and support address, and every other
       transactional email on the platform goes through it. A parent should see who
       is writing to them.

       AN AGENCY THAT HAS TURNED EMAIL OFF STAYS OFF. The switch is checked here and
       the caller is told plainly, rather than the send being handed to the mail
       layer to swallow silently — an admin pressing "Email statement" and seeing
       nothing happen is how a suppression toggle gets mistaken for a broken button.
       (This is a pre-check for the message, not a bypass: the listener still has the
       final say, and nothing here sets X-KT-Bypass-Suppression.)

       WHERE IT CAN GO. To the account holder by default. An explicit recipient is
       allowed because a statement is routinely sent to a bookkeeper rather than the
       parent, but it is an admin-only route and every send is audited with the
       address it went to.
       ═══════════════════════════════════════════════════════════════════════ */
    public function emailStatement(Request $request, int $userId): JsonResponse
    {
        $agencyId = (int) $this->resolveAgencyId($request);
        abort_unless($agencyId, 403);

        /* `to` is REQUIRED, deliberately.

           It used to be optional and fall back to the account holder's own address,
           which meant any request that lost the field — a body that failed to parse,
           a client that forgot it — silently re-addressed a statement to a real
           parent. The dialog prefills this with the account's own address, so
           requiring it costs nothing and removes the path entirely. */
        $data = $request->validate([
            'to'      => 'required|email|max:180',
            'message' => 'nullable|string|max:800',
            'copy_me' => 'nullable|boolean',
            'from'    => 'nullable|date_format:Y-m-d',
            'to_date' => 'nullable|date_format:Y-m-d',
        ]);

        /* `to` is already the recipient here, so the window's end arrives as `to_date`
           rather than quietly shadowing an address with a date. */
        $wFrom = $data['from'] ?? null;
        $wTo   = $data['to_date'] ?? null;
        if ($wFrom && $wTo && $wFrom > $wTo) { [$wFrom, $wTo] = [$wTo, $wFrom]; }

        $st = $this->statement($agencyId, $userId, $wFrom, $wTo, \App\Support\CentreScope::ids($request, $agencyId));
        $acct = $st['account'];
        $to = $data['to'];

        /* The public demo agencies keep email switched off, yet their invoice email still goes to the mail layer: it is never
           delivered there (SuppressAgencyMail cancels every demo send) and the demo phone's Mail app shows the copy (2026-10-31). */
        if (! \App\Support\PublicDemo::isAgency($agencyId) && ! \App\Support\Suppression::agencyNotificationsEnabled($agencyId)) {
            return response()->json([
                'sent' => false,
                'reason' => 'Email is switched off for ' . ($acct['agency'] ?: 'this agency')
                    . '. Turn notifications back on in Settings to send statements.',
            ], 409);
        }

        $agency = DB::table('agencies')->where('id', $agencyId)->first(['name', 'contact_email', 'brand_support_email']);
        $agencyName = $agency->name ?? 'your childcare provider';
        $tz = $st['account']['timezone'] ?: config('app.timezone', 'UTC');
        $asAt = Carbon::parse($st['summary']['as_at'])->format('j F Y');

        $body = $this->statementEmailBody($st, $agencyName, trim((string) ($data['message'] ?? '')), $tz);

        $html = \App\Services\EmailTemplate::wrap($agencyId, $body, [
            'eyebrow'   => 'ACCOUNT STATEMENT',
            'title'     => $agencyName,
            'subtitle'  => 'Statement for ' . $acct['name'] . ' — as at ' . $asAt,
            'preheader' => $st['summary']['balance'] > 0.005
                ? 'Balance outstanding: $' . number_format($st['summary']['balance'], 2) . ' as at ' . $asAt
                : 'Your account is up to date as at ' . $asAt,
        ]);

        $subject = 'Your account statement — ' . $agencyName . ' (' . $asAt . ')';
        $copyTo = null;
        if (! empty($data['copy_me'])) {
            $copyTo = optional($request->user())->email;
        }

        /* The document. Built before the send so a failure here is a missing
           attachment rather than a half-sent message — and never fatal: the statement
           in the body is still worth delivering if dompdf trips over a font or an
           image. */
        $pdfBytes = null;
        $pdfName = null;
        try {
            $renderer = app(\App\Services\AccountStatementPdf::class);
            $pdfBytes = $renderer->render($st);
            $pdfName = $renderer->filename($st);
        } catch (\Throwable $e) {
            report($e);
        }

        $sentAt = now();

        try {
            \App\Services\AgencyMailer::forAgency($agencyId)->html($html,
                function ($m) use ($to, $acct, $subject, $copyTo, $pdfBytes, $pdfName) {
                    \App\Support\MailScope::billing($m);   // reaches a billing guardian whose invite is not accepted yet (2026-11-06)
                    $m->to($to, $acct['name'] !== '(no name)' ? $acct['name'] : null)->subject($subject);
                    if ($copyTo && strcasecmp($copyTo, $to) !== 0) {
                        $m->cc($copyTo);
                    }
                    if ($pdfBytes !== null) {
                        $m->attachData($pdfBytes, $pdfName, ['mime' => 'application/pdf']);
                    }
                });
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'sent' => false,
                'reason' => 'The mail server refused it: ' . $e->getMessage(),
            ], 502);
        }

        /* WHAT ACTUALLY HAPPENED, not what was attempted.

           Handing a message to the mailer is not delivery: the suppression listener
           sits on MessageSending and can block it on the agency switch, the centre or
           room switch, or the recipient's own account setting. Reporting sent:true
           regardless is the worst possible answer, because the admin then believes a
           family has their statement.

           The listener records its decision in email_logs during this same request,
           so that row is read back. Matched on the address and the moment rather than
           the subject, because a suppressed row has "[SUPPRESSED] " prepended to it. */
        $verdict = DB::table('email_logs')
            ->whereRaw('LOWER(to_email) = ?', [mb_strtolower($to)])
            ->where('created_at', '>=', $sentAt->copy()->subMinutes(2))
            ->orderByDesc('id')->first(['status', 'error']);
        $blocked = $verdict && strtolower((string) $verdict->status) === 'suppressed';

        try {
            \App\Support\Audit::write([
                'agency_id'   => $agencyId,
                'user_id'     => optional($request->user())->id,
                'action'      => 'account_statement.emailed',
                'entity_type' => 'user',
                'entity_id'   => $userId,
                'payload'     => json_encode([
                    'period'      => $st['period'] ? ($st['period']['from'] . ' to ' . $st['period']['to']) : 'all time',
                    'to'          => $to,
                    'cc'          => $copyTo,
                    'account'     => $acct['name'],
                    'as_at'       => $st['summary']['as_at'],
                    'balance'     => $st['summary']['balance'],
                    'overdue'     => $st['summary']['overdue'],
                    'entries'     => count($st['entries']),
                    'note_added'  => trim((string) ($data['message'] ?? '')) !== '',
                    'suppressed'  => $blocked,
                    'attachment'  => $pdfName,
                    'summary'     => ($blocked ? 'SUPPRESSED — the account statement for ' : 'Emailed the account statement for ')
                        . $acct['name'] . ' to ' . $to . ' — ' . count($st['entries'])
                        . ' entries, balance $' . number_format($st['summary']['balance'], 2) . '.'
                        . ($blocked ? ' The mail layer blocked it; nothing was delivered.' : ''),
                ]),
                'created_at'  => now(),
            ]);
        } catch (\Throwable $e) { /* never fail a send over its own audit row */ }

        if ($blocked) {
            return response()->json([
                'sent'   => false,
                'to'     => $to,
                'reason' => 'Blocked before delivery — email is switched off for this recipient, '
                    . 'their centre or room, or the agency. Nothing was sent to ' . $to . '.',
            ], 409);
        }

        return response()->json([
            'sent' => true, 'to' => $to, 'cc' => $copyTo, 'subject' => $subject,
            'attachment' => $pdfName,
        ]);
    }

    /**
     * The covering note. Deliberately short.
     *
     * This used to reproduce the whole statement in the message — summary, every open
     * invoice, everything scheduled, forty lines of history — which on a phone is a
     * wall of numbers nobody scrolls, and which the attachment already says better and
     * in full. So the email answers one question, points at the document for the rest,
     * and gets out of the way.
     *
     * The balance stays, because a statement that does not say what is owed is a
     * covering note for nothing. Three lines is not a list.
     */
    private function statementEmailBody(array $st, string $agencyName, string $note, string $tz): string
    {
        $s = $st['summary'];
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $m = fn ($v) => '$' . number_format((float) $v, 2);

        /* One formatter, two kinds of value, told apart by shape. A bare YYYY-MM-DD is
           a wall-clock day — an invoice issued on the 12th was issued on the 12th
           everywhere — and converting it would name the day before. Anything carrying
           a time is an instant stored in UTC, and NOT converting it dates a payment
           taken at 8pm Toronto to the following morning. */
        $d = function ($v) use ($tz) {
            if (! $v) { return '—'; }
            try {
                $raw = (string) $v;

                return preg_match('/\d{2}:\d{2}/', $raw)
                    ? Carbon::parse($raw, 'UTC')->setTimezone($tz)->format('j F Y')
                    : Carbon::parse(substr($raw, 0, 10))->format('j F Y');
            } catch (\Throwable $x) {
                return (string) $v;
            }
        };

        $bal = (float) $s['balance'];
        $asAt = $d($s['as_at']);

        $h = '<p style="margin:0 0 14px;">Hello ' . $e($st['account']['name']) . ',</p>';

        if ($bal > 0.005) {
            $h .= '<p style="margin:0 0 16px;">Your account statement with <strong>' . $e($agencyName)
                . '</strong> is attached. It sets out everything on your account as at ' . $e($asAt)
                . ' — what has been invoiced, what has been received, and what is still outstanding.</p>';
        } elseif ($bal < -0.005) {
            $h .= '<p style="margin:0 0 16px;">Your account statement with <strong>' . $e($agencyName)
                . '</strong> is attached. As at ' . $e($asAt) . ' your account is in credit, and the '
                . 'statement sets out how that stands.</p>';
        } else {
            $h .= '<p style="margin:0 0 16px;">Your account statement with <strong>' . $e($agencyName)
                . '</strong> is attached. As at ' . $e($asAt) . ' there is nothing outstanding — thank you. '
                . 'The statement is enclosed for your records.</p>';
        }

        if ($note !== '') {
            $h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" '
                . 'style="margin:0 0 20px;"><tr><td style="background:#F1F5F9;--kt-edge:#64748B;'
                . 'padding:14px 16px;border-radius:6px;color:#334155;font-size:14px;line-height:1.6;">'
                . nl2br($e($note)) . '</td></tr></table>';
        }

        /* The one number, and only the context that changes what someone does about it:
           whether any of it is late, and when the next amount falls due. */
        $balTint = $bal > 0.005 ? '#B45309' : '#16A34A';
        $balWord = $bal > 0.005 ? 'Balance outstanding' : ($bal < -0.005 ? 'Credit on account' : 'Nothing outstanding');
        $h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 20px;">'
            . '<tr><td style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:20px 22px;">'
            . '<div style="font-size:11px;font-weight:800;letter-spacing:.6px;text-transform:uppercase;color:#64748B;">'
            . $e($balWord) . '</div>'
            . '<div style="font-size:30px;font-weight:800;color:' . $balTint . ';margin:4px 0 0;">'
            . $m(abs($bal)) . '</div>';

        if ($s['overdue'] > 0.005) {
            $h .= '<div style="margin-top:10px;font-size:13.5px;color:#B91C1C;font-weight:700;">'
                . $m($s['overdue']) . ' of this is past its due date.</div>';
        }
        if ($s['next_due']) {
            $h .= '<div style="margin-top:8px;font-size:13px;color:#475569;">Next due: '
                . ($s['next_due']['amount'] !== null ? '<strong>' . $m($s['next_due']['amount']) . '</strong> on ' : '')
                . $e($d($s['next_due']['date'])) . '.</div>';
        }
        if ($s['last_payment']) {
            $h .= '<div style="margin-top:4px;font-size:13px;color:#475569;">Last payment received: '
                . $m($s['last_payment']['amount']) . ' on ' . $e($d($s['last_payment']['date'])) . '.</div>';
        }
        $h .= '</td></tr></table>';

        $h .= '<p style="margin:0 0 16px;font-size:14px;color:#334155;">'
            . 'The attached PDF has the full detail — every invoice, payment and adjustment on the '
            . 'account, with a running balance.</p>';

        if ($s['paid_out'] > 0.005) {
            $h .= '<p style="margin:0 0 16px;font-size:13.5px;color:#475569;">'
                . 'It also lists the ' . $m($s['paid_out']) . ' paid to you across '
                . (int) $s['payslips'] . ' payroll document(s), kept separate from the balance above — '
                . 'money paid to you is not a credit against fees.</p>';
        }

        $h .= '<p style="margin:20px 0 0;font-size:13.5px;color:#475569;">'
            . 'If anything looks wrong, reply to this email or contact ' . $e($agencyName) . ' directly.</p>';

        return $h;
    }
}
