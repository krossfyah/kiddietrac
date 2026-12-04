<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Walkie-talkie RECEIVED receipts (2026-12-04, Anthony: "show that the message was sent ... sent and received").
 * walkie_recipients.received_at = when the talk reached that person's device (an open tab's doorbell, the phone's push,
 * the inbox / phone listener handing it over, or playing it). One column on the row that already exists per person:
 * no per-piece rows, and it goes with the row when the talk is deleted by the agency's retention (kt:walkie-sweep).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('walkie_recipients') && ! Schema::hasColumn('walkie_recipients', 'received_at')) {
            Schema::table('walkie_recipients', function (Blueprint $t) {
                $t->dateTime('received_at')->nullable()->after('status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('walkie_recipients', 'received_at')) {
            Schema::table('walkie_recipients', function (Blueprint $t) { $t->dropColumn('received_at'); });
        }
    }
};
