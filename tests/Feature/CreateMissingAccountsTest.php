<?php

namespace Tests\Feature;

use App\Enums\ContractType;
use App\Models\City;
use App\Models\Role;
use App\Models\User;
use App\Services\EmployeeActivation;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesContractFixtures;
use Tests\TestCase;

/**
 * T9 (scenario run 2026-11-26): a new account's role is its active one, and
 * HR can give an account, once and by hand, to active employees who never got
 * one (HR decision 2026-11-26; B5D-Q8 still rules out a scheduled sweep).
 */
class CreateMissingAccountsTest extends TestCase
{
    use CreatesContractFixtures, RefreshDatabase;

    private City $city;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Role::findOrCreate('employee', 'web');
        $this->city = $this->makeCity('ALP', '001');
    }

    public function test_an_account_made_at_activation_has_its_employee_role_active(): void
    {
        $employee = $this->makeEmployee($this->city, 't9.new', ['is_active' => false]);
        $contract = $this->makeContractFor($employee, ['start_date' => now()->subDay(), 'end_date' => now()->addYear()]);

        $this->assertSame(EmployeeActivation::RESULT_ACCOUNT_CREATED, app(EmployeeActivation::class)->activateForContract($contract));

        $user = User::query()->where('employee_id', $employee->id)->firstOrFail();
        $this->assertSame('employee', $user->myRole());
        $this->assertTrue($user->roles()->wherePivot('is_active', true)->exists());
    }

    public function test_the_command_lists_by_default_and_writes_nothing(): void
    {
        $employee = $this->makeEmployee($this->city, 't9.listed');
        $this->makeContractFor($employee, ['start_date' => now()->subDay(), 'end_date' => now()->addYear()]);

        $this->artisan('employees:create-missing-accounts')
            ->expectsOutputToContain('t9.listed@hcsyria.org')
            ->assertSuccessful();

        $this->assertFalse(User::query()->where('employee_id', $employee->id)->exists());
        Notification::assertNothingSent();
    }

    public function test_apply_creates_accounts_only_for_a_username_and_a_running_contract(): void
    {
        $ready = $this->makeEmployee($this->city, 't9.ready');
        $this->makeContractFor($ready, ['start_date' => now()->subDay(), 'end_date' => now()->addYear()]);
        $noContract = $this->makeEmployee($this->city, 't9.nocontract');
        $noUsername = $this->makeEmployee($this->city, 't9.tmp');
        // NULL on hr_db (the June import); the test schema says NOT NULL.
        $noUsername->forceFill(['username' => ''])->saveQuietly();
        $this->makeContractFor($noUsername, ['start_date' => now()->subDay(), 'end_date' => now()->addYear()]);

        $this->artisan('employees:create-missing-accounts', ['--apply' => true])->assertSuccessful();

        $account = User::query()->where('employee_id', $ready->id)->firstOrFail();
        $this->assertSame('t9.ready@hcsyria.org', $account->email);
        $this->assertTrue($account->roles()->wherePivot('is_active', true)->exists());
        Notification::assertSentTo($account, ResetPassword::class);

        $this->assertFalse(User::query()->where('employee_id', $noContract->id)->exists());
        $this->assertFalse(User::query()->where('employee_id', $noUsername->id)->exists());
    }

    public function test_inactive_backfill_is_opt_in_and_dry_run_never_activates_or_sends_mail(): void
    {
        $employee = $this->makeEmployee($this->city, 't13b.legacy', ['is_active' => false]);
        $running = ['start_date' => now()->subDay(), 'end_date' => now()->addYear()];
        $this->makeContractFor($employee, $running + ['type' => ContractType::FullTime]);
        $draftOnly = $this->makeEmployee($this->city, 't13b.draft', ['is_active' => false]);
        $this->makeContractFor($draftOnly, $running + ['type' => ContractType::Draft]);
        $future = $this->makeEmployee($this->city, 't13b.future', ['is_active' => false]);
        $this->makeContractFor($future, [...$running, 'start_date' => now()->addDay()]);
        $terminated = $this->makeEmployee($this->city, 't13b.terminated', ['is_active' => false]);
        $this->makeContractFor($terminated, $running + ['terminated_at' => now()->subDay()]);

        $this->artisan('employees:create-missing-accounts', ['--apply' => true])
            ->expectsOutput('0 account(s) created.')
            ->assertSuccessful();

        $this->artisan('employees:create-missing-accounts', ['--include-inactive' => true, '--dry-run' => true, '--apply' => true])
            ->expectsOutputToContain('t13b.legacy@hcsyria.org')
            ->assertSuccessful();

        $this->assertFalse($employee->fresh()->is_active);
        $this->assertDatabaseEmpty('users');
        Notification::assertNothingSent();

        $options = ['--include-inactive' => true, '--apply' => true];
        $this->artisan('employees:create-missing-accounts', $options)
            ->expectsOutput('1 account(s) created.')
            ->assertSuccessful();

        $this->assertTrue($employee->fresh()->is_active);
        $account = User::query()->sole();
        $this->assertSame($employee->id, $account->employee_id);
        Notification::assertSentTo($account, ResetPassword::class);

        $this->artisan('employees:create-missing-accounts', $options)
            ->expectsOutput('0 account(s) created.')
            ->assertSuccessful();
    }
}
