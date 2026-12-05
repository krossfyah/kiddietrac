<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* ALBERTA FUNDING FOLLOW-UPS (Anthony, 2026-12-05; App\Support\AlbertaAffordability).
   ab_schedule_fees: a location's Schedule A childcare fee per age category, full and part time, from a date. Append only -
   a new set of fees is new rows with a later effective_from, so a past month's estimate keeps the fees that applied then.
   ab_claim_absences: a child away all month for a medical reason or a public-health order, with the grant team's approval
   (note + optional approval reference): claimed instead of "zero attendance hours". */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ab_schedule_fees')) {
            Schema::create('ab_schedule_fees', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('centre_id');
                $t->string('age_category', 20);
                $t->decimal('full_time_fee', 9, 2)->nullable();
                $t->decimal('part_time_fee', 9, 2)->nullable();
                $t->date('effective_from');
                $t->unsignedBigInteger('set_by_id')->nullable();
                $t->timestamps();
                $t->index(['centre_id', 'effective_from']);
            });
        }
        if (! Schema::hasTable('ab_claim_absences')) {
            Schema::create('ab_claim_absences', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('centre_id');
                $t->unsignedBigInteger('child_id');
                $t->char('month', 7);
                $t->string('note', 500);
                $t->string('approval_ref', 80)->nullable();
                $t->unsignedBigInteger('set_by_id')->nullable();
                $t->timestamps();
                $t->unique(['child_id', 'centre_id', 'month'], 'ab_absence_child_month');
            });
        }
    }

    public function down(): void
    {
        // Claims records: never dropped by a rollback.
    }
};
