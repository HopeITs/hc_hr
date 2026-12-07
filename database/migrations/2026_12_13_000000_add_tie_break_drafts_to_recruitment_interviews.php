<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M7 tie-break drafts: when automatic selection finds a tie, it creates one
 * interview per tied application in status awaiting_scheduling — no slot, no
 * place, no panel, nothing sent. HR schedules it later through the normal
 * workflow, and only then do the invitations go out.
 *
 * - scheduled_at and location_type become nullable: a draft has neither.
 * - tie_break_round: the round of the tie (vacancies.automatic_selection_tie.round).
 * - tie_break_after_interview_id: the candidate's baseline interview for that
 *   round (the tie's candidates[application_id]). With application_id it is
 *   the idempotency key — one draft per candidate per round. Normal
 *   interviews leave it null, and NULLs never collide in a unique index.
 *
 * Changing a column rebuilds the table on SQLite, and dropping
 * recruitment_interviews there cascades into participants and evaluations.
 * So on SQLite the column changes run only on an empty table (the test suite,
 * a fresh install), and the foreign key is MySQL-only, as in the earlier
 * interview migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recruitment_interviews', function (Blueprint $table) {
            $table->unsignedSmallInteger('tie_break_round')->nullable()->after('objective');
            $table->unsignedBigInteger('tie_break_after_interview_id')->nullable()->after('tie_break_round');
        });

        if ($this->canAlterColumns()) {
            Schema::table('recruitment_interviews', function (Blueprint $table) {
                $table->dateTime('scheduled_at')->nullable()->change();
                $table->string('location_type', 60)->nullable()->change();
            });
        }

        Schema::table('recruitment_interviews', function (Blueprint $table) {
            $table->unique(['application_id', 'tie_break_after_interview_id'], 'ri_tie_break_uq');
        });

        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('recruitment_interviews', function (Blueprint $table) {
                $table->foreign('tie_break_after_interview_id', 'ri_tie_break_after_fk')
                    ->references('id')->on('recruitment_interviews')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('recruitment_interviews', function (Blueprint $table) {
                $table->dropForeign('ri_tie_break_after_fk');
            });
        }

        Schema::table('recruitment_interviews', function (Blueprint $table) {
            $table->dropUnique('ri_tie_break_uq');
        });

        // Now that the self-reference is gone: the code before this migration
        // reads scheduled_at on every interview it lists. A row without one is
        // a draft never scheduled (waiting or cancelled): nothing hangs off it
        // and nothing was sent, so it is removed.
        DB::table('recruitment_interviews')->whereNull('scheduled_at')->delete();

        Schema::table('recruitment_interviews', function (Blueprint $table) {
            $table->dropColumn(['tie_break_round', 'tie_break_after_interview_id']);
        });

        // scheduled_at and location_type stay nullable (harmless once no row is null).
    }

    private function canAlterColumns(): bool
    {
        return DB::getDriverName() !== 'sqlite'
            || ! DB::table('recruitment_interviews')->exists();
    }
};
