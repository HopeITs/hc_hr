<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['recruitment_interview_evaluations', 'recruitment_interview_evaluation_revisions'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->json('indicator_answers')->nullable();
            });
        }

        Schema::table('recruitment_application_flags', function (Blueprint $table): void {
            $table->json('indicator_snapshot')->nullable();
        });
    }
};
