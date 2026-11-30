<?php

namespace App\Services;

use App\Enums\ContractType;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\NewEmployeeWelcome;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * "Let's welcome X to the team" (scenario P6, finding 8).
 *
 * It used to go to the whole city the moment the first contract was saved,
 * five weeks before the person started. Now it goes on the day their first
 * contract starts, and to the people they will work with: staff of the same
 * city on a position in the same department. A position with no department
 * falls back to the city, as before.
 *
 * employees.welcomed_at makes it once only: the contract page, the hire and
 * the daily run (employees:send-welcomes) may all reach the same person.
 */
class NewColleagueWelcome
{
    /** Called after a contract is saved: welcomes now when it already started, else leaves it to the daily run. */
    public function forContract(Contract $contract): void
    {
        $employee = $contract->employee;

        if (! $employee || $employee->welcomed_at !== null || ! $this->isFirstContract($employee, $contract)) {
            return;
        }

        if ($contract->start_date === null || $contract->start_date->isAfter(today())) {
            return;
        }

        $this->send($employee, $contract);
    }

    /** The daily run: every first contract that has started and nobody was told about. */
    public function sendDue(): int
    {
        $sent = 0;

        Employee::query()
            ->whereNull('welcomed_at')
            ->where('is_active', true)
            ->whereHas('allContracts', fn (Builder $query) => $query
                ->where('is_active', true)
                ->where('type', '!=', ContractType::Draft)
                ->whereDate('start_date', '<=', today()))
            ->chunkById(100, function ($employees) use (&$sent): void {
                foreach ($employees as $employee) {
                    $contract = $employee->allContracts()->orderBy('start_date')->orderBy('id')->first();

                    if ($contract && $this->isFirstContract($employee, $contract)) {
                        $sent += (int) $this->send($employee, $contract);
                    }
                }
            });

        return $sent;
    }

    /** @return Builder<User> */
    public function recipients(Employee $employee, Contract $contract): Builder
    {
        $departmentId = $contract->position?->department_id;
        $query = User::broadcastRecipientsQuery($employee->city_id)
            ->where('employee_id', '!=', $employee->getKey());

        if ($departmentId === null) {
            return $query;
        }

        return $query->whereHas('profile.contracts.position', fn (Builder $position) => $position
            ->where('department_id', $departmentId));
    }

    private function isFirstContract(Employee $employee, Contract $contract): bool
    {
        return $employee->allContracts()->count() === 1
            && (int) $contract->type !== ContractType::Draft
            && $contract->is_active;
    }

    private function send(Employee $employee, Contract $contract): bool
    {
        // Claimed first, so two runs never welcome the same person twice.
        $claimed = DB::table('employees')
            ->where('id', $employee->getKey())
            ->whereNull('welcomed_at')
            ->update(['welcomed_at' => now()]);
        if ($claimed === 0) {
            return false;
        }

        $employee->welcomed_at = now();
        $notification = new NewEmployeeWelcome($employee);

        $this->recipients($employee, $contract)->chunkById(100, function ($users) use ($notification): void {
            \Illuminate\Support\Facades\Notification::send($users, $notification);
        });

        return true;
    }
}
