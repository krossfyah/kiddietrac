<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* COMPLAINTS LOG (2026-12-04). Any agency; Alberta family day home agencies send the month's complaints to the ministry
   (FDH Program Standard 2). One row per complaint: received -> investigated -> outcome told -> closed, with a timeline in
   complaint_events. Never deleted (records are kept); App\Http\Controllers\Api\ComplaintController. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('complaints')) {
            Schema::create('complaints', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('centre_id')->nullable()->index();
                $t->unsignedBigInteger('child_id')->nullable();
                $t->unsignedInteger('ref_no')->nullable();
                $t->dateTime('received_at');
                $t->unsignedBigInteger('received_by_id')->nullable();
                $t->string('how_received', 20)->nullable();
                $t->string('complainant_type', 20)->nullable();
                $t->string('complainant_name', 160)->nullable();
                $t->string('complainant_contact', 190)->nullable();
                $t->string('category', 30)->nullable();
                $t->text('summary');
                $t->string('status', 20)->default('open');
                $t->string('investigation_method', 20)->nullable();
                $t->dateTime('investigated_at')->nullable();
                $t->unsignedBigInteger('investigated_by_id')->nullable();
                $t->text('investigation_notes')->nullable();
                $t->string('outcome', 30)->nullable();
                $t->text('outcome_notes')->nullable();
                $t->text('action_taken')->nullable();
                $t->string('referred_to', 160)->nullable();
                $t->dateTime('complainant_told_at')->nullable();
                $t->dateTime('parent_told_at')->nullable();
                $t->dateTime('closed_at')->nullable();
                $t->unsignedBigInteger('closed_by_id')->nullable();
                $t->unsignedBigInteger('created_by_id')->nullable();
                $t->timestamps();
                $t->index(['agency_id', 'received_at']);
            });
        }
        if (! Schema::hasTable('complaint_events')) {
            Schema::create('complaint_events', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('complaint_id')->index();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('kind', 20);   // created | updated | note
                $t->text('body');
                $t->dateTime('created_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('complaint_events');
        Schema::dropIfExists('complaints');
    }
};
