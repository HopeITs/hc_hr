<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who was told about a submitted version without being asked to decide it
 * (M3): the accountants of the request's city and HR Syria. One row per
 * person and version, so a retried submission cannot tell anybody twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL does not roll a CREATE TABLE back: a run that failed on a
        // constraint leaves the table behind, and the next run would stop on
        // "already exists". This migration is the table's only author.
        Schema::dropIfExists('recruitment_request_notified_parties');

        // The constraints are named by hand: with the `hchr_` prefix the
        // generated name of the version one is 68 characters, and MySQL
        // stops at 64.
        Schema::create('recruitment_request_notified_parties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')
                ->constrained('recruitment_requests', indexName: 'rrnp_request_fk')->cascadeOnDelete();
            $table->foreignId('request_version_id')->nullable()
                ->constrained('recruitment_request_versions', indexName: 'rrnp_version_fk')->cascadeOnDelete();
            $table->foreignId('user_id')
                ->constrained('users', indexName: 'rrnp_user_fk')->cascadeOnDelete();
            $table->string('party', 20);
            $table->timestamp('notified_at');

            $table->unique(['request_version_id', 'user_id', 'party'], 'rrnp_version_user_party_unique');
            $table->index(['request_id', 'party'], 'rrnp_request_party_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recruitment_request_notified_parties');
    }
};
