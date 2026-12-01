<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** rel1201: when the source system (iLearn) released a payslip for KiddieTrac to email (App\Support\PayslipNotices). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payroll_documents', 'released_at')) {
            Schema::table('payroll_documents', function (Blueprint $t) {
                $t->timestamp('released_at')->nullable()->after('paid_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payroll_documents', 'released_at')) {
            Schema::table('payroll_documents', fn (Blueprint $t) => $t->dropColumn('released_at'));
        }
    }
};
