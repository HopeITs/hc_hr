<?php

namespace Tests\Feature\AnnualLeave2027;

use App\Enums\ContractType as ContractTypeEnum;
use App\Enums\LeaveTypeCases;
use App\Exports\AnnualLeave2027ComparisonExport;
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
use App\Services\LeaveBalanceService;
use Carbon\Carbon;
use Database\Seeders\AnnualLeaveRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * L5 of docs/annual-leave-2027-tasks-ar.md: the comparison report and
 * leaves:recalculate --new-rules.
 */
class RolloutTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private const ANNUAL = 1;

    private const TRIAL = 3;

    private const REPORT = 'reports/test-comparison.xlsx';

    private City $city;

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

        $this->city = $this->makeCity('ALP', '001');

        $center = Center::query()->create([
            'name_en' => 'Hope Center',
            'name_ar' => 'مركز الرجاء',
            'city_id' => $this->city->id,
            'is_active' => true,
            'weekends' => 'friday',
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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_report_shows_e7_and_e8_at_their_new_figures(): void
    {
        $e7 = $this->employee('e7');
        $this->contract($e7, self::ANNUAL, '2021-01-01', '2023-12-31', balance: false);
        $e7Contract = $this->contract($e7, self::ANNUAL, '2027-01-01', '2027-12-31');
        $this->setAnnualDays($e7Contract, 12);

        $e8 = $this->employee('e8');
        $this->contract($e8, self::ANNUAL, '2022-01-01', '2023-06-30', balance: false);
        $this->contract($e8, self::ANNUAL, '2025-07-01', '2026-12-31', balance: false);
        $e8Contract = $this->contract($e8, self::ANNUAL, '2027-01-01', '2027-12-31');
        $this->setAnnualDays($e8Contract, 12);

        $rows = $this->report();

        $this->assertSame([12.0, 18.0, 6.0, '18', 36, 'none'], $this->figures($rows[$e7Contract->id]));
        $this->assertSame([12.0, 18.0, 6.0, '18', 36, 'none'], $this->figures($rows[$e8Contract->id]));
    }

    public function test_the_report_writes_nothing_to_the_database(): void
    {
        $employee = $this->employee('no-write');
        $this->contract($employee, self::ANNUAL, '2024-03-20', '2026-12-31', balance: false);
        $contract = $this->contract($employee, self::ANNUAL, '2027-01-01', '2027-12-31');
        $this->setAnnualDays($contract, 12);

        $before = $this->snapshot();

        $rows = $this->report();

        $this->assertSame(17.5, $rows[$contract->id][8]);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_contract_starting_before_2027_is_not_in_the_report_nor_recalculated(): void
    {
        $employee = $this->employee('old');
        $old = $this->contract($employee, self::ANNUAL, '2026-06-01', '2026-12-31');
        $this->setAnnualDays($old, 3);

        $this->assertArrayNotHasKey($old->id, $this->report());

        $this->artisan('leaves:recalculate', ['--new-rules' => true])->assertSuccessful();
        $this->assertSame(24.0, $this->annualHours($old));
    }

    public function test_recalculate_with_new_rules_applies_the_report_figure(): void
    {
        $employee = $this->employee('apply');
        $this->contract($employee, self::ANNUAL, '2024-03-20', '2026-12-31', balance: false);
        $contract = $this->contract($employee, self::ANNUAL, '2027-01-01', '2027-12-31');
        $this->setAnnualDays($contract, 12);

        $this->artisan('leaves:recalculate', ['--new-rules' => true, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(96.0, $this->annualHours($contract));

        $this->artisan('leaves:recalculate', ['--new-rules' => true])->assertSuccessful();
        $this->assertSame(140.0, $this->annualHours($contract));

        // E14: the report run again shows no difference.
        $this->assertSame(0.0, $this->report()[$contract->id][9]);
    }

    public function test_a_gap_awaiting_hrs_decision_and_a_joined_at_mismatch_are_noted(): void
    {
        $employee = $this->employee('notes', ['joined_at' => '2020-01-01']);
        $this->contract($employee, self::TRIAL, '2027-01-01', '2027-03-31');
        $next = $this->contract($employee, self::ANNUAL, '2027-05-16', '2027-12-31');

        $row = $this->report()[$next->id];

        $this->assertSame('undecided', $row[13]);
        $this->assertSame(45, $row[14]);
        $this->assertStringContainsString('needs HR\'s carry/reset decision', $row[15]);
        $this->assertStringContainsString('joined_at 2020-01-01 differs from first contract start 2027-01-01', $row[15]);
    }

    public function test_a_chain_shows_what_moves_across(): void
    {
        $employee = $this->employee('chain');
        $trial = $this->contract($employee, self::TRIAL, '2027-01-01', '2027-03-31');
        LeaveBalance::where('contract_id', $trial->id)->where('type_id', LeaveTypeCases::Annual)->update(['used' => 8]);
        $annual = $this->contract($employee, self::ANNUAL, '2027-04-01', '2027-12-31');

        $row = $this->report()[$annual->id];

        $this->assertSame('chain', $row[13]);
        $this->assertSame(2.0, $row[12]);
        $this->assertSame(11.0, $row[8]);
    }

    public function test_the_report_carries_no_pay_figure(): void
    {
        foreach (AnnualLeave2027ComparisonExport::HEADINGS as $heading) {
            $this->assertDoesNotMatchRegularExpression('/salary|pay|wage|amount/i', $heading);
        }
    }

    /** @return array<int, array<int, mixed>> rows keyed by contract id */
    private function report(): array
    {
        Excel::fake();

        $this->artisan('leaves:compare-2027', ['--output' => self::REPORT])->assertSuccessful();

        $rows = [];

        Excel::assertStored(self::REPORT, function (AnnualLeave2027ComparisonExport $export) use (&$rows) {
            foreach ($export->array() as $row) {
                $rows[$row[3]] = $row;
            }

            return true;
        });

        return $rows;
    }

    /** current, new, difference, tier, service months before, continuity */
    private function figures(array $row): array
    {
        return [$row[7], $row[8], $row[9], $row[10], $row[11], $row[13]];
    }

    private function snapshot(): array
    {
        return [
            Contract::count(),
            LeaveBalance::count(),
            LeaveBalance::orderBy('id')->get(['id', 'deserved', 'used', 'amendment_offset', 'overtime_credit'])->toArray(),
        ];
    }

    private function employee(string $username, array $attributes = []): Employee
    {
        $employee = $this->makeEmployee($this->city, "rollout-{$username}");
        $employee->forceFill(['joined_at' => null, ...$attributes])->save();

        return $employee;
    }

    private function contract(Employee $employee, int $typeId, string $start, string $end, bool $balance = true): Contract
    {
        $contract = Contract::create([
            'employee_id' => $employee->id,
            'position_id' => $this->position->id,
            'contract_type_id' => $typeId,
            'type' => ContractTypeEnum::FullTime,
            'is_active' => $end >= '2026-12-09',
            'start_date' => $start,
            'end_date' => $end,
            'weekly_hours' => 40,
            'currency' => 1,
            'salary_per' => 1,
        ]);

        if ($balance) {
            app(LeaveBalanceService::class)->create($contract);
        }

        return $contract;
    }

    private function setAnnualDays(Contract $contract, float $days): void
    {
        LeaveBalance::where('contract_id', $contract->id)
            ->where('type_id', LeaveTypeCases::Annual)
            ->update(['deserved' => $days * $contract->work_hour_per_day]);
    }

    private function annualHours(Contract $contract): float
    {
        return (float) LeaveBalance::where('contract_id', $contract->id)
            ->where('type_id', LeaveTypeCases::Annual)
            ->value('deserved');
    }
}
