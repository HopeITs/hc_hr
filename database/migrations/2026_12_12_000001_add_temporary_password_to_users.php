<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A new account's first password (decided 2026-12-02): one per person, made
 * when the account is, shown to HR to hand over on the first day, changed by
 * the employee at their first sign-in, and gone once changed or expired. Kept
 * encrypted (APP_KEY) only so HR can read it back until then.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('temporary_password')->nullable();
            $table->timestamp('temporary_password_expires_at')->nullable();
            $table->boolean('must_change_password')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['temporary_password', 'temporary_password_expires_at', 'must_change_password']);
        });
    }
};
