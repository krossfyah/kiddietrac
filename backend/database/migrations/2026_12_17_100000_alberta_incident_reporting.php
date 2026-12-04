<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Alberta reportable incidents (2026-12-04): the type, the Child Care Connect report (the existing, never-used
   reported_to_ministry_at plus how / reference / who), the written report, the agency investigation clock, and a
   ledger so each deadline bell goes out once. App\Support\AlbertaIncidents. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('incidents', function (Blueprint $t) {
            if (! Schema::hasColumn('incidents', 'ab_reportable_type')) $t->string('ab_reportable_type', 40)->nullable()->after('is_serious_occurrence');
            if (! Schema::hasColumn('incidents', 'ministry_report_method')) $t->string('ministry_report_method', 20)->nullable()->after('reported_to_ministry_at');
            if (! Schema::hasColumn('incidents', 'ministry_reference')) $t->string('ministry_reference', 120)->nullable()->after('ministry_report_method');
            if (! Schema::hasColumn('incidents', 'ministry_reported_by_id')) $t->unsignedBigInteger('ministry_reported_by_id')->nullable()->after('ministry_reference');
            if (! Schema::hasColumn('incidents', 'ministry_written_at')) $t->dateTime('ministry_written_at')->nullable()->after('ministry_reported_by_id');
            if (! Schema::hasColumn('incidents', 'investigation_requested_at')) $t->dateTime('investigation_requested_at')->nullable()->after('ministry_written_at');
            if (! Schema::hasColumn('incidents', 'investigation_inspected_at')) $t->dateTime('investigation_inspected_at')->nullable()->after('investigation_requested_at');
            if (! Schema::hasColumn('incidents', 'investigation_final_at')) $t->dateTime('investigation_final_at')->nullable()->after('investigation_inspected_at');
        });
        if (! Schema::hasTable('incident_deadline_alerts')) {
            Schema::create('incident_deadline_alerts', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('incident_id');
                $t->string('step', 40);
                $t->string('stage', 20);   // due_soon | overdue
                $t->dateTime('sent_at');
                $t->unique(['incident_id', 'step', 'stage']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('incident_deadline_alerts');
        Schema::table('incidents', function (Blueprint $t) {
            foreach (['ab_reportable_type', 'ministry_report_method', 'ministry_reference', 'ministry_reported_by_id', 'ministry_written_at',
                'investigation_requested_at', 'investigation_inspected_at', 'investigation_final_at'] as $c) {
                if (Schema::hasColumn('incidents', $c)) $t->dropColumn($c);
            }
        });
    }
};
