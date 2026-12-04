<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* LICENSING NOTICES WITH PROOF OF DELIVERY (2026-12-04). Alberta (FDH Standards 6D and 7D; ELCC Act s.18.921/18.922,
   Reg. s.6.4): a report, variation, condition, order to remedy, probationary licence, cancellation or administrative
   penalty from the Statutory Director goes to the affected educators within 2 days and the parents within 3, and the
   agency keeps proof it was sent. One row per notice received; the sends ride on announcements (bell, push, email). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('licensing_notices')) return;
        Schema::create('licensing_notices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agency_id')->index();
            $t->unsignedBigInteger('centre_id')->nullable()->index();   // null = the agency as a whole
            $t->string('kind', 30);
            $t->string('title', 200);
            $t->text('summary')->nullable();
            $t->date('received_on');
            $t->string('pdf_path', 255)->nullable();
            $t->string('pdf_name', 200)->nullable();
            $t->unsignedInteger('pdf_size')->nullable();
            $t->boolean('to_educators')->default(true);
            $t->boolean('to_parents')->default(true);
            $t->date('educators_due_on')->nullable();
            $t->date('parents_due_on')->nullable();
            $t->timestamp('educators_sent_at')->nullable();
            $t->timestamp('parents_sent_at')->nullable();
            $t->unsignedBigInteger('educators_announcement_id')->nullable();
            $t->unsignedBigInteger('parents_announcement_id')->nullable();
            $t->unsignedInteger('educators_reached')->nullable();
            $t->unsignedInteger('parents_reached')->nullable();
            $t->timestamp('educators_alerted_at')->nullable();
            $t->timestamp('parents_alerted_at')->nullable();
            $t->text('other_delivery')->nullable();   // posted in the home, handed out on paper, mailed ...
            $t->unsignedBigInteger('created_by_id')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('licensing_notices');
    }
};
