<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* OWN CHILDREN AWAY TODAY (2026-12-05, Nova Scotia family homes - Anthony: the provider's own children count toward the 7
   only while they are in the home). One row = this own child is away on this day, all day or from / until a time.
   App\Support\OwnChildren::monthsPresent leaves them out. Alberta does not read it. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('home_own_children_away')) return;
        Schema::create('home_own_children_away', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('own_child_id');
            $t->unsignedBigInteger('centre_id')->index();
            $t->unsignedBigInteger('agency_id');
            $t->date('on_date');
            $t->time('from_time')->nullable();
            $t->time('until_time')->nullable();
            $t->unsignedBigInteger('created_by_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->unique(['own_child_id', 'on_date']);
        });
    }

    public function down(): void
    {
    }
};
