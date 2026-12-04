<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* ADP EXPORT, PHASE A (2026-12-04). HR add-on (feature `hr`). App\Support\HrAdp + App\Http\Controllers\Api\HrAdpController.
   - hr_adp_numbers: each person's ADP employee number ("File #") in this agency, plus an optional ADP company code of
     their own (otherwise their centre's code, otherwise the agency's).
   - hr_adp_exports: every paydata file made: who, which period, how many rows, the totals, the SHA-256 of the exact bytes
     and where those bytes are kept (private disk), so a re-download is the very same file. Never deleted. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hr_adp_numbers')) {
            Schema::create('hr_adp_numbers', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id');
                $t->unsignedBigInteger('user_id');
                $t->string('file_number', 16)->nullable();
                $t->string('company_code', 10)->nullable();
                $t->unsignedBigInteger('updated_by_id')->nullable();
                $t->timestamps();
                $t->unique(['agency_id', 'user_id']);
                $t->index(['agency_id', 'file_number']);
            });
        }
        if (! Schema::hasTable('hr_adp_exports')) {
            Schema::create('hr_adp_exports', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->index();
                $t->string('product', 12);
                $t->date('period_from');
                $t->date('period_to');
                $t->string('batch_id', 16)->nullable();
                $t->string('file_name', 120);
                $t->string('file_path', 255);
                $t->string('mime', 60);
                $t->char('sha256', 64);
                $t->unsignedInteger('size')->default(0);
                $t->unsignedInteger('row_count')->default(0);
                $t->unsignedInteger('people')->default(0);
                $t->json('totals')->nullable();
                $t->json('skipped')->nullable();
                $t->json('settings')->nullable();
                $t->unsignedBigInteger('repeat_of_id')->nullable();
                $t->unsignedBigInteger('created_by_id')->nullable();
                $t->timestamps();
                $t->index(['agency_id', 'period_from', 'period_to']);
            });
        }
    }

    public function down(): void
    {
        // Export records are kept (they prove what was sent to ADP).
    }
};
