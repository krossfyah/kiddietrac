<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * observations.client_ref (2026-12-04, #dupobs): the key the New observation form sends with every save, so a repeat
 * of the same save - a lost reply, a second tap - is the SAME observation (AiObservationController::save). Unique per
 * educator; NULL for rows saved before it existed and by callers that send none (MySQL allows many NULLs).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('observations', 'client_ref')) {
            return;
        }
        Schema::table('observations', function (Blueprint $t) {
            $t->string('client_ref', 64)->nullable()->after('recorded_by_id');
            $t->unique(['recorded_by_id', 'client_ref'], 'observations_recorder_client_ref_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('observations', 'client_ref')) {
            return;
        }
        Schema::table('observations', function (Blueprint $t) {
            $t->dropUnique('observations_recorder_client_ref_unique');
            $t->dropColumn('client_ref');
        });
    }
};
