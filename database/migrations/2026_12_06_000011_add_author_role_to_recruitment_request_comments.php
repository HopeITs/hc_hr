<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The role a note was written under, kept as written: a person's role today is
 * not the role they held when they wrote it (M3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recruitment_request_comments', function (Blueprint $table) {
            $table->string('author_role', 60)->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('recruitment_request_comments', function (Blueprint $table) {
            $table->dropColumn('author_role');
        });
    }
};
