<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* "Don't use AI for my child" (2026-12-04, App\Support\AiOptOut): the family's answer, when and who. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('families', 'ai_opt_out')) {
            return;
        }
        Schema::table('families', function (Blueprint $t) {
            $t->boolean('ai_opt_out')->default(false);
            $t->timestamp('ai_opt_out_at')->nullable();
            $t->unsignedBigInteger('ai_opt_out_by')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('families', 'ai_opt_out')) {
            return;
        }
        Schema::table('families', function (Blueprint $t) {
            $t->dropColumn(['ai_opt_out', 'ai_opt_out_at', 'ai_opt_out_by']);
        });
    }
};
