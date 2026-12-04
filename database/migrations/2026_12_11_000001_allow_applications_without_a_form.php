<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M5: a campaign with no application stage (Center Keeper).
 *
 * HR adds the candidates by hand, so an application may have no form version,
 * no public link and no email, and an applicant may have no email. The
 * announcement link of such a campaign carries the advert and no form.
 * `added_by_user_id` names who added a candidate; it is also the source the
 * funnel report counts.
 *
 * Not in a transaction, on purpose (as M4's 2026_12_10_000002). On SQLite
 * `change()` rebuilds each table (create, copy, drop, rename), and other
 * tables point at these ones (recruitment_application_answers with ON DELETE
 * CASCADE). Laravel turns foreign keys off around the rebuild, but SQLite
 * ignores that pragma inside a transaction, so the drop would delete every
 * answer. Outside a transaction the pragma holds and nothing is touched.
 * On MySQL each change is an ordinary MODIFY.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::table('recruitment_applications', function (Blueprint $table) {
            $table->foreignId('form_version_id')->nullable()->change();
            $table->foreignId('public_link_id')->nullable()->change();
            $table->string('email_normalized', 191)->nullable()->change();
        });

        Schema::table('recruitment_applications', function (Blueprint $table) {
            $table->foreignId('added_by_user_id')->nullable();
            $table->index('added_by_user_id', 'rapp_added_by_idx');
            $table->foreign('added_by_user_id', 'rapp_added_by_fk')
                ->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('recruitment_applicants', function (Blueprint $table) {
            $table->string('email_normalized', 191)->nullable()->change();
        });

        Schema::table('public_recruitment_links', function (Blueprint $table) {
            $table->foreignId('form_version_id')->nullable()->change();
        });
    }

    /**
     * Only the new column goes. The columns stay nullable: rows written since
     * have no form, link or email to put back, and history is never rewritten
     * to fit a rollback.
     */
    public function down(): void
    {
        Schema::table('recruitment_applications', function (Blueprint $table) {
            // SQLite finds a foreign key by its columns only.
            $table->dropForeign(Schema::getConnection()->getDriverName() === 'sqlite' ? ['added_by_user_id'] : 'rapp_added_by_fk');
            $table->dropIndex('rapp_added_by_idx');
            $table->dropColumn('added_by_user_id');
        });
    }
};
