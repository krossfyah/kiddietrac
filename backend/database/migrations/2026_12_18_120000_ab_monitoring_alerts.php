<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Alberta day home monitoring cycle (2026-12-04): one bell per home, checklist, due date and stage (due_soon / overdue). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ab_monitoring_alerts')) return;
        Schema::create('ab_monitoring_alerts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agency_id')->index();
            $t->unsignedBigInteger('centre_id');
            $t->string('form_type', 40);
            $t->date('due_on');
            $t->string('stage', 16);
            $t->timestamp('sent_at')->nullable();
            $t->unique(['centre_id', 'form_type', 'due_on', 'stage'], 'ab_mon_alert_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ab_monitoring_alerts');
    }
};
