<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M4: the automatic shortlist.
 *
 * - A decision may have no human actor: the system shortlists and archives
 *   when a campaign closes (decided_by_user_id null = "system").
 * - The campaign keeps when ranking started waiting for CVs still being
 *   read, when it ran, and what it did, for the campaign page.
 *
 * Not in a transaction, on purpose. On SQLite `change()` rebuilds the
 * decisions table (create, copy, drop, rename), and
 * recruitment_rejection_notices.decision_id points at it with ON DELETE SET
 * NULL. Laravel turns foreign keys off around the rebuild, but SQLite ignores
 * that pragma inside a transaction, so the drop would null every notice's
 * decision. Outside a transaction the pragma holds and nothing is touched.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::table('recruitment_application_decisions', function (Blueprint $table) {
            $table->foreignId('decided_by_user_id')->nullable()->change();
        });

        Schema::table('hiring_campaigns', function (Blueprint $table) {
            $table->dateTime('auto_shortlist_pending_since')->nullable();
            $table->dateTime('auto_shortlist_ran_at')->nullable();
            $table->json('auto_shortlist_summary_json')->nullable();
        });
    }

    /**
     * The decision actor stays nullable: system decisions written since have
     * no user to put back, and history is never rewritten to fit a rollback.
     */
    public function down(): void
    {
        Schema::table('hiring_campaigns', function (Blueprint $table) {
            $table->dropColumn(['auto_shortlist_pending_since', 'auto_shortlist_ran_at', 'auto_shortlist_summary_json']);
        });
    }
};
