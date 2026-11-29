<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 📻 CUSTOM WALKIE CHANNELS (2026-11-28, Anthony: "have the ability to create new custom channels for walkie talkie to
 * add people to a channel"). App\Support\Walkie::customChannels / customMembers.
 *
 *  walkie_channels         one channel an agency admin or a centre director made: its name and icon, and its SCOPE -
 *                          scope_centres NULL = agency-wide (made by an admin), or the JSON list of centre ids of the
 *                          director who saved it (a member outside those centres and their leaders never hears it).
 *                          Deleted channels keep the row (deleted_at) so old Recent talks keep their label.
 *  walkie_channel_members  who is in it. Re-checked at every talk: only people still on the agency's staff and
 *                          inside the channel's scope hear it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('walkie_channels')) {
            Schema::create('walkie_channels', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->index();
                $t->string('name', 60);
                $t->string('icon', 16)->default('📻');
                $t->text('scope_centres')->nullable();          // NULL = agency-wide; else JSON [centre ids]
                $t->unsignedBigInteger('created_by')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->dateTime('deleted_at')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('walkie_channel_members')) {
            Schema::create('walkie_channel_members', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('channel_id');
                $t->unsignedBigInteger('user_id')->index();
                $t->unsignedBigInteger('added_by')->nullable();
                $t->dateTime('created_at')->nullable();
                $t->unique(['channel_id', 'user_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('walkie_channel_members');
        Schema::dropIfExists('walkie_channels');
    }
};
