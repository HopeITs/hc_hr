<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which electronics a new employee is asked for at onboarding. A position
 * names the items its holders need; the hire page starts from that list and
 * HR may change it for the one person, and what was decided is kept on their
 * journey. Null means every electronics item, as before, so nothing changes
 * for positions and journeys that already exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('positions', function (Blueprint $table) {
            $table->json('onboarding_electronics')->nullable();
        });

        Schema::table('onboarding_journeys', function (Blueprint $table) {
            $table->json('electronics_item_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('onboarding_journeys', function (Blueprint $table) {
            $table->dropColumn('electronics_item_ids');
        });

        Schema::table('positions', function (Blueprint $table) {
            $table->dropColumn('onboarding_electronics');
        });
    }
};
