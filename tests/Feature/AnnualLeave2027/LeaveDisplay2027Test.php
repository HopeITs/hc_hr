<?php

namespace Tests\Feature\AnnualLeave2027;

use App\Enums\ContractType as ContractTypeEnum;
use App\Enums\LeaveTypeCases;
use App\Livewire\Contract\ContractCreate;
use App\Livewire\Dashboard\LeaveBalanceCard;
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
use App\Services\LeaveBalanceService;
use App\Support\Leave\DayFigure;
use Carbon\Carbon;
use Database\Seeders\AnnualLeaveRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * L6 of docs/annual-leave-2027-tasks-ar.md: the 2027 figures as people see
 * them. The composer's preview explains where the figure comes from (from the
 * calculator's EntitlementResult), the balance shows half days and parts of an
 * hour as they are and never below zero (R13), and a contract priced before
 * 2027 keeps the display it had.
 */
class LeaveDisplay2027Test extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private const ANNUAL = 1;

    private const TRIAL = 3;

    private City $city;

    private Employee $employee;

    private Position $position;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-09 10:00:00');

        $this->seed(AnnualLeaveRuleSeeder::class);
        ContractType::query()->forceCreate(['id' => self::ANNUAL, 'name_en' => 'Volunteer Contract', 'name_ar' => 'عقد تطوع']);
        ContractType::query()->forceCreate(['id' => self::TRIAL, 'name_en' => 'Trial Volunteer Contract', 'name_ar' => 'عقد تطوع تجريبي']);

        foreach ([LeaveTypeCases::Annual, LeaveTypeCases::FullSick, LeaveTypeCases::HalfSick, LeaveTypeCases::Unpaid] as $id) {
            LeaveType::query()->forceCreate(['id' => $id, 'name_en' => "Leave {$id}", 'name_ar' => "إجازة {$id}", 'base_days' => 12]);
        }

        $this->city = $this->makeCity('ALP', '001');

        // Two days off a week, as the centers have: a working day of 40 ÷ 5 = 8 hours
        // both where the balance is priced and where it is worded.
        $center = Center::query()->create([
            'name_en' => 'Hope Center',
            'name_ar' => 'مركز الرجاء',
            'city_id' => $this->city->id,
            'is_active' => true,
            'weekends' => 'friday,saturday',
            'open_at' => '08:00:00',
            'close_at' => '16:00:00',
        ]);

        $this->position = Position::query()->forceCreate([
            'center_id' => $center->id,
            'city_id' => $this->city->id,
            'department_id' => Department::query()->forceCreate(['name' => 'Programs', 'code' => 'PRG'])->id,
            'job_level_id' => JobLevel::query()->forceCreate(['name_en' => 'Officer', 'name_ar' => 'مسؤول', 'grade' => 2])->id,
            'program_id' => Program::query()->forceCreate(['name' => 'Core Program', 'slug' => 'core-program', 'code' => 'CORE', 'is_active' => true])->id,
            'title_en' => 'Program Officer',
            'title_ar' => 'مسؤول برنامج',
            'max_emp' => 20,
            'exist_emp' => 0,
            'is_active' => true,
        ]);

        $this->employee = $this->makeEmployee($this->city, 'annual-leave-2027-l6');
        $this->hr = $this->makeUser($this->city, 'HR-ALP', ['contracts.create']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app()->setLocale('en');

        parent::tearDown();
    }

    // ── The preview ──────────────────────────────────────────────────────

    public function test_e4_the_preview_explains_seventeen_and_a_half_in_english(): void
    {
        $this->history('2024-03-20', '2026-12-31');

        $this->previewFor('2027-01-01', '2027-12-31')->assertReturned([
            'days' => 17.5,
            'note' => '34 months of service, tier 14 days until February, then 18',
        ]);
    }

    public function test_e4_the_preview_explains_seventeen_and_a_half_in_arabic(): void
    {
        $this->history('2024-03-20', '2026-12-31');
        app()->setLocale('ar');

        $this->previewFor('2027-01-01', '2027-12-31')->assertReturned([
            'days' => 17.5,
            'note' => '34 شهراً من الخدمة، شريحة 14 يوماً حتى شباط ثم 18',
        ]);
    }

    public function test_e1_one_tier_all_year_names_no_change(): void
    {
        $this->history('2025-01-01', '2026-12-31');

        $this->previewFor('2027-01-01', '2027-12-31')->assertReturned([
            'days' => 14.0,
            'note' => '24 months of service, tier 14 days',
        ]);
    }

    public function test_e9_the_preview_names_the_days_carried_from_the_trial(): void
    {
        $trial = $this->contract(self::TRIAL, '2027-01-01', '2027-03-31');
        $this->balance($trial)->update(['used' => 8]);

        $this->previewFor('2027-04-01', '2027-12-31')->assertReturned([
            'days' => 11.0,
            'note' => '3 months of service, tier 12 days; includes 2 days carried over from the previous contract',
        ]);
    }

    public function test_a_first_contract_says_there_is_no_earlier_service(): void
    {
        $this->previewFor('2027-01-01', '2027-12-31')->assertReturned([
            'days' => 12.0,
            'note' => 'No earlier service, tier 12 days',
        ]);
    }

    public function test_e15_a_contract_starting_in_2026_keeps_its_preview_without_a_line(): void
    {
        $this->history('2024-03-20', '2025-12-31');

        $figure = Livewire::actingAs($this->hr)->test(ContractCreate::class)
            ->call('leavePreview', $this->payload('2026-06-01', '2026-12-31'))
            ->effects['returns'][0];

        $this->assertNotNull($figure);

        $this->previewFor('2026-06-01', '2026-12-31')->assertReturned(['days' => $figure, 'note' => null]);
    }

    public function test_the_explained_preview_is_scoped_to_the_callers_city(): void
    {
        $remote = $this->makeEmployee($this->makeCity('HMS', '002'), 'remote-l6');

        Livewire::actingAs($this->hr)->test(ContractCreate::class)
            ->call('leavePreviewDetail', $this->payload('2027-01-01', '2027-12-31', $remote->id))
            ->assertReturned(['days' => null, 'note' => null]);
    }

    // ── The balance ──────────────────────────────────────────────────────

    public function test_e4_the_balance_shows_half_a_day_as_it_is(): void
    {
        $this->history('2024-03-20', '2026-12-31');
        $balance = $this->balance($this->contract(self::ANNUAL, '2027-01-01', '2027-12-31'));

        $this->assertSame(140.0, (float) $balance->deserved);
        $this->assertSame('17½', $balance->total_days_figure);
        $this->assertSame('17½ Days', strip_tags($balance->deserved_formatted));
        $this->assertSame('17½ Days', strip_tags($balance->deserved_rounded));

        app()->setLocale('ar');
        $this->assertSame('17½ يوماً', strip_tags($balance->fresh()->deserved_formatted));
    }

    public function test_parts_of_an_hour_are_not_rounded_down_to_the_half_hour(): void
    {
        $this->history('2024-03-20', '2026-12-31');
        $balance = $this->balance($this->contract(self::ANNUAL, '2027-01-01', '2027-12-31'));
        $balance->update(['used' => 3 + 20 / 60]); // 3 h 20 min

        $balance = $balance->fresh();

        // 140 − 3⅓ = 136⅔ hours = 17 days and 40 minutes; before 2027 it read "17 days and ½ hour".
        $this->assertSame('17 Days  & 40 Minutes', strip_tags($balance->remaining));
        $this->assertSame('3 Hours 20 Minutes', strip_tags($balance->used_rounded));
    }

    public function test_e13_what_is_left_is_never_shown_below_zero(): void
    {
        $contract = $this->contract(self::ANNUAL, '2027-01-01', '2027-12-31');
        $balance = $this->balance($contract);
        $balance->update(['used' => (float) $balance->deserved + 16]);

        $balance = $balance->fresh();

        $this->assertSame('0 Days', strip_tags($balance->remaining));
        $this->assertSame('0', $balance->available_days_figure);
    }

    public function test_e4_the_dashboard_ring_shows_the_half_day(): void
    {
        Carbon::setTestNow('2027-12-20 10:00:00');
        $this->history('2024-03-20', '2026-12-31');
        $this->contract(self::ANNUAL, '2027-01-01', '2027-12-31');

        $card = $this->tileFor($this->employee);

        $this->assertSame('17½', $card->viewData('balance')['total']);
        $this->assertSame('17½', $card->viewData('balance')['remaining']);
        $card->assertSee('17½ days left');
    }

    public function test_e15_a_balance_priced_before_2027_keeps_its_display(): void
    {
        Carbon::setTestNow('2026-12-20 10:00:00');
        $contract = $this->contract(self::ANNUAL, '2026-06-01', '2026-12-31');
        $balance = $this->balance($contract);
        $balance->update(['deserved' => 30, 'used' => 3 + 20 / 60]);
        $balance = $balance->fresh();

        $this->assertFalse($balance->usesNewRules());
        $this->assertSame((string) $balance->int_total, $balance->total_days_figure);
        // The old wording: 3 h 20 min rounded down to the half hour.
        $this->assertSame('3 Hours', strip_tags($balance->used_rounded));

        $card = $this->tileFor($this->employee);
        $this->assertSame((string) $balance->int_available, $card->viewData('balance')['remaining']);
    }

    public function test_day_figures_keep_their_fraction(): void
    {
        $this->assertSame('17', DayFigure::format(17.0));
        $this->assertSame('17½', DayFigure::format(17.5));
        $this->assertSame('½', DayFigure::format(0.5));
        $this->assertSame('16.57', DayFigure::format(16.5714));
        $this->assertSame('5', DayFigure::format(4.9995));
    }

    // ── Fixtures ─────────────────────────────────────────────────────────

    private function previewFor(string $start, string $end)
    {
        return Livewire::actingAs($this->hr)->test(ContractCreate::class)
            ->call('leavePreviewDetail', $this->payload($start, $end));
    }

    private function payload(string $start, string $end, ?int $employeeId = null): array
    {
        return [
            'employeeId' => $employeeId ?? $this->employee->id,
            'contractTypeId' => self::ANNUAL,
            'startDate' => $start,
            'endDate' => $end,
            'weeklyHours' => 40,
        ];
    }

    private function tileFor(Employee $employee)
    {
        $user = $this->makeUser($this->city, 'employee', ['leaves.view-own'], $employee);

        return Livewire::withoutLazyLoading()->actingAs($user)->test(LeaveBalanceCard::class);
    }

    /** A contract on file before 2027, with no balance of its own. */
    private function history(string $start, string $end): Contract
    {
        $contract = $this->unsaved($start, $end);
        $contract->save();
        $contract->update(['is_active' => false]);

        return $contract;
    }

    private function contract(int $typeId, string $start, string $end): Contract
    {
        $contract = $this->unsaved($start, $end, $typeId);
        $contract->save();
        app(LeaveBalanceService::class)->create($contract);

        return $contract;
    }

    private function unsaved(string $start, string $end, int $typeId = self::ANNUAL): Contract
    {
        return new Contract([
            'employee_id' => $this->employee->id,
            'position_id' => $this->position->id,
            'contract_type_id' => $typeId,
            'type' => ContractTypeEnum::FullTime,
            'is_active' => true,
            'start_date' => $start,
            'end_date' => $end,
            'weekly_hours' => 40,
            'currency' => 1,
            'salary_per' => 1,
        ]);
    }

    private function balance(Contract $contract): LeaveBalance
    {
        return LeaveBalance::with('contract')
            ->where('contract_id', $contract->id)
            ->where('type_id', LeaveTypeCases::Annual)
            ->firstOrFail();
    }
}
