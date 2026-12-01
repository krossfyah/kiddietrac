<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Personal booking links for the KiddieTrac team (2026-12-01, App\Support\BookingLinks): www.kiddietrac.com/book/<slug>.
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('sales_booking_links')) {
            Schema::create('sales_booking_links', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->unique();
                $t->string('slug', 40)->unique();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_booking_links');
    }
};
