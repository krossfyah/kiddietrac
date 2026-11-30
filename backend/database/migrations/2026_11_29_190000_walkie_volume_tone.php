<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 📻 WALKIE VOLUME + ALERT TONE (2026-11-29, Anthony: "add volume controls for walkie talk to allow user to control the
 * volume including mic volume and add more different tones for the walkie-talkie"). walkie_prefs.speaker_vol (0-200 %),
 * mic_vol (50-200 %) and tone (App\Support\Walkie::TONES) - the person's own, in My settings › Notifications ›
 * 📻 Walkie-talkie. 100 / 100 / classic = as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('walkie_prefs', function (Blueprint $t) {
            if (! Schema::hasColumn('walkie_prefs', 'speaker_vol')) $t->unsignedSmallInteger('speaker_vol')->default(100);
            if (! Schema::hasColumn('walkie_prefs', 'mic_vol')) $t->unsignedSmallInteger('mic_vol')->default(100);
            if (! Schema::hasColumn('walkie_prefs', 'tone')) $t->string('tone', 16)->default('classic');
        });
    }

    public function down(): void
    {
        Schema::table('walkie_prefs', function (Blueprint $t) {
            foreach (['speaker_vol', 'mic_vol', 'tone'] as $c) {
                if (Schema::hasColumn('walkie_prefs', $c)) $t->dropColumn($c);
            }
        });
    }
};
