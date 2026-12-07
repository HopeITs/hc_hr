<?php

namespace Tests\Feature\Lifecycle;

use App\Enums\ApprovalDecision;
use App\Enums\ContractPlace;
use App\Enums\ContractType as EmploymentType;
use App\Enums\Currency;
use App\Enums\HiringCampaignStatus;
use App\Enums\LeaveTypeCases;
use App\Enums\Nationality;
use App\Enums\RecruitmentApplicationStatus as AppStatus;
use App\Enums\RecruitmentJobOfferStatus as OfferStatus;
use App\Enums\RecruitmentRequestMode;
use App\Enums\RecruitmentRequestStatus;
use App\Enums\RecruitmentRequestType;
use App\Enums\SalaryPer;
use App\Livewire\Auth\Login;
use App\Livewire\Settings\Password as PasswordSettings;
use App\Models\AnnualLeaveRule;
use App\Models\City;
use App\Models\Contract;
use App\Models\ContractType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeEntitlement;
use App\Models\Entitlement;
use App\Models\JobLevel;
use App\Models\LeaveType;
use App\Models\Permission;
use App\Models\Position;
use App\Models\PositionEntitlement;
use App\Models\Program;
use App\Models\RecruitmentRequest;
use App\Models\RecruitmentWorkflowInstance;
use App\Models\RecruitmentWorkflowInstanceStep;
use App\Models\Role;
use App\Models\User;
use App\Models\Vacancy;
use App\Notifications\CriticalPositionNeedsReplacement;
use App\Services\HiringCampaignService;
use App\Services\RecruitmentApplicationStatusService;
use App\Services\RecruitmentApprovalService;
use App\Services\RecruitmentHiringConversionService;
use App\Services\RecruitmentJobOfferService;
use App\Services\RecruitmentScopeResolver;
use App\Services\RecruitmentWorkflowInstanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use ReflectionProperty;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\BuildsRecruitmentApplications;
use Tests\Concerns\BuildsWorkflowFixtures;
use Tests\Concerns\CreatesHrFixtures;
use Tests\Concerns\RunsTheNightlySchedule;
use Tests\TestCase;

/**
 * One seat, from the day its holder leaves to the day the next one decides
 * what the first one left open, with nobody assigning anything by hand.
 *
 * Org chart (Aleppo): General Manager ← Program Manager (critical) ← Program
 * Officer; HR Officer (HR-ALP) ← General Manager.
 *
 *  1. The officer asks for a second officer: the approval waits on the PM.
 *  2. The PM's contract ends: the seat empties, the critical-seat alert goes
 *     out, the PM loses the manager role and can no longer decide the step.
 *  3. The GM asks for the seat to be filled; HR Aleppo approves; a vacancy opens.
 *  4. HR runs the campaign: selected → offer → accepted → hired on that seat.
 *  5. The new PM's account opens on the first morning; they sign in with the
 *     temporary password HR hands over, change it, and are a manager at once, see
 *     their team, hold the seat's Permissions Library defaults.
 *  6. That night the officer's pending approval goes to the new PM, who
 *     decides it; HR Aleppo then approves and the request applies.
 */
class PositionSuccessionScenarioTest extends TestCase
{
    use BuildsRecruitmentApplications, BuildsWorkflowFixtures, CreatesHrFixtures, RefreshDatabase, RunsTheNightlySchedule;

    private City $city;

    private Program $program;

    private JobLevel $level;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('en');
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-10-05 09:00:00', 'Europe/Istanbul'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // App\Models\Role, so each role gets its real baseline (Role::booted).
        foreach (['employee', 'manager', 'general-manager', 'HR-ALP', 'HR-SYR'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->city = $this->makeCity('ALP', '001');
        $this->program = Program::query()->forceCreate(['name' => 'Core', 'slug' => 'core', 'code' => '010', 'start_date' => now()->subYear(), 'is_active' => true]);
        $this->level = JobLevel::query()->forceCreate(['name_en' => 'Officer', 'name_ar' => 'مسؤول', 'grade' => 3]);

        foreach ([1 => 'Volunteer Contract', 3 => 'Trial Volunteer Contract', 5 => 'Specific Voluntary Service Contract'] as $id => $name) {
            ContractType::query()->forceCreate(['id' => $id, 'name_en' => $name, 'name_ar' => $name]);
        }
        AnnualLeaveRule::query()->create(['days' => 14, 'day_per_month' => 1.5, 'years_of_volunteering' => 0]);
        foreach ([LeaveTypeCases::Annual, LeaveTypeCases::FullSick, LeaveTypeCases::HalfSick, LeaveTypeCases::Unpaid] as $id) {
            LeaveType::query()->forceCreate(['id' => $id, 'name_en' => "Leave {$id}", 'name_ar' => "إجازة {$id}", 'base_days' => 12]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_seat_passes_whole_from_the_leaver_to_the_person_hired_into_it(): void
    {
        $gmSeat = $this->seat('MGT', 'General Manager');
        $pmSeat = $this->seat('PRG', 'Program Manager', $gmSeat);
        $pmSeat->forceFill(['is_critical' => true])->save();
        $officerSeat = $this->seat('PRG', 'Program Officer', $pmSeat, seats: 2);
        $hrSeat = $this->seat('HR', 'HR Officer', $gmSeat);

        $gm = $this->holder('general-manager', $gmSeat, '2026-01-01', '2027-12-31');
        $gm->givePermissionTo(Permission::findOrCreate(config('recruitment.user_level_permissions.top_level_requester'), 'web'));
        $hr = $this->holder('HR-ALP', $hrSeat, '2026-01-01', '2027-12-31');
        $oldPm = $this->holder('manager', $pmSeat, '2025-10-11', '2026-10-10');
        $officer = $this->holder('employee', $officerSeat, '2026-01-01', '2027-12-31');

        $email = Entitlement::query()->create(['name_en' => 'Work email', 'name_ar' => 'إيميل', 'category' => 'accounts', 'is_active' => true]);
        PositionEntitlement::query()->create(['entitlement_id' => $email->id, 'position_id' => $pmSeat->id]);

        $this->workflowDefinition($gm);
        $approvals = app(RecruitmentApprovalService::class);
        $scopes = app(RecruitmentScopeResolver::class);

        // 1. The officer's request waits on the PM.
        [$officerRequest, $officerFlow] = $this->send($officer, RecruitmentRequestType::FillVacancy, $officerSeat);
        $pmStep = $this->stepAt($officerFlow, 1);
        $this->assertSame($oldPm->id, (int) $pmStep->assigned_user_id);

        // 2. The PM's last day is 10 October.
        $this->runNights('2026-10-05', '2026-10-11');
        $this->assertSame(0, $pmSeat->fresh()->exist_emp, 'The seat is empty.');
        $this->assertFalse($oldPm->fresh()->hasRole('manager'), 'No running contract, no team: not a manager any more.');
        $this->assertFalse($scopes->canActOnStep($oldPm->fresh(), $pmStep->fresh()), 'The leaver cannot decide what waits on the seat.');
        $this->assertSame($oldPm->id, (int) $pmStep->fresh()->assigned_user_id, 'Nobody holds the seat yet: the step waits.');

        $this->travelTo(Carbon::parse('2026-10-12 07:40'));
        $this->artisan('positions:notify-critical')->assertSuccessful();
        Notification::assertSentTo($hr, CriticalPositionNeedsReplacement::class);
        Notification::assertSentTo($gm, CriticalPositionNeedsReplacement::class);

        // 3. The GM asks for the seat to be filled; HR Aleppo approves it.
        $this->travelTo(Carbon::parse('2026-10-12 10:00'));
        [$fillRequest, $fillFlow] = $this->send($gm, RecruitmentRequestType::FillVacancy, $pmSeat);
        $hrStep = $this->stepAt($fillFlow, 2);
        $this->assertNotNull($this->stepAt($fillFlow, 1)->decision_reason, 'The GM is at the top: no manager step.');
        $this->assertSame($hr->id, (int) $hrStep->assigned_user_id);
        $approvals->approve($hr, $hrStep, 1);
        $this->assertSame(RecruitmentRequestStatus::Applied, (int) $fillRequest->fresh()->status);
        $vacancy = Vacancy::query()->findOrFail($fillRequest->fresh()->target_vacancy_id);
        $this->assertSame($pmSeat->id, (int) $vacancy->position_id);

        // 4. The campaign, the offer, the hire.
        $campaign = app(HiringCampaignService::class)->create($hr, $vacancy);
        $campaign->forceFill(['status' => HiringCampaignStatus::Open])->save();
        $application = $this->applyTo($campaign->fresh(), $this->makeApplicant('New Manager'), ['status' => AppStatus::Interviewed]);
        // Selection after interviews is automatic (HR may no longer select by
        // hand): the same call the interview evaluation makes.
        app(RecruitmentApplicationStatusService::class)
            ->applyAutomaticSelection($hr, $application, ['green_count' => 1, 'red_count' => 0, 'red_in_general' => false]);

        $offers = app(RecruitmentJobOfferService::class);
        $offer = $offers->create($hr, $application->fresh(), [
            'contractTypeId' => 3, 'salary' => '900', 'currency' => Currency::USD, 'salaryPer' => SalaryPer::Month,
            'startDate' => '2026-10-15', 'endDate' => '2026-12-31', 'weeklyHours' => 40,
            'employmentType' => EmploymentType::FullTime, 'place' => ContractPlace::Onsite, 'probationDays' => 90, 'notes' => 'Transport allowance included.',
        ])->fresh();
        $offer = $offers->send($hr, $offer, $offer->current_version_id, null)->fresh();
        $offer = $offers->recordResponse($hr, $offer, $offer->current_version_id, OfferStatus::Accepted, 'Accepted.')->fresh();

        $console = new ReflectionProperty($this->app, 'isRunningInConsole');
        $console->setValue($this->app, false);
        app(RecruitmentHiringConversionService::class)->convert($hr, $offer->hiringConversion->fresh(), [
            'mode' => RecruitmentHiringConversionService::MODE_CREATE,
            'employee' => [
                'firstNameEn' => 'New', 'lastNameEn' => 'Manager', 'firstNameAr' => 'مدير', 'lastNameAr' => 'جديد',
                'fatherNameEn' => 'Father', 'fatherNameAr' => 'الأب', 'motherNameEn' => 'Mother', 'motherNameAr' => 'الأم',
                'nationality' => (string) Nationality::Syrian, 'nationalNumber' => '01234567891', 'gender' => '1',
                'maritalStatus' => '1', 'dob' => '1990-05-01', 'personalPhone' => '0944000001', 'personalEmail' => '',
                'username' => 'new.manager',
            ],
        ]);
        $console->setValue($this->app, true);

        $newPm = Employee::query()->where('username', 'new.manager')->sole();
        $this->assertSame(1, $pmSeat->fresh()->exist_emp);
        $this->assertSame(Vacancy::FILLED, $vacancy->fresh()->status);
        $this->assertTrue(EmployeeEntitlement::query()->where('employee_id', $newPm->id)->where('entitlement_id', $email->id)->exists(),
            'The seat\'s Permissions Library defaults reach the newcomer with the contract.');

        $this->assertNull($newPm->fresh()->account, 'The contract starts on the 15th: no account before then.');

        // 5. First day: the account opens by itself, HR hands over its temporary password, the newcomer signs in and changes it.
        $this->travelTo(Carbon::parse('2026-10-15 07:00'));
        $this->artisan('employees:open-hire-accounts')->assertSuccessful();
        $account = $newPm->fresh()->account;
        $this->assertNotNull($account, 'Nobody pressed anything: the account opened on the first morning.');
        $temporary = $account->handableTemporaryPassword();
        $this->assertNotNull($temporary);

        $this->travelTo(Carbon::parse('2026-10-15 08:30'));
        Livewire::test(Login::class)
            ->set('email', $account->email)
            ->set('password', $temporary)
            ->call('login')
            ->assertHasNoErrors();
        $this->get(route('dashboard'))->assertRedirect(route('settings.password'));
        Livewire::test(PasswordSettings::class)
            ->set('current_password', $temporary)
            ->set('password', 'Hope-Center-2026!x')
            ->set('password_confirmation', 'Hope-Center-2026!x')
            ->call('updatePassword')
            ->assertHasNoErrors();
        $this->assertFalse($account->fresh()->must_change_password);
        $this->assertNull($account->fresh()->temporary_password, 'Changed: HR can no longer read it.');
        Auth::logout();

        $account = $account->fresh();
        $this->assertTrue($account->hasRole('manager'), 'They lead a staffed seat: a manager at sign-in.');
        $this->assertSame('manager', $account->myRole(), 'And they start working as one.');
        $this->assertTrue(Contract::query()->visibleTo($account)->where('employee_id', $officer->employee_id)->exists(), 'They see their team.');

        // 6. That night the officer's pending approval reaches them, and they decide it.
        $this->runNight('2026-10-15');
        $pmStep = $this->stepAt($officerFlow, 1);
        $this->assertSame($account->id, (int) $pmStep->assigned_user_id);
        $this->assertTrue($scopes->canActOnStep($account->fresh(), $pmStep));

        $this->travelTo(Carbon::parse('2026-10-16 09:00'));
        $approvals->approve($account->fresh(), $pmStep, 1);
        $this->assertSame(ApprovalDecision::Approve, (int) $pmStep->fresh()->decision);
        $approvals->approve($hr->fresh(), $this->stepAt($officerFlow, 2), 1);
        $this->assertSame(RecruitmentRequestStatus::Applied, (int) $officerRequest->fresh()->status);

        // The leaver is stood down once the grace period is over.
        $this->runNights('2026-10-16', '2026-10-20');
        $this->assertFalse($oldPm->profile->fresh()->is_active);
    }

    // ── helpers ───────────────────────────────────────────────────────

    private function seat(string $department, string $title, ?Position $manager = null, int $seats = 1): Position
    {
        return Position::query()->forceCreate([
            'program_id' => $this->program->id, 'city_id' => $this->city->id, 'job_level_id' => $this->level->id,
            'department_id' => Department::query()->firstOrCreate(['code' => $department], ['name' => $department])->id,
            'direct_manager_id' => $manager?->id, 'title_en' => $title, 'title_ar' => $title,
            'max_emp' => $seats, 'exist_emp' => 0, 'is_active' => true,
        ]);
    }

    private function holder(string $role, Position $seat, string $from, string $to): User
    {
        $user = $this->makeUser($this->city, $role);
        if ($role !== 'employee') {
            $this->assignInactiveRole($user, 'employee');
        }
        Contract::query()->forceCreate([
            'employee_id' => $user->employee_id, 'position_id' => $seat->id, 'contract_type_id' => 1,
            'type' => EmploymentType::FullTime, 'start_date' => $from, 'end_date' => $to,
            'currency' => Currency::USD, 'salary_per' => SalaryPer::Month, 'weekly_hours' => 40,
            'is_active' => true, 'auto_renew' => false,
        ]);

        return $user->fresh();
    }

    /** @return array{0: RecruitmentRequest, 1: RecruitmentWorkflowInstance} */
    private function send(User $requester, int $type, Position $seat): array
    {
        $request = RecruitmentRequest::query()->create([
            'request_number' => 'RR-'.uniqid(),
            'requester_user_id' => $requester->id,
            'request_type' => $type,
            'mode' => RecruitmentRequestMode::Normal,
            'status' => RecruitmentRequestStatus::Submitted,
            'scope_city_id' => $this->city->id,
            'target_position_id' => $seat->id,
            'submitted_at' => now(),
        ]);
        $version = $request->versions()->create([
            'version_no' => 1, 'snapshot_json' => [], 'created_by_user_id' => $requester->id, 'submitted_at' => now(),
        ]);

        return [$request, app(RecruitmentWorkflowInstanceService::class)->start($request->fresh(), $version)];
    }

    private function stepAt(RecruitmentWorkflowInstance $instance, int $order): RecruitmentWorkflowInstanceStep
    {
        return $instance->steps()
            ->whereHas('workflowStep', fn ($query) => $query->where('step_order', $order))
            ->with(['workflowStep', 'workflowInstance.requestVersion'])
            ->sole();
    }
}
