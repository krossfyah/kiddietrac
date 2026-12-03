<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A fingerprint / face that can START a sign-in (2026-12-03, Anthony: "when i register my biometrics ... and try to log
 * back in later it asks me again to re-register"). The phone's vault held only the session token, which the 9 h / 12 h
 * sign-in limit (SessionRule) ends; the unlock then replayed a dead token and wiped itself. Each enrolled phone now
 * holds its own key (hashed here), which BiometricController::signIn trades for a NEW sign-in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('biometric_enrolments', function (Blueprint $t) {
            if (! Schema::hasColumn('biometric_enrolments', 'key_hash')) $t->char('key_hash', 64)->nullable()->after('fingerprint');
            if (! Schema::hasColumn('biometric_enrolments', 'device_id')) $t->string('device_id', 64)->nullable()->after('key_hash');
            if (! Schema::hasColumn('biometric_enrolments', 'key_token_id')) $t->unsignedBigInteger('key_token_id')->nullable()->after('device_id');
            if (! Schema::hasColumn('biometric_enrolments', 'key_issued_at')) $t->timestamp('key_issued_at')->nullable()->after('key_token_id');
            if (! Schema::hasColumn('biometric_enrolments', 'key_used_at')) $t->timestamp('key_used_at')->nullable()->after('key_issued_at');
        });
        Schema::table('biometric_enrolments', function (Blueprint $t) {
            $t->index(['user_id', 'device_id'], 'bio_enrol_user_device');
            $t->index('key_token_id', 'bio_enrol_key_token');
        });
    }

    public function down(): void
    {
        Schema::table('biometric_enrolments', function (Blueprint $t) {
            $t->dropIndex('bio_enrol_user_device');
            $t->dropIndex('bio_enrol_key_token');
            $t->dropColumn(['key_hash', 'device_id', 'key_token_id', 'key_issued_at', 'key_used_at']);
        });
    }
};
