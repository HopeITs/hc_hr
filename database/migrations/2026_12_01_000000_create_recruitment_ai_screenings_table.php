<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recruitment_ai_screenings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id');
            $table->foreignId('file_id')->nullable();
            $table->string('status', 30);
            $table->unsignedTinyInteger('score')->nullable();
            $table->string('suggestion', 20)->nullable();
            $table->string('reason_code', 60)->nullable();
            $table->text('summary')->nullable();
            $table->json('strengths_json')->nullable();
            $table->json('gaps_json')->nullable();
            $table->string('model', 80)->nullable();
            $table->string('prompt_version', 20)->nullable();
            $table->string('error', 191)->nullable();
            $table->timestamp('screened_at')->nullable();
            // Set when HR accepted the suggestion; the decision itself is in recruitment_application_decisions.
            $table->timestamp('applied_at')->nullable();
            $table->foreignId('applied_by_user_id')->nullable();
            $table->timestamps();

            $table->unique('application_id', 'rascr_application_uq');
            $table->index(['suggestion', 'score'], 'rascr_suggestion_score_idx');
            $table->foreign('application_id', 'rascr_application_fk')->references('id')->on('recruitment_applications')->cascadeOnDelete();
            $table->foreign('file_id', 'rascr_file_fk')->references('id')->on('recruitment_applicant_files')->nullOnDelete();
            $table->foreign('applied_by_user_id', 'rascr_applied_by_fk')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recruitment_ai_screenings');
    }
};
