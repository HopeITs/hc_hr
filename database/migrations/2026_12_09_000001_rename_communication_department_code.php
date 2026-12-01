<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Communication department's code is "CT", not "Comm": the code reads it
 * (delivering departments, team coverage, the Permissions Library). Renames
 * the row in place, so positions, contracts and default deliverers keep
 * pointing at the same department. Nothing happens where it is already "CT"
 * or there is no "Comm"; both codes present at once is refused, since the
 * code column is unique and merging two departments is not a rename.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rename('Comm', 'CT');
    }

    public function down(): void
    {
        $this->rename('CT', 'Comm');
    }

    private function rename(string $from, string $to): void
    {
        if (! DB::table('departments')->where('code', $from)->exists()) {
            return;
        }

        if (DB::table('departments')->where('code', $to)->exists()) {
            throw new RuntimeException("Departments \"{$from}\" and \"{$to}\" both exist: merge them by hand before renaming.");
        }

        DB::table('departments')->where('code', $from)->update(['code' => $to, 'updated_at' => now()]);
    }
};
