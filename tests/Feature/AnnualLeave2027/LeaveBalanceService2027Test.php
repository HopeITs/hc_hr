<?php

namespace Tests\Feature\AnnualLeave2027;

use App\Enums\ContractType as ContractTypeEnum;
use App\Enums\LeaveTypeCases;
use App\Models\Center;
use App\Models\Contract;
use App\Models\ContractType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\JobLevel;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Position;
use App\Models\Program;
use App\Services\LeaveBalanceService;
use App\Services\LeaveEligibility;
use Carbon\Carbon;
use Database\Seeders\AnnualLeaveRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * L2 of docs/annual-leave-2027-tasks-ar.md: LeaveBalanceService prices
 * contracts starting from 2027 with the calculator. Each E-number is the
 * acceptance example of section 2, with its exact figure.
 */
class LeaveBalanceService2027Test extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private const ANNUAL = 1;

    private const TRIAL = 3;

    private Employee $employee;

    private Position $position;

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

        $city = $this->makeCity('ALP', '001');

        $center = Center::query()->create([
            'name_en' => 'Hope Center',
            'name_ar' => 'مركز الرجاء',
            'city_id' => $city->id,
            'is_active' => true,
            'weekends' => 'friday',
            'open_at' => '08:00:00',
            'close_at' => '16:00:00',
        ]);

        $this->position = Position::query()->forceCreate([
            'center_id' => $center->id,
            'city_id' => $city->id,
            'department_id' => Department::query()->forceCreate(['name' => 'Programs', 'code' => 'PRG'])->id,
            'job_level_id' => JobLevel::query()->forceCreate(['name_en' => 'Officer', 'name_ar' => 'مسؤول', 'grade' => 2])->id,
            'program_id' => Program::query()->forceCreate(['name' => 'Core Program', 'slug' => 'core-program', 'code' => 'CORE', 'is_active' => true])->id,
            'title_en' => 'Program Officer',
            'title_ar' => 'مسؤول برنامج',
            'max_emp' => 20,
            'exist_emp' => 0,
            'is_active' => true,
        ]);

        $this->employee = $this->makeEmployee($city, 'annual-leave-2027-l2');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_e1_joined_2025_with_unbroken_service_gets_14(): void
    {
        $this->history('2025-01-01', '2026-12-31');

        $this->assertSame(14.0, $this->annualDays($this->contract(self::ANNUAL, '2027-01-01', '2027-12-31')));
    }

    public function test_e2_joined_august_2022_gets_19(): void
    {
        $this->history('2022-08-01', '2026-12-31');

        $this->assertSame(19.0, $this->annualDays($this->contract(self::ANNUAL, '2027-01-01', '2027-12-31')));
    }

    public function test_e3_joined_july_2020_gets_23(): void
    {
        $this->history('2020-07-14', '2026-12-31');

        $this->assertSame(23.0, $this->annualDays($this->contract(self::ANNUAL, '2027-01-01', '2027-12-31')));
    }

    public function test_e4_joined_march_2024_gets_seventeen_and_a_half(): void
    {
        $this->history('2024-03-20', '2026-12-31');

        $this->assertSame(17.5, $this->annualDays($this->contract(self::ANNUAL, '2027-01-01', '2027-12-31')));
    }

    public function test_e16_e4_on_a_seven_hour_day_keeps_the_half_hour(): void
    {
        $this->history('2024-03-20', '2026-12-31');

        $contract = $this->contract(self::ANNUAL, '2027-01-01', '2027-12-31', weeklyHours: 35);

        $this->assertSame(122.5, $this->annualHours($contract));
    }

    public function test_e7_service_before_a_long_interruption_still_counts_and_nothing_moves_across(): void
    {
        $old = $this->history('2021-01-01', '2023-12-31');
        app(LeaveBalanceService::class)->create($old);
        $oldHours = $this->annualHours($old);

        $new = $this->contract(self::ANNUAL, '2027-01-01', '2027-12-31');

        $this->assertSame(18.0, $this->annualDays($new));
        $this->assertSame($oldHours, $this->annualHours($old));
    }

    public function test_e8_months_of_the_interruption_are_not_seniority(): void
    {
        $this->history('2022-01-01', '2023-06-30');
        $this->history('2025-07-01', '2026-12-31');

        $this->assertSame(18.0, $this->annualDays($this->contract(self::ANNUAL, '2027-01-01', '2027-12-31')));
    }

    public function test_e9_a_trial_then_its_annual_contract_carry_what_is_left(): void
    {
        $trial = $this->contract(self::TRIAL, '2027-01-01', '2027-03-31');
        $this->assertSame(3.0, $this->annualDays($trial));
        $this->useDays($trial, 1);

        $annual = $this->contract(self::ANNUAL, '2027-04-01', '2027-12-31');

        $this->assertSame(11.0, $this->annualDays($annual));
    }

    public function test_e10_a_trial_ended_mid_march_prices_march_once(): void
    {
        $trial = $this->contract(self::TRIAL, '2027-01-01', '2027-03-31');
        $trial->update(['terminated_at' => '2027-03-15', 'is_active' => false]);
        app(LeaveBalanceService::class)->update($trial);
        $this->assertSame(2.5, $this->annualDays($trial));

        $annual = $this->contract(self::ANNUAL, '2027-03-16', '2027-12-31');

        $this->assertSame(12.0, $this->annualDays($annual));
    }

    public function test_e11_a_twenty_day_gap_continues_without_asking(): void
    {
        $this->contract(self::TRIAL, '2027-01-01', '2027-03-31');
        $next = $this->unsaved('2027-04-21', '2027-12-31');

        $continuity = app(LeaveBalanceService::class)->continuityWith($next);

        $this->assertSame(20, $continuity['gapDays']);
        $this->assertFalse($continuity['needsChoice']);

        $this->assertSame(12.0, $this->annualDays($this->persist($next)));
    }

    public function test_e12_a_forty_five_day_gap_asks_and_carry_continues_the_chain(): void
    {
        $this->contract(self::TRIAL, '2027-01-01', '2027-03-31');
        $next = $this->unsaved('2027-05-16', '2027-12-31');

        $continuity = app(LeaveBalanceService::class)->continuityWith($next);
        $this->assertSame(45, $continuity['gapDays']);
        $this->assertTrue($continuity['needsChoice']);

        $next->forceFill(['leave_carry_over' => 'carry']);

        // 3 left of the trial + May–December (8).
        $this->assertSame(11.0, app(LeaveBalanceService::class)->previewAnnual($next));
        $this->assertSame(11.0, $this->annualDays($this->persist($next)));
    }

    public function test_e12_a_forty_five_day_gap_with_reset_carries_nothing(): void
    {
        $this->contract(self::TRIAL, '2027-01-01', '2027-03-31');
        $next = $this->unsaved('2027-05-16', '2027-12-31')->forceFill(['leave_carry_over' => 'reset']);

        $this->assertSame(8.0, app(LeaveBalanceService::class)->previewAnnual($next));
        $this->assertSame(8.0, $this->annualDays($this->persist($next)));
    }

    public function test_a_previous_contract_of_another_year_never_asks(): void
    {
        $this->history('2026-01-01', '2026-10-31', withBalance: true);

        $continuity = app(LeaveBalanceService::class)->continuityWith($this->unsaved('2027-01-01', '2027-12-31'));

        $this->assertFalse($continuity['needsChoice']);
    }

    public function test_e14_recalculating_twice_changes_nothing(): void
    {
        $trial = $this->contract(self::TRIAL, '2027-01-01', '2027-03-31');
        $this->useDays($trial, 1);
        $annual = $this->contract(self::ANNUAL, '2027-04-01', '2027-12-31');

        app(LeaveBalanceService::class)->update($annual);
        app(LeaveBalanceService::class)->update($annual);
        app(LeaveBalanceService::class)->update($trial);

        $this->assertSame(11.0, $this->annualDays($annual));
        $this->assertSame(3.0, $this->annualDays($trial));
    }

    public function test_e15_a_contract_starting_in_2026_keeps_the_current_pricing(): void
    {
        // The current path: round(6.97 months × 1 day) = 7 days of 8 hours.
        $contract = $this->contract(self::ANNUAL, '2026-06-01', '2026-12-31');

        $this->assertSame(56.0, $this->annualHours($contract));
    }

    public function test_the_preview_shows_the_figure_create_writes(): void
    {
        $this->history('2024-03-20', '2026-12-31');
        $unsaved = $this->unsaved('2027-01-01', '2027-12-31');

        $this->assertSame(17.5, app(LeaveBalanceService::class)->previewAnnual($unsaved));
        $this->assertSame(17.5, $this->annualDays($this->persist($unsaved)));
    }

    public function test_an_amendment_offset_survives_a_recalculation(): void
    {
        $contract = $this->contract(self::ANNUAL, '2027-01-01', '2027-12-31');
        $this->balance($contract)->update(['deserved' => 96 + 4.5, 'amendment_offset' => 4.5]);

        app(LeaveBalanceService::class)->update($contract);

        $balance = $this->balance($contract);
        $this->assertSame(100.5, (float) $balance->deserved);
        $this->assertSame(4.5, (float) $balance->amendment_offset);
    }

    public function test_overtime_credit_is_not_touched_by_a_recalculation(): void
    {
        $contract = $this->contract(self::ANNUAL, '2027-01-01', '2027-12-31');
        $this->balance($contract)->update(['overtime_credit' => 12]);

        app(LeaveBalanceService::class)->update($contract);

        $this->assertSame(12.0, (float) $this->balance($contract)->overtime_credit);
        $this->assertSame(96.0, (float) $this->balance($contract)->deserved);
    }

    public function test_e5_a_september_notice_leaves_seventeen_days_of_accrual(): void
    {
        // E5's figures through the service: tier 24, notice 15 September.
        $this->history('2020-01-01', '2026-12-31');
        $contract = $this->contract(self::ANNUAL, '2027-01-01', '2027-12-31');

        $contract->forceFill(['leave_notice_at' => '2027-09-15'])->save();
        app(LeaveBalanceService::class)->update($contract);

        $this->assertSame(17.0, $this->annualDays($contract));
    }

    public function test_e6_a_july_notice_leaves_thirteen_days_and_clearing_it_restores_accrual(): void
    {
        $this->history('2020-01-01', '2026-12-31');
        $contract = $this->contract(self::ANNUAL, '2027-01-01', '2027-12-31');
        $service = app(LeaveBalanceService::class);

        $contract->update(['leave_notice_at' => '2027-07-15']);
        $service->update($contract);

        $this->assertSame(13.0, $this->annualDays($contract));

        $contract->update(['leave_notice_at' => null]);
        $service->update($contract);

        $this->assertSame(24.0, $this->annualDays($contract));
    }

    public function test_e13_a_june_notice_leaves_zero_available_and_preserves_fourteen_used_days(): void
    {
        $this->travelTo(Carbon::parse('2027-06-15 10:00:00'));
        $this->history('2020-01-01', '2026-12-31');
        $contract = $this->contract(self::ANNUAL, '2027-01-01', '2027-12-31');
        $this->useDays($contract, 14);

        $contract->update(['leave_notice_at' => '2027-06-15']);
        app(LeaveBalanceService::class)->update($contract);

        $balance = $this->balance($contract);
        $this->assertSame(11.0, $this->annualDays($contract));
        $this->assertSame(0.0, app(LeaveEligibility::class)->remainingHours($balance));
        $this->assertSame($balance->getFormattedLabel(0, 0), $balance->remaining);
        $this->assertEquals(14 * $contract->work_hour_per_day, $balance->used);
    }

    /** A contract on file before 2027, with no balance unless asked. */
    private function history(string $start, string $end, bool $withBalance = false): Contract
    {
        $contract = $this->persist($this->unsaved($start, $end), withBalance: $withBalance);
        $contract->update(['is_active' => false]);

        return $contract;
    }

    private function contract(int $typeId, string $start, string $end, int $weeklyHours = 40): Contract
    {
        return $this->persist($this->unsaved($start, $end, $typeId, $weeklyHours));
    }

    private function unsaved(string $start, string $end, int $typeId = self::ANNUAL, int $weeklyHours = 40): Contract
    {
        return new Contract([
            'employee_id' => $this->employee->id,
            'position_id' => $this->position->id,
            'contract_type_id' => $typeId,
            'type' => ContractTypeEnum::FullTime,
            'is_active' => true,
            'start_date' => $start,
            'end_date' => $end,
            'weekly_hours' => $weeklyHours,
            'currency' => 1,
            'salary_per' => 1,
        ]);
    }

    private function persist(Contract $contract, bool $withBalance = true): Contract
    {
        $contract->save();

        if ($withBalance) {
            app(LeaveBalanceService::class)->create($contract);
        }

        return $contract;
    }

    private function useDays(Contract $contract, float $days): void
    {
        $this->balance($contract)->update(['used' => $days * $contract->work_hour_per_day]);
    }

    private function balance(Contract $contract): LeaveBalance
    {
        return LeaveBalance::where('contract_id', $contract->id)
            ->where('type_id', LeaveTypeCases::Annual)
            ->firstOrFail();
    }

    private function annualHours(Contract $contract): float
    {
        return (float) $this->balance($contract)->deserved;
    }

    private function annualDays(Contract $contract): float
    {
        return $this->annualHours($contract) / $contract->work_hour_per_day;
    }
}
