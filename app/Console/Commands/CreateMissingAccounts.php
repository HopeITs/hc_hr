<?php

namespace App\Console\Commands;

use App\Enums\ContractType;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\RecruitmentHiringConversion;
use App\Services\EmployeeActivation;
use Illuminate\Console\Command;

/**
 * Missing login accounts for active employees (T9) and legacy draft promotions (T13b).
 *
 * B5D-Q8 still holds for the system itself: accounts are made by
 * EmployeeActivation when a contract starts, never by a scheduled sweep. This
 * is the one-off HR runs by hand for people who slipped through (the June
 * import, contracts saved before activation existed). It lists by default;
 * `--apply` creates each account the way a contract would (work email from
 * the username, role "employee" active, password-setup email).
 *
 * Someone without a username or a running contract is only listed: the first
 * has no work email to log in with, the second gets an account at their
 * contract.
 *
 * A hire through recruitment is only listed too (decision 2026-11-27, T13c):
 * HR creates that account by hand from the hire page, so `--apply` must not
 * make it for them.
 */
class CreateMissingAccounts extends Command
{
    protected $signature = 'employees:create-missing-accounts
        {--include-inactive : Also include inactive employees with a running contract}
        {--dry-run : Preview without writes or emails, even if --apply is present}
        {--apply : Create the accounts and send the password-setup emails}';

    protected $description = 'Preview or backfill missing employee login accounts';

    public function handle(EmployeeActivation $activation): int
    {
        $apply = $this->option('apply') && ! $this->option('dry-run');
        $includeInactive = (bool) $this->option('include-inactive');
        $created = 0;

        $employees = Employee::query()
            ->completeRecords()
            ->whereDoesntHave('account')
            ->unless($includeInactive, fn ($query) => $query->where('employees.is_active', true));

        $recruitmentHires = RecruitmentHiringConversion::query()
            ->where('status', RecruitmentHiringConversion::STATUS_CONVERTED)
            ->whereNotNull('employee_id')
            ->pluck('employee_id');

        $eligible = 0;
        foreach ($employees->lazyById() as $employee) {
            $contract = Contract::query()
                ->activeNow()
                ->where('employee_id', $employee->id)
                ->where('type', '!=', ContractType::Draft)
                ->whereNull('terminated_at')
                ->latest('start_date')
                ->first();

            $label = sprintf('#%d %s', $employee->id, $employee->username ?: '(no username)');

            if ($contract === null && ! $employee->is_active) {
                continue;
            }

            if (blank($employee->username)) {
                $this->line("{$label}: skipped, no username to make a work email from");

                continue;
            }

            if ($recruitmentHires->contains($employee->id)) {
                $this->line("{$label}: skipped, hired through recruitment (HR creates this account by hand)");

                continue;
            }

            if ($contract === null) {
                $this->line("{$label}: skipped, no running contract (the account comes with the contract)");

                continue;
            }

            $eligible++;

            if (! $apply) {
                $this->line("{$label}: would get ".strtolower(trim($employee->username)).'@hcsyria.org');

                continue;
            }

            $result = $activation->activateForContract($contract);
            $created += $result === EmployeeActivation::RESULT_ACCOUNT_CREATED ? 1 : 0;
            $this->line("{$label}: {$result}");
        }

        $this->info($apply
            ? "{$created} account(s) created."
            : "{$eligible} employee(s) with a username and a running contract. Nothing was written; run with --apply to create accounts.");

        return self::SUCCESS;
    }
}
