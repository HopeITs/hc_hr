<?php

namespace App\Services;

use App\Enums\ContractType as ContractTypeEnum;
use App\Models\Checklist;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * What a real contract starting does to its employee (B5, DEC-04, DEC-09;
 * docs/ux/employee-lifecycle.md §5.2 "C → A"):
 *
 *  - a complete volunteer awaiting their first contract becomes active;
 *  - a first real contract starts their onboarding journey (D4-I);
 *  - an employee without a login account gets one (work email from the
 *    username, role "employee") and a password-setup email — held while
 *    that mailbox is still an undelivered "Email" item, and sent when IT
 *    marks it delivered (scenario P6, finding 7). This is also how
 *    existing staff without an account get one: at their next contract, never
 *    in bulk (B5D-Q8).
 *
 * Idempotent and serialized on the employee row: a retried or concurrent
 * contract save activates once and creates one account. A Draft-type
 * reservation does neither, and a draft employee is never activated.
 */
class EmployeeActivation
{
    public const RESULT_NONE = 'none';

    public const RESULT_ACCOUNT_CREATED = 'account-created';

    /** The username's work email is already another account's login. */
    public const RESULT_EMAIL_TAKEN = 'email-taken';

    public function activateForContract(Contract $contract): string
    {
        if ((int) $contract->type === ContractTypeEnum::Draft || ! $contract->is_active) {
            return self::RESULT_NONE;
        }

        $result = DB::transaction(function () use ($contract): array {
            $employee = Employee::query()->lockForUpdate()->find($contract->employee_id);

            if (! $employee || $employee->isDraft()) {
                return [self::RESULT_NONE, null];
            }

            if (! $employee->is_active) {
                $employee->is_active = true;
                $employee->digital_id_token ??= Str::random(64);
                $employee->save();

                // D4-I: a first contract starts the onboarding journey (card,
                // orientation). Re-hired former staff are activated by hand
                // before their contract, so they never reach this branch.
                app(OnboardingJourneys::class)->startForContract($employee, $contract);
            }

            return $this->createAccountFor($employee);
        });

        [$outcome, $email] = $result;

        // After the commit: the account exists, so the link can be used.
        if ($outcome === self::RESULT_ACCOUNT_CREATED) {
            $this->sendPasswordSetup($email);
        }

        return $outcome;
    }

    public function ensureAccount(Employee $employee): string
    {
        $result = DB::transaction(function () use ($employee): array {
            $lockedEmployee = Employee::query()->lockForUpdate()->find($employee->getKey());

            if (! $lockedEmployee || $lockedEmployee->isDraft()) {
                return [self::RESULT_NONE, null];
            }

            return $this->createAccountFor($lockedEmployee);
        });

        [$outcome, $email] = $result;

        if ($outcome === self::RESULT_ACCOUNT_CREATED) {
            $this->sendPasswordSetup($email);
            app(OnboardingJourneys::class)->settle($employee->fresh());
        }

        return $outcome;
    }

    /**
     * The work mailbox is an "Email" item on the employee's electronics list
     * that IT has not delivered yet: a link sent now would go nowhere.
     */
    public function waitsForWorkEmail(Employee $employee): bool
    {
        return Checklist::query()
            ->where('employee_id', $employee->getKey())
            ->where(fn ($query) => $query->whereNull('delivered_status')->orWhere('delivered_status', '!=', 'delivered'))
            ->whereHas('item', fn ($query) => $query->where('name', 'Email'))
            ->exists();
    }

    /** Called when an item is delivered: the held link goes out once the mailbox exists. */
    public function releaseHeldPasswordSetup(Employee $employee): bool
    {
        $user = $employee->account()->first();

        if (! $user || $user->password_setup_held_at === null || $this->waitsForWorkEmail($employee)) {
            return false;
        }

        $user->forceFill(['password_setup_held_at' => null])->save();
        Password::sendResetLink(['email' => $user->email]);

        return true;
    }

    private function sendPasswordSetup(string $email): void
    {
        $user = User::query()->where('email', $email)->first();

        if ($user?->profile && $this->waitsForWorkEmail($user->profile)) {
            $user->forceFill(['password_setup_held_at' => now()])->save();

            return;
        }

        Password::sendResetLink(['email' => $email]);
    }

    /** @return array{0: string, 1: ?string} */
    private function createAccountFor(Employee $employee): array
    {
        if ($employee->account()->exists()) {
            return [self::RESULT_NONE, null];
        }

        $username = strtolower(trim((string) $employee->username));

        if ($username === '') {
            return [self::RESULT_NONE, null];
        }

        $email = $username.'@hcsyria.org';

        if (User::query()->where('email', $email)->exists()) {
            Log::warning('Employee activation: work email already in use, no account created.', ['employee_id' => $employee->id]);

            return [self::RESULT_EMAIL_TAKEN, null];
        }

        $user = User::create([
            'email' => $email,
            'password' => Hash::make(Str::password(64)),
            'employee_id' => $employee->id,
        ]);

        if ($role = Role::query()->where('name', 'employee')->first()) {
            $user->assignRole($role);
            // The pivot defaults to inactive; a new account's only role is its active one (T9).
            $user->roles()->updateExistingPivot($role->id, ['is_active' => true]);
        }

        return [self::RESULT_ACCOUNT_CREATED, $email];
    }
}
