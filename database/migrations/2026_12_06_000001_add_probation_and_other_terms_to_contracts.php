<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a hire's accepted offer said about probation and any other terms,
     * carried onto the contract it becomes. Both nullable: a contract HR typed
     * in has neither, and its print keeps the wording it always had (the
     * service contract's "first three months").
     */
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->unsignedSmallInteger('probation_days')->nullable()->after('auto_renew');
            $table->text('other_terms')->nullable()->after('probation_days');
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn(['probation_days', 'other_terms']);
        });
    }
};
