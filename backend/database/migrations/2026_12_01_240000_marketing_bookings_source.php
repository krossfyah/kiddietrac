<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Where a website booking came from (2026-12-01): /book?src=signature|ooo; null = the website itself.
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('marketing_bookings', 'source')) {
            Schema::table('marketing_bookings', function (Blueprint $t) { $t->string('source', 30)->nullable()->after('lang'); });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('marketing_bookings', 'source')) {
            Schema::table('marketing_bookings', function (Blueprint $t) { $t->dropColumn('source'); });
        }
    }
};
