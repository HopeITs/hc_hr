<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When colleagues were told a new employee joined (NewColleagueWelcome).
 * Everyone who already has a contract was welcomed the old way, at the
 * contract's save, so they are marked now and the daily run never greets
 * them a second time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->timestamp('welcomed_at')->nullable();
        });

        DB::table('employees')
            ->whereExists(fn ($query) => $query->select(DB::raw(1))
                ->from('contracts')
                ->whereColumn('contracts.employee_id', 'employees.id'))
            ->update(['welcomed_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('welcomed_at');
        });
    }
};
