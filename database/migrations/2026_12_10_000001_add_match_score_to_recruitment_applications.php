<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M4: one match score per application, stored so the applicants list can
 * sort and filter on it and the automatic shortlist can rank by it.
 *
 * Added columns only: nothing is rebuilt, so this is safe on SQLite too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recruitment_applications', function (Blueprint $table) {
            // 0–100; null until the application has been scored.
            $table->unsignedTinyInteger('match_score')->nullable();
            // recruitment.cv.score_version at the time, so an old score stays explainable.
            $table->string('match_score_version', 20)->nullable();
            $table->dateTime('match_scored_at')->nullable();

            $table->index(['campaign_id', 'match_score'], 'ra_campaign_match_score_idx');
        });
    }

    public function down(): void
    {
        Schema::table('recruitment_applications', function (Blueprint $table) {
            $table->dropIndex('ra_campaign_match_score_idx');
            $table->dropColumn(['match_score', 'match_score_version', 'match_scored_at']);
        });
    }
};
