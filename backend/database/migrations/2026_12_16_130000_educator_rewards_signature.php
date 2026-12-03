<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* The award certificate carries the sender's own signature (2026-12-02, Anthony: "going forward award for educator should
   contain signature from admin on the award itself"), kept with the award so it can be viewed, printed, downloaded and
   resent from the award history exactly as sent. cert = {signer:{user_id,first,title}, date, sig_method, sig_use_id, ip}. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('educator_rewards', function (Blueprint $t) {
            if (! Schema::hasColumn('educator_rewards', 'signature')) $t->mediumText('signature')->nullable();
            if (! Schema::hasColumn('educator_rewards', 'cert')) $t->text('cert')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('educator_rewards', fn (Blueprint $t) => $t->dropColumn(['signature', 'cert']));
    }
};
