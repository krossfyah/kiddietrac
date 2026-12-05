<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* NOVA SCOTIA PHASE 2 (2026-12-05, centres): QIG worksheet staff placement + submitted snapshots, Child Care Subsidy
   monthly claim child details + submitted snapshots + reminder log. App\Support\NsFunding. Snapshots are append-only. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ns_qig_staff')) {
            Schema::create('ns_qig_staff', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id');
                $t->unsignedBigInteger('centre_id');
                $t->unsignedBigInteger('user_id');
                $t->string('position', 30)->nullable();   // ece | director | assistant_director | inclusion_coordinator | entry_level | untrained
                $t->unsignedTinyInteger('step')->nullable(); // 1-5 on the wage scale
                $t->boolean('app')->default(false);        // Advanced Practitioner Program premium
                $t->unsignedBigInteger('updated_by_id')->nullable();
                $t->timestamps();
                $t->unique(['centre_id', 'user_id']);
            });
        }
        if (! Schema::hasTable('ns_qig_records')) {
            Schema::create('ns_qig_records', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id');
                $t->unsignedBigInteger('centre_id')->index();
                $t->date('period_from');
                $t->date('period_to');
                $t->longText('data');
                $t->string('note', 120)->nullable();
                $t->unsignedBigInteger('submitted_by_id')->nullable();
                $t->timestamp('submitted_at')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('ns_subsidy_children')) {
            Schema::create('ns_subsidy_children', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id');
                $t->unsignedBigInteger('centre_id');
                $t->unsignedBigInteger('child_id')->unique();
                $t->string('client_id', 40)->nullable();      // the Department's Client ID number
                $t->string('type_of_care', 20)->nullable();   // full | part | after_school
                $t->boolean('extra_vacation')->default(false); // +5 days: shared custody / court-ordered access documented
                $t->unsignedTinyInteger('extra_sick_days')->default(0); // caseworker-approved sick days over 5 this month
                $t->string('extra_sick_month', 7)->nullable();
                $t->unsignedBigInteger('updated_by_id')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('ns_subsidy_claims')) {
            Schema::create('ns_subsidy_claims', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id');
                $t->unsignedBigInteger('centre_id')->index();
                $t->string('month', 7);
                $t->longText('lines');
                $t->text('totals');
                $t->unsignedBigInteger('submitted_by_id')->nullable();
                $t->timestamp('submitted_at')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('ns_subsidy_reminders')) {
            Schema::create('ns_subsidy_reminders', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('centre_id');
                $t->string('month', 7);
                $t->timestamp('sent_at')->nullable();
                $t->unique(['centre_id', 'month']);
            });
        }
    }

    public function down(): void
    {
    }
};
