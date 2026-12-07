<?php

namespace Tests\Feature\AnnualLeave2027;

use App\Enums\ContractType as ContractTypeEnum;
use App\Enums\LeaveTypeCases;
use App\Models\AnnualLeaveRule;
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
use Carbon\Carbon;
use Database\Seeders\AnnualLeaveRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * L0 of docs/annual-leave-2027-tasks-ar.md: the columns, the config and the tiers.
 */
class FoundationTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_14_000000_prepare_annual_leave_2027.php';

    private Employee $employee;

    private Position $position;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-07 10:00:00');

        AnnualLeaveRule::create(['days' => 12, 'day_per_month' => 1, 'years_of_volunteering' => 0]);
        ContractType::query()->forceCreate(['id' => 1, 'name_en' => 'Volunteer Contract', 'name_ar' => 'عقد تطوع']);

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
            'max_emp' => 5,
            'exist_emp' => 0,
            'is_active' => true,
        ]);

        $this->employee = $this->makeEmployee($city, 'annual-leave-2027-foundation');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_config_holds_the_shared_settings(): void
    {
        $this->assertSame('2027-01-01', config('leave.annual.new_rules_from'));
        $this->assertSame(30, config('leave.annual.interruption_gap_days'));
        $this->assertSame(0.5, config('leave.annual.rounding_step'));
    }

    public function test_the_migration_adds_the_contract_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('contracts', ['leave_notice_at', 'leave_carry_over']));

        $contract = $this->contract();
        $contract->forceFill(['leave_notice_at' => '2027-09-15', 'leave_carry_over' => 'carry'])->save();

        $row = DB::table('contracts')->find($contract->id);
        $this->assertSame('carry', $row->leave_carry_over);
        $this->assertStringStartsWith('2027-09-15', (string) $row->leave_notice_at);
    }

    public function test_the_migration_runs_down_and_up_without_losing_balances_or_what_hangs_off_them(): void
    {
        $contract = $this->contract();
        $annual = $this->annual($contract);
        $annual->update(['deserved' => 140.5, 'used' => 8, 'amendment_offset' => 1.5, 'overtime_credit' => 6]);

        DB::table('leave_requests')->insert([
            'leave_balance_id' => $annual->id,
            'type' => 'day',
            'start_at' => '2027-02-01 00:00:00',
            'end_at' => '2027-02-01 00:00:00',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('attendance_months')->insert([
            'employee_id' => $this->employee->id,
            'month' => '2026-11-01',
            'credited_hours' => 6,
            'credited_balance_id' => $annual->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $counts = fn () => [
            'contracts' => DB::table('contracts')->count(),
            'leave_balances' => DB::table('leave_balances')->count(),
            'leave_requests' => DB::table('leave_requests')->count(),
            'attendance_months' => DB::table('attendance_months')->whereNotNull('credited_balance_id')->count(),
        ];
        $before = $counts();
        $this->assertSame(4, $before['leave_balances']);

        $migration = require base_path(self::MIGRATION);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('contracts', 'leave_notice_at'));
        $this->assertSame($before, $counts());

        $migration->up();
        $this->assertTrue(Schema::hasColumns('contracts', ['leave_notice_at', 'leave_carry_over']));
        $this->assertSame($before, $counts());

        $fresh = $annual->fresh();
        $this->assertSame(140.5, $fresh->deserved);
        $this->assertSame(1.5, (float) $fresh->amendment_offset);
        $this->assertSame(6.0, $fresh->overtime_credit);
        $this->assertSame($annual->id, DB::table('attendance_months')->value('credited_balance_id'));
    }

    public function test_deserved_keeps_half_days_and_fractions_of_an_hour(): void
    {
        $annual = $this->annual($this->contract(weeklyHours: 35));

        // E16: 17.5 days on a 7-hour day.
        $annual->update(['deserved' => 17.5 * 7]);

        $this->assertSame(122.5, $annual->fresh()->deserved);
    }

    public function test_rescaling_for_a_new_working_day_keeps_the_fraction(): void
    {
        $contract = $this->contract();
        $annual = $this->annual($contract);
        $annual->update(['deserved' => 96, 'used' => 5]);

        // 8-hour day to 6: 5 used + 91 left × 6/8 = 73.25 (it was cut to 73).
        app(LeaveBalanceService::class)->rescaleForDailyHours($contract, 8, 6);

        $this->assertSame(73.25, $annual->fresh()->deserved);

        // And again to 7: 5 + 68.25 × 7/6 = 84.625, kept to two places.
        app(LeaveBalanceService::class)->rescaleForDailyHours($contract->fresh(), 6, 7);

        $this->assertSame(84.63, $annual->fresh()->deserved);
    }

    public function test_eligible_annual_hours_keep_their_fraction(): void
    {
        $contract = $this->contract(start: '2026-01-01', end: '2026-12-31');
        $annual = $this->annual($contract);
        $annual->update(['deserved' => 100]);

        // December: the third third is earned, so the whole 100 hours, not cut.
        $this->assertSame(100.0, $annual->fresh()->eligibleAnnualLeaveHours());

        // In the first third: 100 ÷ 3 = 33.33 (it was cut to 33).
        Carbon::setTestNow('2026-02-10');
        $this->assertSame(33.33, $annual->fresh()->eligibleAnnualLeaveHours());
    }

    public function test_the_seeder_writes_the_tier_table(): void
    {
        $this->seed(AnnualLeaveRuleSeeder::class);

        $tiers = AnnualLeaveRule::query()->orderBy('years_of_volunteering')->pluck('days', 'years_of_volunteering')->all();

        $this->assertSame([0 => 12, 2 => 14, 3 => 18, 5 => 20, 6 => 22, 7 => 24, 8 => 26, 9 => 28, 10 => 30], $tiers);
        $this->assertEqualsWithDelta(20 / 12, (float) AnnualLeaveRule::where('years_of_volunteering', 5)->value('day_per_month'), 0.0001);
    }

    public function test_running_the_seeder_twice_gives_the_same_table(): void
    {
        $this->seed(AnnualLeaveRuleSeeder::class);
        $first = AnnualLeaveRule::query()->orderBy('id')->get(['id', 'years_of_volunteering', 'days', 'day_per_month', 'updated_at'])->toArray();

        Carbon::setTestNow('2026-12-08 10:00:00');
        $this->seed(AnnualLeaveRuleSeeder::class);
        $second = AnnualLeaveRule::query()->orderBy('id')->get(['id', 'years_of_volunteering', 'days', 'day_per_month', 'updated_at'])->toArray();

        // Not even updated_at moves: nothing was rewritten.
        $this->assertSame($first, $second);
    }

    public function test_the_seeder_corrects_a_tier_and_leaves_rows_outside_the_table(): void
    {
        AnnualLeaveRule::where('years_of_volunteering', 0)->update(['days' => 10, 'day_per_month' => 0.8]);
        $stray = AnnualLeaveRule::create(['days' => 12, 'day_per_month' => 1, 'years_of_volunteering' => 1]);

        $this->seed(AnnualLeaveRuleSeeder::class);

        $this->assertSame(12, (int) AnnualLeaveRule::where('years_of_volunteering', 0)->value('days'));
        $this->assertTrue(AnnualLeaveRule::whereKey($stray->id)->exists());
        $this->assertSame(10, AnnualLeaveRule::count());
    }

    private function contract(string $start = '2027-01-01', string $end = '2027-12-31', int $weeklyHours = 40): Contract
    {
        $contract = Contract::create([
            'employee_id' => $this->employee->id,
            'position_id' => $this->position->id,
            'contract_type_id' => 1,
            'type' => ContractTypeEnum::FullTime,
            'is_active' => true,
            'start_date' => $start,
            'end_date' => $end,
            'weekly_hours' => $weeklyHours,
            'currency' => 1,
            'salary_per' => 1,
        ]);

        app(LeaveBalanceService::class)->create($contract);

        return $contract;
    }

    private function annual(Contract $contract): LeaveBalance
    {
        return LeaveBalance::where('contract_id', $contract->id)->where('type_id', LeaveTypeCases::Annual)->firstOrFail();
    }
}
