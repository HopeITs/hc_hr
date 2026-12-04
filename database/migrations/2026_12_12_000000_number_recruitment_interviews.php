<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Interviews are numbered per application (Interview 1, 2, 3 …) instead of
 * HR picking a type, and get an optional objective.
 *
 * - interview_number: the next number of its application, fixed when the
 *   interview is created and never changed — not by a reschedule, an edit or
 *   a cancellation (interviews are never deleted, so there are no gaps to
 *   close either). The unique key (application_id, interview_number) is what
 *   makes two simultaneous schedulings unable to share a number.
 * - Existing interviews are numbered in the order they were created within
 *   their application: by id, which is that order and is never null (unlike
 *   created_at, which is nullable and ties at second resolution).
 * - objective: optional, a preset key (config recruitment.interviews.objectives)
 *   or HR's own words. An existing interview gets the preset its old type
 *   stood for (hr → hr_evaluation, technical → technical_assessment,
 *   final → final_interview); interview_type itself is kept as it was.
 * - interview_type becomes nullable: new interviews no longer have one.
 *
 * Changing a column rebuilds the table on SQLite, and dropping
 * recruitment_interviews there cascades into participants and evaluations.
 * So on SQLite the two column changes run only on an empty table (the test
 * suite, a fresh install); dev and production run MySQL.
 */
return new class extends Migration
{
    private const LEGACY_OBJECTIVES = [
        'hr' => 'hr_evaluation',
        'technical' => 'technical_assessment',
        'final' => 'final_interview',
    ];

    public function up(): void
    {
        Schema::table('recruitment_interviews', function (Blueprint $table) {
            $table->unsignedSmallInteger('interview_number')->nullable()->after('application_id');
            $table->string('objective', 120)->nullable()->after('interview_type');
        });

        $this->backfill();

        if ($this->canAlterColumns()) {
            Schema::table('recruitment_interviews', function (Blueprint $table) {
                $table->unsignedSmallInteger('interview_number')->nullable(false)->change();
                $table->string('interview_type', 60)->nullable()->change();
            });
        }

        Schema::table('recruitment_interviews', function (Blueprint $table) {
            $table->unique(['application_id', 'interview_number'], 'ri_application_number_uq');
        });
    }

    public function down(): void
    {
        Schema::table('recruitment_interviews', function (Blueprint $table) {
            $table->dropUnique('ri_application_number_uq');
        });

        Schema::table('recruitment_interviews', function (Blueprint $table) {
            $table->dropColumn(['interview_number', 'objective']);
        });

        // interview_type stays nullable: rows created after this migration have none.
    }

    private function backfill(): void
    {
        $applicationId = null;
        $number = 0;

        foreach (DB::table('recruitment_interviews')->orderBy('application_id')->orderBy('id')->select('id', 'application_id', 'interview_type')->get() as $row) {
            if ((int) $row->application_id !== $applicationId) {
                $applicationId = (int) $row->application_id;
                $number = 0;
            }

            DB::table('recruitment_interviews')->where('id', $row->id)->update([
                'interview_number' => ++$number,
                'objective' => self::LEGACY_OBJECTIVES[$row->interview_type] ?? null,
            ]);
        }
    }

    private function canAlterColumns(): bool
    {
        return DB::getDriverName() !== 'sqlite'
            || ! DB::table('recruitment_interviews')->exists();
    }
};
