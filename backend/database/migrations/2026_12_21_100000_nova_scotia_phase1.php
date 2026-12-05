<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* NOVA SCOTIA, PHASE 1 (2026-12-05).
   - incident_ns: the Nova Scotia steps on an incident (category, the 24-hour licensee and Department steps, the 7-day
     summary report, the child protection referral). One row per incident; Alberta's columns on `incidents` untouched.
   - incident_staff_signatures: each staff member involved signs the summary report (Reg. s.30A(2)(b)(ii)).
   - licensing_notices: the copy to the Minister (Reg. s.46(3)).
   - staff_certifications.cert_type: the Nova Scotia classifications. Read from the live ENUM and only APPENDED (never
     removed or reordered), so a value another change added in the meantime is kept. */
return new class extends Migration
{
    private const NS_CERTS = ['NS_ECE_ENTRY', 'NS_ECE_L1', 'NS_ECE_L2', 'NS_ECE_L3', 'NS_SCHOOL_AGE', 'NS_ORIENTATION'];

    public function up(): void
    {
        if (! Schema::hasTable('incident_ns')) {
            Schema::create('incident_ns', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('incident_id')->unique();
                $t->unsignedBigInteger('agency_id')->index();
                $t->string('category', 20)->default('notable');
                $t->string('serious_type', 40)->nullable();
                $t->dateTime('parents_notified_at')->nullable();
                $t->dateTime('licensee_notified_at')->nullable();
                $t->dateTime('agency_aware_at')->nullable();
                $t->dateTime('department_advised_at')->nullable();
                $t->string('department_method', 20)->nullable();
                $t->string('department_reference', 120)->nullable();
                $t->unsignedBigInteger('department_by_id')->nullable();
                $t->dateTime('referral_at')->nullable();
                $t->string('referral_agency', 20)->nullable();
                $t->string('referral_reference', 120)->nullable();
                $t->unsignedBigInteger('referral_by_id')->nullable();
                $t->dateTime('protocol_department_at')->nullable();
                $t->dateTime('staff_signed_at')->nullable();
                $t->dateTime('parent_declined_at')->nullable();
                $t->string('parent_declined_reason', 500)->nullable();
                $t->dateTime('summary_filed_at')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('incident_staff_signatures')) {
            Schema::create('incident_staff_signatures', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('incident_id')->index();
                $t->unsignedBigInteger('user_id');
                $t->string('signed_name', 160);
                $t->mediumText('signature_data');
                $t->dateTime('signed_at');
                $t->string('ip_address', 64)->nullable();
                $t->string('signer_location', 160)->nullable();
                $t->timestamp('created_at')->nullable();
                $t->unique(['incident_id', 'user_id']);
            });
        }
        if (Schema::hasTable('licensing_notices') && ! Schema::hasColumn('licensing_notices', 'minister_copy_at')) {
            Schema::table('licensing_notices', function (Blueprint $t) {
                $t->dateTime('minister_copy_at')->nullable();
                $t->string('minister_copy_method', 20)->nullable();
                $t->string('minister_copy_note', 500)->nullable();
                $t->unsignedBigInteger('minister_copy_by_id')->nullable();
            });
        }

        $col = DB::select("SHOW COLUMNS FROM staff_certifications LIKE 'cert_type'")[0] ?? null;
        if ($col && preg_match("/^enum\((.*)\)$/i", (string) $col->Type, $m)) {
            $vals = str_getcsv($m[1], ',', "'");
            $add = array_values(array_diff(self::NS_CERTS, $vals));
            if ($add) {
                $all = array_merge($vals, $add);
                DB::statement('ALTER TABLE staff_certifications MODIFY cert_type ENUM(' . implode(',', array_map(fn ($v) => "'" . str_replace("'", "''", $v) . "'", $all)) . ') NOT NULL');
            }
        }
    }

    public function down(): void
    {
    }
};
