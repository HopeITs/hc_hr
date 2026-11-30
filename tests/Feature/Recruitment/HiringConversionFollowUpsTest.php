<?php

namespace Tests\Feature\Recruitment;

use App\Models\Center;
use App\Models\Checklist;
use App\Models\ChecklistItem;
use App\Models\City;
use App\Models\Contract;
use App\Models\ContractType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\JobLevel;
use App\Models\Position;
use App\Models\Program;
use App\Models\User;
use App\Notifications\NewEmployeeWelcome;
use App\Services\ChecklistWorkflow;
use App\Services\EmployeeActivation;
use App\Services\NewColleagueWelcome;
use App\Services\RecruitmentApplicationFormService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * Scenario P6 (2026-11-27), what the hire still did wrong after the contract
 * itself was fixed: the welcome went to the whole city weeks early (8), the
 * password link went to a mailbox IT had not made yet (7), and the
 * application never asked for place of birth or address (5).
 */
class HiringConversionFollowUpsTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private City $city;

    private Department $department;

    private int $positionSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->city = $this->makeCity('HMS', '002');
        $this->department = Department::query()->forceCreate(['name' => 'Kids University', 'code' => 'KU']);
    }

    public function test_a_contract_starting_later_welcomes_nobody_until_its_first_day(): void
    {
        Notification::fake();
        [$teammate, $otherDepartment] = [$this->colleague($this->department), $this->colleague($this->otherDepartment())];
        $contract = $this->contract($this->makeEmployee($this->city, 'rami.test'), today()->addWeeks(5)->toDateString());

        app(NewColleagueWelcome::class)->forContract($contract);
        Notification::assertNothingSent();

        $this->travelTo(today()->addWeeks(5)->setTime(8, 14));
        $this->artisan('employees:send-welcomes')->assertSuccessful();

        Notification::assertSentTo($teammate, NewEmployeeWelcome::class);
        Notification::assertNotSentTo($otherDepartment, NewEmployeeWelcome::class);
        $this->assertNotNull($contract->employee->fresh()->welcomed_at);

        // Once only: the next run, or a later contract save, greets nobody again.
        Notification::fake();
        $this->artisan('employees:send-welcomes')->assertSuccessful();
        app(NewColleagueWelcome::class)->forContract($contract->fresh());
        Notification::assertNothingSent();
    }

    public function test_a_contract_that_already_started_welcomes_the_department_at_once(): void
    {
        Notification::fake();
        $teammate = $this->colleague($this->department);
        $contract = $this->contract($this->makeEmployee($this->city, 'started.now'), today()->toDateString());

        app(NewColleagueWelcome::class)->forContract($contract);

        Notification::assertSentTo($teammate, NewEmployeeWelcome::class);
    }

    public function test_the_password_link_waits_for_the_work_mailbox_and_goes_when_it_is_delivered(): void
    {
        Notification::fake();
        $employee = $this->makeEmployee($this->city, 'rami.test');
        $it = $this->makeEmployee($this->city, 'it.person');
        $item = ChecklistItem::query()->create(['name' => 'Email', 'order' => 1, 'onboarding_group' => ChecklistItem::GROUP_ELECTRONICS]);
        $row = Checklist::query()->create(['item_id' => $item->id, 'employee_id' => $employee->id, 'delivered_id' => $it->id, 'delivered_status' => 'pending']);

        $this->assertSame(EmployeeActivation::RESULT_ACCOUNT_CREATED, app(EmployeeActivation::class)->ensureAccount($employee));

        $account = $employee->fresh()->account;
        Notification::assertNotSentTo($account, ResetPassword::class);
        $this->assertNotNull($account->password_setup_held_at);

        app(ChecklistWorkflow::class)->markDelivered($row->id, $it->id, null);

        Notification::assertSentTo($account, ResetPassword::class);
        $this->assertNull($account->fresh()->password_setup_held_at);
    }

    public function test_without_an_email_item_the_link_goes_at_once(): void
    {
        Notification::fake();
        $employee = $this->makeEmployee($this->city, 'no.mailbox.item');

        app(EmployeeActivation::class)->ensureAccount($employee);

        Notification::assertSentTo($employee->fresh()->account, ResetPassword::class);
    }

    public function test_the_application_form_asks_for_place_of_birth_and_address_as_optional_questions(): void
    {
        $fields = collect(app(RecruitmentApplicationFormService::class)->defaultFields())->keyBy('key');

        foreach (['place_of_birth', 'address'] as $key) {
            $this->assertTrue($fields->has($key), $key);
            $this->assertFalse((bool) $fields[$key]['required'], $key);
        }
    }

    public function test_the_employee_page_opens_the_contact_tab_from_a_link(): void
    {
        $employee = $this->makeEmployee($this->city, 'tab.target');
        $hr = $this->makeUser($this->city, 'HR-HMS', ['employees.update', 'employees.view']);

        $this->actingAs($hr);
        \Livewire\Livewire::withQueryParams(['tab' => 'contact'])
            ->test(\App\Livewire\Employee\EmployeeEdit::class, ['employee' => $employee])
            ->assertSet('activeTab', 'contact');
    }

    private function contract(Employee $employee, string $start): Contract
    {
        $type = ContractType::query()->find(1) ?? ContractType::query()->forceCreate(['id' => 1, 'name_en' => 'Service', 'name_ar' => 'خدمة']);

        return Contract::query()->create([
            'employee_id' => $employee->id,
            'position_id' => $this->position($this->department)->id,
            'contract_type_id' => $type->id,
            'start_date' => $start,
            'end_date' => '2027-12-31',
            'type' => 3,
            'place' => 1,
            'weekly_hours' => 20,
            'is_active' => true,
        ]);
    }

    /** Active staff with an account and a running contract in $department. */
    private function colleague(Department $department): User
    {
        $employee = $this->makeEmployee($this->city, 'colleague.'.uniqid());
        $user = User::factory()->create(['employee_id' => $employee->id]);
        $type = ContractType::query()->find(1) ?? ContractType::query()->forceCreate(['id' => 1, 'name_en' => 'Service', 'name_ar' => 'خدمة']);

        Contract::query()->create([
            'employee_id' => $employee->id,
            'position_id' => $this->position($department)->id,
            'contract_type_id' => $type->id,
            'start_date' => today()->subYear()->toDateString(),
            'end_date' => today()->addYears(2)->toDateString(),
            'type' => 1,
            'place' => 1,
            'weekly_hours' => 40,
            'is_active' => true,
        ]);
        $employee->forceFill(['welcomed_at' => now()])->save();

        return $user;
    }

    private function otherDepartment(): Department
    {
        return Department::query()->forceCreate(['name' => 'Finance', 'code' => 'FIN']);
    }

    private function position(Department $department): Position
    {
        $center = Center::query()->firstOrCreate(['name_en' => 'Homs Center'], [
            'name_ar' => 'مركز حمص', 'city_id' => $this->city->id, 'is_active' => true,
            'weekends' => 'friday', 'open_at' => '08:00:00', 'close_at' => '16:00:00',
        ]);
        $level = JobLevel::query()->firstOrCreate(['name_en' => 'Officer'], ['name_ar' => 'مسؤول', 'grade' => 2]);
        $program = Program::query()->firstOrCreate(['code' => 'KU'], ['name' => 'Kids University', 'slug' => 'kids-university', 'is_active' => true]);

        return Position::query()->forceCreate([
            'center_id' => $center->id, 'city_id' => $this->city->id, 'department_id' => $department->id,
            'job_level_id' => $level->id, 'program_id' => $program->id,
            'title_en' => 'Teacher '.++$this->positionSeq, 'title_ar' => 'مدرّس', 'max_emp' => 5, 'exist_emp' => 0, 'is_active' => true,
        ]);
    }
}
