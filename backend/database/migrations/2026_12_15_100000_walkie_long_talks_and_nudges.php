<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 📻 Walkie-talkie (2026-11-29, Anthony: "need to be able to send unlimited number of seconds/minutes of a message" and
 * "need to add alert option to alert other side if they are not answering the walkie-talkie").
 *  - walkie_transmissions.audio MEDIUMTEXT -> LONGTEXT: a sealed recording is ~2.4x its raw size, so MEDIUMTEXT (16 MB)
 *    held only ~7 minutes; talks may now run up to Walkie::MAX_SECS (15 minutes).
 *  - walkie_nudges: the no-answer alerts (who, which channel / person, the people it went to). No audio. Kept a day.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE walkie_transmissions MODIFY audio LONGTEXT NULL');
        if (! Schema::hasTable('walkie_nudges')) {
            Schema::create('walkie_nudges', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id');
                $t->unsignedBigInteger('from_user_id');
                $t->string('channel', 40);
                $t->string('channel_label', 160)->nullable();
                $t->text('targets');
                $t->unsignedInteger('recipients')->default(0);
                $t->timestamp('created_at')->nullable();
                $t->index(['agency_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('walkie_nudges');
        DB::statement('ALTER TABLE walkie_transmissions MODIFY audio MEDIUMTEXT NULL');
    }
};
