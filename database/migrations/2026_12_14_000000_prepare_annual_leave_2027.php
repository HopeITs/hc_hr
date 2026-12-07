<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Groundwork for the 2027 annual leave rules (docs/annual-leave-2027-tasks-ar.md).
 *
 * - contracts.leave_notice_at: the date a resignation or a termination was
 *   announced; accrual stops there (R3, R12).
 * - contracts.leave_carry_over: HR's choice after a gap of more than 30 days,
 *   'carry' or 'reset' (R10). Null when the question was never asked.
 * - leave_balances.deserved: integer → decimal(10,2), so half days and
 *   fractions of an hour are kept (R7, R8).
 *
 * The type change is skipped on SQLite. There change() rebuilds the whole
 * table, and leave_balances is referenced by leave_requests (restrict) and
 * attendance_months.credited_balance_id (null on delete): dropping the old
 * table during the rebuild would either be refused or null every credit link.
 * SQLite's type affinity keeps 17.5 as a REAL in an INTEGER column anyway,
 * which is all the suite needs. The same reasoning as
 * 2026_09_22_000000_encrypt_contract_pay_figures.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->date('leave_notice_at')->nullable();
            $table->string('leave_carry_over', 8)->nullable();
        });

        if ($this->columnTypeIsBinding()) {
            Schema::table('leave_balances', function (Blueprint $table) {
                $table->decimal('deserved', 10, 2)->change();
            });
        }
    }

    public function down(): void
    {
        // Back to whole hours: a fraction left in the column is rounded by the
        // database when it narrows (MySQL rounds half away from zero).
        if ($this->columnTypeIsBinding()) {
            Schema::table('leave_balances', function (Blueprint $table) {
                $table->integer('deserved')->change();
            });
        }

        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn(['leave_notice_at', 'leave_carry_over']);
        });
    }

    private function columnTypeIsBinding(): bool
    {
        return Schema::getConnection()->getDriverName() !== 'sqlite';
    }
};
