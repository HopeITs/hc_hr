<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Set on the decision that closed a refused offer once the replacement for
     * its seat was handled, so the replacement never runs twice for it.
     */
    public function up(): void
    {
        Schema::table('recruitment_application_decisions', function (Blueprint $table): void {
            $table->timestamp('replacement_handled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recruitment_application_decisions', function (Blueprint $table): void {
            $table->dropColumn('replacement_handled_at');
        });
    }
};
