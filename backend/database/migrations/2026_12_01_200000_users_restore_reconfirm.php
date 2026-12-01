<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* A restored family re-confirms everything (rrc1201, App\Support\RestoreReconfirm): when it was asked, for which family,
   and the photos on file at that moment (an existing photo no longer counts). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'reconfirm_required_at')) return;
        Schema::table('users', function (Blueprint $t) {
            $t->timestamp('reconfirm_required_at')->nullable()->after('onboarded_at');
            $t->unsignedBigInteger('reconfirm_family_id')->nullable()->after('reconfirm_required_at');
            $t->text('reconfirm_photos')->nullable()->after('reconfirm_family_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'reconfirm_required_at')) return;
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['reconfirm_required_at', 'reconfirm_family_id', 'reconfirm_photos']);
        });
    }
};
