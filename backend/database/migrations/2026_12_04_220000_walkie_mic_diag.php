<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Walkie-talkie microphone diagnostics per talk (2026-12-04, after Safia's talk #372 arrived mostly silent). What the
 * speaker's browser/app actually applied (noise suppression, echo cancelling, auto gain, sample rate), how long the
 * microphone gave nothing at the start, how much of the raw input was digital near-zero, a short hash of the
 * microphone's name, and the app build. No audio, no names. Goes with the talk (retention).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('walkie_transmissions') && ! Schema::hasColumn('walkie_transmissions', 'mic_diag')) {
            Schema::table('walkie_transmissions', function (Blueprint $t) { $t->string('mic_diag', 400)->nullable(); });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('walkie_transmissions', 'mic_diag')) {
            Schema::table('walkie_transmissions', function (Blueprint $t) { $t->dropColumn('mic_diag'); });
        }
    }
};
