<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Idle = no PERSON (App\Support\SessionRule): the last real tap or key the device reported, apart from
   Sanctum's last_used_at, which every background poll moves. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('personal_access_tokens', 'last_active_at')) {
            Schema::table('personal_access_tokens', function (Blueprint $t) {
                $t->timestamp('last_active_at')->nullable()->after('last_used_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('personal_access_tokens', 'last_active_at')) {
            Schema::table('personal_access_tokens', function (Blueprint $t) {
                $t->dropColumn('last_active_at');
            });
        }
    }
};
