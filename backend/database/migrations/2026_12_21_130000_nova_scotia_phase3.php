<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* NOVA SCOTIA PHASE 3 (2026-12-05): parent committee, postings, child-file ticks, infant / toddler daily-record comments.
   App\Http\Controllers\Api\NsRecordsController. The family home monitoring forms use hcc_inspection_forms and
   ab_monitoring_alerts (form keys ns_*), the grants live in centres.settings / agencies.settings. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ns_committee_members')) {
            Schema::create('ns_committee_members', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('centre_id')->index();
                $t->string('name', 120);
                $t->string('kind', 20);          // parent | licensee | staff | provider | other
                $t->string('position', 80)->nullable();
                $t->date('joined_on')->nullable();
                $t->date('left_on')->nullable();
                $t->unsignedBigInteger('created_by_id')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('ns_committee_meetings')) {
            Schema::create('ns_committee_meetings', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('centre_id')->index();
                $t->date('held_on');
                $t->unsignedBigInteger('rsvp_event_id')->nullable();
                $t->unsignedBigInteger('minutes_document_id')->nullable();
                $t->text('notes')->nullable();
                $t->unsignedBigInteger('created_by_id')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('ns_postings')) {
            Schema::create('ns_postings', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('centre_id');
                $t->string('item', 40);
                $t->date('posted_on')->nullable();
                $t->string('note', 300)->nullable();
                $t->unsignedBigInteger('updated_by_id')->nullable();
                $t->timestamp('updated_at')->nullable();
                $t->unique(['centre_id', 'item']);
            });
        }
        if (! Schema::hasTable('ns_child_file_items')) {
            Schema::create('ns_child_file_items', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('child_id');
                $t->string('item', 40);
                $t->date('done_on')->nullable();
                $t->string('note', 300)->nullable();
                $t->unsignedBigInteger('by_id')->nullable();
                $t->timestamp('updated_at')->nullable();
                $t->unique(['child_id', 'item']);
            });
        }
        if (! Schema::hasTable('ns_daily_comments')) {
            Schema::create('ns_daily_comments', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('child_id');
                $t->date('on_date');
                $t->unsignedBigInteger('author_user_id');
                $t->string('author_kind', 10);   // parent | staff
                $t->text('body');
                $t->timestamp('created_at')->nullable();
                $t->index(['child_id', 'on_date']);
            });
        }
    }

    public function down(): void
    {
        foreach (['ns_daily_comments', 'ns_child_file_items', 'ns_postings', 'ns_committee_meetings', 'ns_committee_members'] as $t) Schema::dropIfExists($t);
    }
};
