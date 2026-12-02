<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Editing a refund (2026-12-02): who last changed it, why, and their own signature - the original approval stays. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_refunds', function (Blueprint $t) {
            if (! Schema::hasColumn('payment_refunds', 'edited_by_id')) $t->unsignedBigInteger('edited_by_id')->nullable();
            if (! Schema::hasColumn('payment_refunds', 'edited_at')) $t->timestamp('edited_at')->nullable();
            if (! Schema::hasColumn('payment_refunds', 'edit_note')) $t->string('edit_note', 500)->nullable();
            if (! Schema::hasColumn('payment_refunds', 'edit_signature_data')) $t->mediumText('edit_signature_data')->nullable();
            if (! Schema::hasColumn('payment_refunds', 'edit_signed_name')) $t->string('edit_signed_name', 160)->nullable();
            if (! Schema::hasColumn('payment_refunds', 'edit_signature_ip')) $t->string('edit_signature_ip', 64)->nullable();
            if (! Schema::hasColumn('payment_refunds', 'edit_signature_location')) $t->string('edit_signature_location', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_refunds', fn (Blueprint $t) => $t->dropColumn(['edited_by_id', 'edited_at', 'edit_note',
            'edit_signature_data', 'edit_signed_name', 'edit_signature_ip', 'edit_signature_location']));
    }
};
