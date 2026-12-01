<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credit on account (2026-12-01, App\Support\FamilyCredits): the part of a partner payment no open invoice could take,
 * keyed like that payment's mirror rows, used on the family's next invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('family_credits')) return;
        Schema::create('family_credits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agency_id');
            $t->unsignedBigInteger('family_id');
            $t->decimal('amount', 10, 2);
            $t->string('method', 40)->nullable();
            $t->string('reference_number', 120)->nullable();
            $t->date('paid_on')->nullable();
            $t->string('notes', 255)->nullable();
            $t->string('external_source', 40);
            $t->string('external_id', 120);
            $t->string('external_ref', 191);
            $t->timestamps();
            $t->unique(['external_source', 'external_id', 'external_ref'], 'family_credits_key');
            $t->index('family_id', 'family_credits_family');
            $t->index('agency_id', 'family_credits_agency');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('family_credits');
    }
};
