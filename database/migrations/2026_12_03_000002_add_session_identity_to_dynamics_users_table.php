<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * personnel_number = Dynamics `Data.Worker` from login (e.g. "S-00000118").
 * It is the identity used to show each employee ONLY their own incentive rows.
 *
 * dynamics_token_hash = sha256 of the Dynamics session token returned at login,
 * so endpoints that read our local DB (not Dynamics) can still prove the
 * caller holds the session that Dynamics issued — the raw token is never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dynamics_users', function (Blueprint $table) {
            $table->string('personnel_number', 64)->nullable()->after('mobile')->index();
            $table->char('dynamics_token_hash', 64)->nullable()->after('personnel_number');
            $table->timestamp('dynamics_session_at')->nullable()->after('dynamics_token_hash');
        });
    }

    public function down(): void
    {
        Schema::table('dynamics_users', function (Blueprint $table) {
            $table->dropIndex(['personnel_number']);
            $table->dropColumn(['personnel_number', 'dynamics_token_hash', 'dynamics_session_at']);
        });
    }
};
