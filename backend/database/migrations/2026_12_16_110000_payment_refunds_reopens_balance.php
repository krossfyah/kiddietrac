<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* What a refund does to the invoice (2026-12-02, Anthony: ask per refund). 1 = the invoice stays as billed, so the
   balance goes back up by the refund (every refund until now, and the automatic overcharge refunds); 0 = the refund is
   taken off the invoice, so the balance stays where it was. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payment_refunds', 'reopens_balance')) {
            Schema::table('payment_refunds', fn (Blueprint $t) => $t->boolean('reopens_balance')->default(true)->after('status'));
        }
    }

    public function down(): void
    {
        Schema::table('payment_refunds', fn (Blueprint $t) => $t->dropColumn('reopens_balance'));
    }
};
