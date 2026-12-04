<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alberta day homes, part 2 (2026-12-04):
 *  - home_own_children: the day home educator's own children, a BIRTH DATE ONLY per child (no names), against the
 *    home (centre). Counted in the Alberta age limits (App\Support\OwnChildren, RatioRules::albertaDayHome).
 *    Never deleted: removed_at / removed_by_id / removed_reason.
 *  - incidents.onsite_notice_at + onsite_notice_status: the high-risk incident on-site notice step
 *    ('posted' or 'not_needed' when licensing says it does not apply).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('home_own_children')) {
            Schema::create('home_own_children', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('centre_id')->index();
                $t->date('birth_date');
                $t->unsignedBigInteger('created_by_id')->nullable();
                $t->timestamp('removed_at')->nullable();
                $t->unsignedBigInteger('removed_by_id')->nullable();
                $t->string('removed_reason', 200)->nullable();
                $t->timestamps();
            });
        }
        Schema::table('incidents', function (Blueprint $t) {
            if (! Schema::hasColumn('incidents', 'onsite_notice_at')) $t->timestamp('onsite_notice_at')->nullable();
            if (! Schema::hasColumn('incidents', 'onsite_notice_status')) $t->string('onsite_notice_status', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('home_own_children');
        Schema::table('incidents', function (Blueprint $t) {
            foreach (['onsite_notice_at', 'onsite_notice_status'] as $c) if (Schema::hasColumn('incidents', $c)) $t->dropColumn($c);
        });
    }
};
