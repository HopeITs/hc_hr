<?php

namespace Tests\Feature\AnnualLeave2027;

use App\Enums\ContractType as ContractTypeEnum;
use App\Enums\LeaveTypeCases;
use App\Livewire\Contract\ContractCreate;
use App\Livewire\Contract\ContractEdit;
use App\Livewire\Contract\ContractRenewModal;
use App\Models\AnnualLeaveRule;
use App\Models\Center;
use App\Models\City;
use App\Models\Contract;
use App\Models\ContractType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\JobLevel;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Position;
use App\Models\Program;
use App\Models\User;
use App\Services\ContractAutoRenewalService;
use App\Services\Leave\CarryOverChoice;
use App\Services\LeaveBalanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * L4 of docs/annual-leave-2027-tasks-ar.md: HR chooses to carry or reset the
 * previous balance after a break of more than 30 days in the same year (R10).
 */
class CarryChoiceTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private City $city;

    private Center $center;

    private Program $program;

    private Position $position;

    private Employee $employee;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-09 10:00:00');

        AnnualLeaveRule::create(['days' => 12, 'day_per_month' => 1, 'years_of_volunteering' => 0]);
        ContractType::query()->forceCreate(['id' => 1, 'name_en' => 'Volunteer Contract', 'name_ar' => 'عقد تطوع']);

        foreach ([LeaveTypeCases::Annual, LeaveTypeCases::FullSick, LeaveTypeCases::HalfSick, LeaveTypeCases::Unpaid] as $id) {
            LeaveType::query()->forceCreate(['id' => $id, 'name_en' => "Leave {$id}", 'name_ar' => "إجازة {$id}", 'base_days' => 12]);
        }

        $this->city = $this->makeCity('ALP', '001');
        $this->center = Center::query()->create([
            'name_en' => 'Hope Center',
            'name_ar' => 'مركز الرجاء',
            'city_id' => $this->city->id,
            'is_active' => true,
            'weekends' => 'friday',
            'open_at' => '08:00:00',
            'close_at' => '16:00:00',
        ]);
        $this->program = Program::query()->forceCreate(['name' => 'Core Program', 'slug' => 'core-program', 'code' => 'CORE', 'is_active' => true]);
        $this->position = Position::query()->forceCreate([
            'center_id' => $this->center->id,
            'city_id' => $this->city->id,
            'department_id' => Department::query()->forceCreate(['name' => 'Programs', 'code' => 'PRG'])->id,
            'job_level_id' => JobLevel::query()->forceCreate(['name_en' => 'Officer', 'name_ar' => 'مسؤول', 'grade' => 2])->id,
            'program_id' => $this->program->id,
            'title_en' => 'Program Officer',
            'title_ar' => 'مسؤول برنامج',
            'max_emp' => 5,
            'exist_emp' => 0,
            'is_active' => true,
        ]);

        $this->employee = $this->makeEmployee($this->city, 'carry-choice-employee');
        $this->hr = $this->makeUser($this->city, 'HR-ALP', ['contracts.create', 'contracts.update']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** E11: a 20-day break is not an interruption: nothing is asked, null is kept. */
    public function test_e11_a_twenty_day_gap_asks_nothing(): void
    {
        $this->previous('2027-01-01', '2027-03-31');

        $this->assertNull($this->question('2027-04-21'));

        $this->create('2027-04-21', '2027-12-31')->assertHasNoErrors();

        $this->assertNull($this->newContract()->leave_carry_over);
    }

    /** E12: a 45-day break in the same year with a balance left asks, with the gap and the days. */
    public function test_e12_a_forty_five_day_gap_asks_with_the_gap_and_the_days(): void
    {
        $this->previous('2027-01-01', '2027-03-31', remainingHours: 36);

        $question = $this->question('2027-05-16');

        $this->assertSame(45, $question['gapDays']);
        $this->assertSame(4.5, $question['carryDays']);

        Livewire::actingAs($this->hr)
            ->test(ContractCreate::class)
            ->call('carryQuestion', $this->payload('2027-05-16', '2027-12-31'))
            ->assertReturned(fn (?array $answer) => $answer['gapDays'] === 45 && $answer['carryDays'] === 4.5);
    }

    public function test_e12_the_choice_is_required_when_asked(): void
    {
        $this->previous('2027-01-01', '2027-03-31');

        $this->create('2027-05-16', '2027-12-31')->assertHasErrors(['form.leave_carry_over' => 'required']);
        $this->create('2027-05-16', '2027-12-31', ['leaveCarryOver' => 'keep'])->assertHasErrors(['form.leave_carry_over' => 'in']);

        $this->assertSame(1, Contract::count());
    }

    public function test_e12_carry_is_saved(): void
    {
        $this->previous('2027-01-01', '2027-03-31');

        $this->create('2027-05-16', '2027-12-31', ['leaveCarryOver' => CarryOverChoice::CARRY])->assertHasNoErrors();

        $this->assertSame(CarryOverChoice::CARRY, $this->newContract()->leave_carry_over);
    }

    public function test_e12_reset_is_saved(): void
    {
        $this->previous('2027-01-01', '2027-03-31');

        $this->create('2027-05-16', '2027-12-31', ['leaveCarryOver' => CarryOverChoice::RESET])->assertHasNoErrors();

        $this->assertSame(CarryOverChoice::RESET, $this->newContract()->leave_carry_over);
    }

    /** A choice sent where nothing is asked is dropped, never stored. */
    public function test_a_choice_sent_without_a_question_is_stored_as_null(): void
    {
        $this->previous('2027-01-01', '2027-03-31');

        $this->create('2027-04-21', '2027-12-31', ['leaveCarryOver' => CarryOverChoice::CARRY])->assertHasNoErrors();

        $this->assertNull($this->newContract()->leave_carry_over);
    }

    /** R11: nothing crosses into a new year, so a previous contract of 2026 never asks. */
    public function test_r11_a_previous_contract_from_another_year_asks_nothing(): void
    {
        $this->previous('2026-01-01', '2026-11-15');

        $this->assertNull($this->question('2027-02-01'));
    }

    public function test_nothing_is_asked_when_no_balance_is_left(): void
    {
        $this->previous('2027-01-01', '2027-03-31', remainingHours: 0);

        $this->assertNull($this->question('2027-05-16'));
    }

    /** R15: a contract starting before 2027 keeps the old rules: no question. */
    public function test_a_contract_starting_before_2027_asks_nothing(): void
    {
        $this->previous('2026-01-01', '2026-03-31');

        $this->assertNull($this->question('2026-06-01'));
    }

    /** Auto-renewal follows on the next day: never a question, always null. */
    public function test_auto_renewal_never_asks(): void
    {
        $source = $this->previous('2027-01-01', '2027-03-31', attributes: ['is_active' => true, 'auto_renew' => true]);

        $renewal = app(ContractAutoRenewalService::class)->renewIfNeeded($source, Carbon::parse('2027-03-31'));

        $this->assertNotNull($renewal);
        $this->assertSame('2027-04-01', $renewal->start_date->toDateString());
        $this->assertNull($renewal->fresh()->leave_carry_over);
    }

    /** Renewing with the start moved 45 days later asks too, and needs the answer. */
    public function test_the_renewal_dialog_asks_when_its_start_leaves_a_gap(): void
    {
        $source = $this->previous('2027-01-01', '2027-03-31', attributes: ['is_active' => true, 'salary' => 500]);

        $dialog = Livewire::actingAs($this->hr)
            ->test(ContractRenewModal::class)
            ->call('open', $source->id)
            ->assertSet('form.start_date', '2027-04-01')
            ->assertDontSee(__('contracts.leave-carry-over.reset'))
            ->set('form.start_date', '2027-05-16')
            ->set('form.end_date', '2027-12-31')
            ->assertSee(__('contracts.leave-carry-over.reset'))
            ->call('renewAsIs')
            ->assertHasErrors(['form.leave_carry_over' => 'required']);

        $this->assertSame(1, Contract::count());

        $dialog->set('form.leave_carry_over', CarryOverChoice::RESET)
            ->call('renewAsIs')
            ->assertHasNoErrors();

        $this->assertSame(CarryOverChoice::RESET, $this->newContract()->leave_carry_over);
    }

    /** After saving, whoever may edit the contract may change the choice; the change is logged. */
    public function test_the_choice_can_be_changed_after_saving_and_is_logged(): void
    {
        $this->previous('2027-01-01', '2027-03-31');
        $this->create('2027-05-16', '2027-12-31', ['leaveCarryOver' => CarryOverChoice::CARRY])->assertHasNoErrors();
        $contract = $this->newContract();

        Livewire::actingAs($this->hr)
            ->test(ContractEdit::class, ['contract' => $contract])
            ->assertSet('form.leave_carry_over', CarryOverChoice::CARRY)
            ->call('submit', $this->payload('2027-05-16', '2027-12-31', ['leaveCarryOver' => CarryOverChoice::RESET]))
            ->assertHasNoErrors();

        $this->assertSame(CarryOverChoice::RESET, $contract->fresh()->leave_carry_over);

        $logged = Activity::query()
            ->where('subject_type', $contract->getMorphClass())
            ->where('subject_id', $contract->id)
            ->get()
            ->first(fn (Activity $activity) => ($activity->properties['attributes']['leave_carry_over'] ?? null) === CarryOverChoice::RESET);

        $this->assertNotNull($logged);
        $this->assertSame(CarryOverChoice::CARRY, $logged->properties['old']['leave_carry_over']);
    }

    /** HR of another city learns nothing about an employee outside it. */
    public function test_the_question_is_scoped_to_the_callers_city(): void
    {
        $this->previous('2027-01-01', '2027-03-31');
        $remote = $this->makeUser($this->makeCity('HMS', '002'), 'HR-HMS', ['contracts.create', 'contracts.update']);

        Livewire::actingAs($remote)
            ->test(ContractCreate::class)
            ->call('carryQuestion', $this->payload('2027-05-16', '2027-12-31'))
            ->assertReturned(null);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function previous(string $start, string $end, float $remainingHours = 40, array $attributes = []): Contract
    {
        $contract = Contract::create(array_merge([
            'employee_id' => $this->employee->id,
            'position_id' => $this->position->id,
            'contract_type_id' => 1,
            'type' => ContractTypeEnum::FullTime,
            'is_active' => false,
            'start_date' => $start,
            'end_date' => $end,
            'weekly_hours' => 40,
            'work_hours_from' => '09:00',
            'work_hours_to' => '17:00',
            'currency' => 1,
            'salary_per' => 1,
        ], $attributes));

        app(LeaveBalanceService::class)->create($contract);

        LeaveBalance::where('contract_id', $contract->id)
            ->where('type_id', LeaveTypeCases::Annual)
            ->update(['deserved' => $remainingHours, 'used' => 0, 'overtime_credit' => 0]);

        return $contract;
    }

    /** @return array{gapDays: int, carryDays: float, previousId: int}|null */
    private function question(string $start): ?array
    {
        $probe = new Contract;
        $probe->employee_id = $this->employee->id;
        $probe->start_date = $start;

        return app(CarryOverChoice::class)->question($probe);
    }

    private function create(string $start, string $end, array $overrides = [])
    {
        return Livewire::actingAs($this->hr)
            ->test(ContractCreate::class)
            ->call('submit', $this->payload($start, $end, $overrides));
    }

    private function newContract(): Contract
    {
        return Contract::query()->latest('id')->firstOrFail();
    }

    private function payload(string $start, string $end, array $overrides = []): array
    {
        return array_merge([
            'cityId' => (string) $this->city->id,
            'employeeId' => (string) $this->employee->id,
            'programId' => (string) $this->program->id,
            'centerId' => (string) $this->center->id,
            'positionId' => (string) $this->position->id,
            'contractTypeId' => '1',
            'startDate' => $start,
            'endDate' => $end,
            'workHoursFrom' => '09:00',
            'workHoursTo' => '17:00',
            'weeklyHours' => 40,
            'salary' => 500,
            'currency' => 1,
            'salaryPer' => 1,
        ], $overrides);
    }
}
