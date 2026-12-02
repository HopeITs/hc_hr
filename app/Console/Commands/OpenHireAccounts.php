<?php

namespace App\Console\Commands;

use App\Models\Contract;
use App\Models\RecruitmentHiringConversion;
use App\Services\EmployeeActivation;
use Illuminate\Console\Command;
use Throwable;

/**
 * Each morning: the recruitment hires whose contract has started and who have
 * no account yet get one, with a temporary password HR hands over on the
 * first day (EmployeeActivation::openAccountOnStart, decided 2026-12-02).
 *
 * Recruitment hires only. Other staff get theirs when a contract is saved,
 * and the legacy backfill (employees:create-missing-accounts) stays apart.
 */
class OpenHireAccounts extends Command
{
    protected $signature = 'employees:open-hire-accounts';

    protected $description = 'Open the accounts of recruitment hires whose contract has started';

    public function handle(EmployeeActivation $activation): int
    {
        $opened = 0;

        RecruitmentHiringConversion::query()
            ->where('status', RecruitmentHiringConversion::STATUS_CONVERTED)
            ->whereNotNull('contract_id')
            ->whereHas('employee', fn ($employee) => $employee->where('is_active', true)->whereDoesntHave('account'))
            ->whereHas('contract', fn ($contract) => $contract->where('is_active', true)->whereDate('start_date', '<=', today()))
            ->with('contract')
            ->each(function (RecruitmentHiringConversion $conversion) use ($activation, &$opened): void {
                try {
                    if ($conversion->contract instanceof Contract
                        && $activation->openAccountOnStart($conversion->contract) === EmployeeActivation::RESULT_ACCOUNT_CREATED) {
                        $opened++;
                    }
                } catch (Throwable $exception) {
                    report($exception);
                }
            });

        $this->info("Accounts opened: {$opened}");

        return self::SUCCESS;
    }
}
