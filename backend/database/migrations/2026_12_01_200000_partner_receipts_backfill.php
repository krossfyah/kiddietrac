<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partner payments already on file never get a receipt from us (2026-12-01, App\Support\PartnerReceipts).
 *
 * From today a payment the partner records on its own invoice is receipted here, once, claimed in
 * external_payment_receipts. Every payment already carried by an external invoice was receipted by the partner
 * when it happened: claim each one as 'backfill' (and its refund so far), so the nightly full re-push stays silent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('external_payment_receipts') || ! Schema::hasColumn('external_invoices', 'payments')) {
            return;
        }
        $now = now();
        DB::table('external_invoices')->whereNotNull('payments')->orderBy('id')
            ->select('id', 'external_source', 'payments')->chunkById(500, function ($rows) use ($now) {
                $ins = [];
                foreach ($rows as $r) {
                    $list = json_decode((string) $r->payments, true);
                    if (! is_array($list)) continue;
                    foreach ($list as $p) {
                        $pid = trim((string) ($p['id'] ?? ''));
                        if ($pid === '') continue;
                        $ins[] = ['external_source' => $r->external_source, 'external_id' => 'payment-' . $pid,
                            'payment_id' => null, 'outcome' => 'backfill', 'created_at' => $now];
                        $ref = round((float) ($p['refunded'] ?? 0), 2);
                        if ($ref > 0.004) {
                            $ins[] = ['external_source' => $r->external_source, 'external_id' => 'refund-' . $pid . '-' . (int) round($ref * 100),
                                'payment_id' => null, 'outcome' => 'backfill', 'created_at' => $now];
                        }
                    }
                }
                foreach (array_chunk($ins, 500) as $c) DB::table('external_payment_receipts')->insertOrIgnore($c);
            });
    }

    public function down(): void
    {
        DB::table('external_payment_receipts')->where('outcome', 'backfill')->whereNull('payment_id')->delete();
    }
};
