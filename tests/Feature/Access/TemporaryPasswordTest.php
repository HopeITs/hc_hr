<?php

namespace Tests\Feature\Access;

use App\Livewire\Auth\Login;
use App\Livewire\Employee\OnboardingJourneyPanel;
use App\Livewire\Settings\Password as PasswordSettings;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Services\EmployeeActivation;
use App\Support\AccessPermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * A new account's first password (decided 2026-12-02): one of its own, shown
 * to HR to hand over, changed at the first sign-in before anything else, and
 * unreadable once changed or expired. Never one password for every account.
 */
class TemporaryPasswordTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private ?\App\Models\City $city = null;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('en');
        Notification::fake();
        Role::findOrCreate('employee', 'web');
    }

    public function test_each_new_account_gets_its_own_temporary_password(): void
    {
        $first = $this->newAccount('first.person');
        $second = $this->newAccount('second.person');

        $this->assertMatchesRegularExpression('/^[a-z2-9]{4}-[a-z2-9]{4}-[a-z2-9]{4}$/', $first->handableTemporaryPassword());
        $this->assertNotSame($first->handableTemporaryPassword(), $second->handableTemporaryPassword());
        $this->assertTrue(Hash::check($first->handableTemporaryPassword(), $first->password));
        $this->assertTrue($first->must_change_password);
        $this->assertTrue($first->temporary_password_expires_at->between(now()->addDays(13), now()->addDays(15)));
        $this->assertArrayNotHasKey('temporary_password', $first->toArray(), 'Never serialized.');
    }

    public function test_every_page_leads_to_the_password_page_until_it_is_changed(): void
    {
        $account = $this->newAccount('new.person');
        $temporary = $account->handableTemporaryPassword();

        $this->actingAs($account)->get(route('dashboard'))->assertRedirect(route('settings.password'));
        $this->actingAs($account)->get(route('settings.password'))->assertOk()->assertSee('temporary-password-notice', false);

        Livewire::actingAs($account)->test(PasswordSettings::class)
            ->set('current_password', $temporary)
            ->set('password', 'Hope-Center-2026!x')
            ->set('password_confirmation', 'Hope-Center-2026!x')
            ->call('updatePassword')
            ->assertHasNoErrors();

        $account->refresh();
        $this->assertFalse($account->must_change_password);
        $this->assertNull($account->temporary_password);
        $this->assertNull($account->handableTemporaryPassword());
        $this->actingAs($account)->get(route('dashboard'))->assertOk();
    }

    public function test_an_expired_temporary_password_does_not_sign_in(): void
    {
        $account = $this->newAccount('late.person');
        $temporary = $account->handableTemporaryPassword();

        $this->travel(15)->days();

        Livewire::test(Login::class)
            ->set('email', $account->email)
            ->set('password', $temporary)
            ->call('login')
            ->assertHasErrors(['email']);
        $this->assertFalse(Auth::check());
        $this->assertNull($account->fresh()->handableTemporaryPassword(), 'Expired: HR no longer sees it either.');
    }

    public function test_city_hr_sees_it_on_the_journey_and_can_issue_a_new_one(): void
    {
        $account = $this->newAccount('journey.person');
        $old = $account->handableTemporaryPassword();
        $employee = $account->profile;
        $this->startJourney($employee);
        $hr = $this->makeUser($employee->city, 'HR-ALP', AccessPermissionCatalog::roleGrantableNames());

        $panel = Livewire::actingAs($hr)->test(OnboardingJourneyPanel::class, ['employee' => $employee])
            ->assertSee($old)
            ->call('reissueTemporaryPassword');

        $new = $account->fresh()->handableTemporaryPassword();
        $this->assertNotSame($old, $new);
        $this->assertFalse(Hash::check($old, $account->fresh()->password), 'The old one stops working.');
        $panel->assertSee($new);
    }

    private function startJourney(Employee $employee): void
    {
        \App\Models\ContractType::query()->forceCreate(['id' => 1, 'name_en' => 'Volunteer Contract', 'name_ar' => 'عقد تطوّع']);
        $position = \App\Models\Position::query()->forceCreate([
            'city_id' => $employee->city_id,
            'program_id' => \App\Models\Program::query()->forceCreate(['name' => 'Core', 'slug' => 'core', 'code' => '010', 'is_active' => true])->id,
            'department_id' => \App\Models\Department::query()->forceCreate(['name' => 'PRG', 'code' => 'PRG'])->id,
            'job_level_id' => \App\Models\JobLevel::query()->forceCreate(['name_en' => 'Officer', 'name_ar' => 'مسؤول', 'grade' => 3])->id,
            'title_en' => 'Officer', 'title_ar' => 'مسؤول', 'max_emp' => 1, 'exist_emp' => 0, 'is_active' => true,
        ]);
        $contract = \App\Models\Contract::query()->forceCreate([
            'employee_id' => $employee->id, 'position_id' => $position->id, 'contract_type_id' => 1,
            'type' => \App\Enums\ContractType::FullTime, 'start_date' => today()->toDateString(), 'end_date' => today()->addYear()->toDateString(),
            'is_active' => true,
        ]);
        app(\App\Services\OnboardingJourneys::class)->startForContract($employee, $contract);
    }

    private function newAccount(string $username): User
    {
        $city = $this->city ??= $this->makeCity('ALP', '001');
        $employee = $this->makeEmployee($city, $username);
        $employee->forceFill(['record_status' => Employee::RECORD_COMPLETE])->saveQuietly();

        $this->assertSame(EmployeeActivation::RESULT_ACCOUNT_CREATED, app(EmployeeActivation::class)->ensureAccount($employee));

        return $employee->fresh()->account;
    }
}
