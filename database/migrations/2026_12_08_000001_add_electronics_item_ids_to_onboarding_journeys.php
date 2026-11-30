<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which electronics a new employee is asked for at onboarding: HR unticks on
 * the hire page what this person does not need, and the choice is kept on
 * their journey. Null means every electronics item, as before, so nothing
 * changes for journeys that already exist or start outside a hire.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onboarding_journeys', function (Blueprint $table) {
            $table->json('electronics_item_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('onboarding_journeys', function (Blueprint $table) {
            $table->dropColumn('electronics_item_ids');
        });
    }
};
