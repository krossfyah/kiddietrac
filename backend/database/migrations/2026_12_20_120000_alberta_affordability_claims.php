<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* ALBERTA AFFORDABILITY GRANT CLAIMS (2026-12-04, App\Support\AlbertaAffordability).
   ab_registered_hours: the hours a child is registered to attend a month at a location, from `from_month` until the next
   row (carried forward; a first or last month of care gets its own lower row).
   ab_claim_records: what was entered in the Child Care Licensing Portal for a location and month - a snapshot of the
   claim sheet when the agency marked it entered. Claims records are kept six years after the agreement ends: append
   only, nothing deletes these rows. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ab_registered_hours')) {
            Schema::create('ab_registered_hours', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('centre_id');
                $t->unsignedBigInteger('child_id');
                $t->char('from_month', 7);
                $t->unsignedSmallInteger('hours');
                $t->unsignedBigInteger('set_by_id')->nullable();
                $t->timestamps();
                $t->unique(['child_id', 'centre_id', 'from_month'], 'ab_reg_hours_child_month');
                $t->index(['centre_id', 'from_month']);
            });
        }
        if (! Schema::hasTable('ab_claim_records')) {
            Schema::create('ab_claim_records', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('centre_id');
                $t->char('month', 7);
                $t->string('portal_ref', 80)->nullable();
                $t->json('totals')->nullable();
                $t->json('lines')->nullable();
                $t->json('settings')->nullable();
                $t->unsignedBigInteger('entered_by_id')->nullable();
                $t->timestamp('entered_at')->nullable();
                $t->timestamps();
                $t->index(['centre_id', 'month']);
            });
        }
    }

    public function down(): void
    {
        // Claims records are kept six years: never dropped by a rollback.
    }
};
