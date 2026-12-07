<?php

namespace Tests\Feature\Leave;

use App\Enums\ApprovalDecision;
use App\Enums\ContractType as EmploymentType;
use App\Enums\LeaveRequestStatus;
use App\Enums\RecruitmentEventType;
use App\Livewire\Probation\Review as ProbationReviewPage;
use App\Livewire\Recruitment\Requests\Details;
use App\Models\City;
use App\Models\Contract;
use App\Models\ContractType;
use App\Models\Department;
use App\Models\JobLevel;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Position;
use App\Models\ProbationReview;
use App\Models\Program;
use App\Models\RecruitmentWorkflowInstance;
use App\Models\RecruitmentWorkflowInstanceStep;
use App\Models\Role;
use App\Models\User;
use App\Notifications\LeaveCoverCopy;
use App\Notifications\NamedAsLeaveCover;
use App\Notifications\NewLeaveRequest;
use App\Notifications\ProbationFinalThird;
use App\Notifications\RecruitmentApprovalAwaiting;
use App\Notifications\RolesSuspendedForNoContract;
use App\Services\LeaveNotificationService;
use App\Services\ManagerAbsence;
use App\Services\ProbationReviews;
use App\Services\Recruitment\ApprovalSuccession;
use App\Services\RecruitmentApprovalService;
use App\Services\RecruitmentApprovalTrack;
use App\Support\AccessPermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\BuildsWorkflowFixtures;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * A manager on an accepted leave (decided 2026-12-02): the alternative they
 * named is told, and gets a copy of the work that waits on the manager; the
 * decision never passes to the alternative. When every holder of the manager
 * position is away, HR of the city decides in their place, recorded as on
 * their behalf: leave requests already worked this way, now probation and the
 * recruitment manager step do too.
 */
class ManagerOnLeaveCoverTest extends TestCase
{
    use BuildsWorkflowFixtures, CreatesHrFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('en');
        Carbon::setTestNow(Carbon::parse('2026-10-14 10:00:00'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['employee', 'manager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_alternative_is_told_once_when_the_leave_is_accepted(): void
    {
        [$manager, , $cover] = $this->team();
        $leave = $this->leaveFor($manager, $cover, LeaveRequestStatus::Accepted);

        app(LeaveNotificationService::class)->sendDecision($leave);
        app(LeaveNotificationService::class)->sendAlternativeChanged($leave, null, $cover->employee_id);

        $this->assertSame(1, $cover->notifications()->where('type', NamedAsLeaveCover::class)->count());
        $this->assertSame('leave_cover', $cover->notifications()->first()->data['subject']['type'], 'Not the leave request: the alternative may not open it.');
    }

    public function test_a_rejected_leave_names_nobody(): void
    {
        [$manager, , $cover] = $this->team();
        $leave = $this->leaveFor($manager, $cover, LeaveRequestStatus::Rejected);

        app(LeaveNotificationService::class)->sendDecision($leave);

        $this->assertSame(0, $cover->notifications()->where('type', NamedAsLeaveCover::class)->count());
    }

    public function test_work_waiting_on_an_away_manager_is_copied_to_the_alternative_for_information(): void
    {
        [$manager, $officer, $cover] = $this->team();
        $this->leaveFor($manager, $cover, LeaveRequestStatus::Accepted);
        $review = $this->trialReviewFor($officer);

        $manager->notify(new ProbationFinalThird($review, 'manager'));

        $copy = $cover->notifications()->where('type', LeaveCoverCopy::class)->sole();
        $this->assertStringStartsWith('While ', $copy->data['title']['en']);
        $this->assertNull($copy->data['url'], 'Information only: no link to a page that is not theirs.');
        $this->assertStringStartsWith('Sent to ', $copy->data['body']['en']);
        $this->assertSame(1, $manager->notifications()->where('type', ProbationFinalThird::class)->count(), 'The manager keeps the original.');
    }

    public function test_nothing_is_copied_when_the_manager_is_at_work(): void
    {
        [$manager, $officer, $cover] = $this->team();
        $this->leaveFor($manager, $cover, LeaveRequestStatus::Accepted, startsInDays: 3);

        $manager->notify(new ProbationFinalThird($this->trialReviewFor($officer), 'manager'));

        $this->assertSame(0, $cover->notifications()->where('type', LeaveCoverCopy::class)->count());
    }

    public function test_only_work_notices_are_copied_never_personal_or_security_ones(): void
    {
        [$manager, $officer, $cover] = $this->team();
        $this->leaveFor($manager, $cover, LeaveRequestStatus::Accepted);

        $manager->notify(new ProbationFinalThird($this->trialReviewFor($officer), 'employee'));
        $manager->notify(new RolesSuspendedForNoContract($manager->profile, ['HR-ALP'], [], []));

        $this->assertSame(0, $cover->notifications()->where('type', LeaveCoverCopy::class)->count());
    }

    public function test_hr_decides_a_probation_review_on_behalf_of_a_manager_who_is_away(): void
    {
        [$manager, $officer, $cover, $hr] = $this->team();
        $review = $this->trialReviewFor($officer);
        $reviews = app(ProbationReviews::class);

        $this->assertFalse($reviews->canDecide($hr, $review), 'The manager is at work: theirs to decide.');
        $this->assertFalse($reviews->canDecide($cover, $review), 'Never the alternative.');

        $this->leaveFor($manager, $cover, LeaveRequestStatus::Accepted);

        $this->assertFalse($reviews->canDecide($cover, $review), 'Never the alternative, even while covering.');
        $this->assertTrue($reviews->canDecide($manager, $review), 'The manager still may.');
        $this->assertTrue($reviews->request($review, ProbationReview::CONFIRM, 'Good work.', $hr));

        $logged = Activity::query()->where('log_name', 'probation')->where('description', 'probation_requested')->sole();
        $this->assertSame([$manager->employee_id], $logged->properties['on_behalf_of']);
        Livewire::actingAs($hr)->test(ProbationReviewPage::class, ['review' => $review])->assertSeeHtml('data-testid="probation-on-behalf"');
    }

    public function test_hr_decides_a_recruitment_manager_step_on_behalf_of_a_manager_who_is_away(): void
    {
        ['instance' => $instance, 'manager' => $manager, 'hr' => $hr] = $this->workflow();
        $approvals = app(RecruitmentApprovalService::class);
        $step = $this->stepAt($instance, 1);

        try {
            $approvals->approve($hr, $step, 1);
            $this->fail('HR decided a step the manager is at work to decide.');
        } catch (ValidationException) {
            $this->assertNull($step->fresh()->decision);
        }

        $this->leaveFor($manager, null, LeaveRequestStatus::Accepted);

        $this->assertSame(1, app(ApprovalSuccession::class)->tellHrOfAbsentApprovers());
        $this->assertSame(0, app(ApprovalSuccession::class)->tellHrOfAbsentApprovers(), 'Once per step and leave.');
        $this->assertSame(1, $hr->notifications()->where('type', RecruitmentApprovalAwaiting::class)->count());
        $this->assertSame('Request '.$instance->request->request_number.' is waiting on you (manager approval: the manager is on leave, and you may decide it on their behalf).', $hr->notifications()->first()->data['body']['en']);

        // The request page offers HR the decision, saying it is on the manager's behalf.
        Livewire::actingAs($hr)->test(Details::class, ['requestId' => $instance->request_id])->assertSeeHtml('data-testid="decide-on-behalf"');

        $approvals->approve($hr, $this->stepAt($instance, 1), 1);

        $this->assertSame(ApprovalDecision::Approve, (int) $step->fresh()->decision);
        $this->assertSame($manager->id, (int) $step->fresh()->assigned_user_id, 'The step stays the manager\'s.');
        $event = $instance->request->events()->where('event_type', RecruitmentEventType::StepApproved)->sole();
        $this->assertSame($manager->id, (int) $event->meta['on_behalf_of_user_id']);
        $this->assertStringContainsString('"on_behalf_of":'.json_encode($manager->profile->name), collect(app(RecruitmentApprovalTrack::class)->for($instance->request->fresh()))->toJson());
    }

    public function test_a_substitute_may_ask_for_leave_on_the_same_dates_and_their_manager_is_warned(): void
    {
        [$manager, $officer, $cover] = $this->team();
        $this->leaveFor($officer, $cover, LeaveRequestStatus::Accepted, startsInDays: 5);
        $own = $this->leaveFor($cover, null, LeaveRequestStatus::Pending, startsInDays: 6);

        $duties = app(ManagerAbsence::class)->coverDuties($own);
        $this->assertCount(1, $duties);
        $this->assertSame('accepted', $duties[0]['status']);

        app(LeaveNotificationService::class)->sendNewRequest($own);

        $notice = $manager->notifications()->where('type', NewLeaveRequest::class)->sole();
        $this->assertStringContainsString('named alternative of', $notice->data['body']['en']);
        $this->assertStringContainsString('البديل المسمّى', $notice->data['body']['ar']);
        $this->assertSame(LeaveRequestStatus::Pending, (int) $own->fresh()->status, 'Warned, never refused.');

        $this->blade("@include('livewire.employee.leave.partials.cover-duty', ['duties' => \$duties])", ['duties' => $duties])
            ->assertSee('Alternative')
            ->assertSee('data-testid="cover-duty"', false);
    }

    public function test_no_warning_when_the_dates_do_not_meet_or_the_leave_was_refused(): void
    {
        [, $officer, $cover] = $this->team();
        $this->leaveFor($officer, $cover, LeaveRequestStatus::Accepted, startsInDays: 1);
        $this->leaveFor($officer, $cover, LeaveRequestStatus::Rejected, startsInDays: 10);
        $own = $this->leaveFor($cover, null, LeaveRequestStatus::Pending, startsInDays: 10);

        $this->assertSame([], app(ManagerAbsence::class)->coverDuties($own));
    }

    public function test_the_substitute_gets_no_copy_of_their_own_request(): void
    {
        [$manager, , $cover] = $this->team();
        $this->leaveFor($manager, $cover, LeaveRequestStatus::Accepted);
        $own = $this->leaveFor($cover, null, LeaveRequestStatus::Pending, startsInDays: 1);

        app(LeaveNotificationService::class)->sendNewRequest($own);

        $this->assertSame(1, $manager->notifications()->where('type', NewLeaveRequest::class)->count());
        $this->assertSame(0, $cover->notifications()->where('type', LeaveCoverCopy::class)->count());
    }

    // ── helpers ───────────────────────────────────────────────────────

    /** @return array{0: User, 1: User, 2: User, 3: User} manager, their officer, a colleague who covers, city HR */
    private function team(): array
    {
        $city = $this->makeCity('ALP', '001');
        $program = Program::query()->forceCreate(['name' => 'Core', 'slug' => 'core-'.uniqid(), 'code' => uniqid('P'), 'is_active' => true]);
        $level = JobLevel::query()->forceCreate(['name_en' => 'Officer', 'name_ar' => 'مسؤول', 'grade' => 3]);
        $department = Department::query()->forceCreate(['name' => 'PRG', 'code' => uniqid('D')]);
        foreach ([1 => 'Volunteer Contract', 3 => 'Trial Volunteer Contract'] as $id => $name) {
            ContractType::query()->forceCreate(['id' => $id, 'name_en' => $name, 'name_ar' => $name]);
        }
        $seat = fn (string $title, ?Position $manager = null, int $seats = 1) => Position::query()->forceCreate([
            'program_id' => $program->id, 'city_id' => $city->id, 'job_level_id' => $level->id, 'department_id' => $department->id,
            'direct_manager_id' => $manager?->id, 'title_en' => $title, 'title_ar' => $title, 'max_emp' => $seats, 'exist_emp' => 0, 'is_active' => true,
        ]);

        $managerSeat = $seat('Program Manager');
        $officerSeat = $seat('Program Officer', $managerSeat, 2);

        $manager = $this->holding($this->makeUser($city, 'manager'), $managerSeat, 1);
        $officer = $this->holding($this->makeUser($city, 'employee'), $officerSeat, 3);
        $cover = $this->holding($this->makeUser($city, 'employee'), $officerSeat, 1);
        $hr = $this->makeUser($city, 'HR-ALP', AccessPermissionCatalog::roleGrantableNames());

        return [$manager, $officer, $cover, $hr];
    }

    private function holding(User $user, Position $seat, int $contractTypeId): User
    {
        Contract::query()->forceCreate([
            'employee_id' => $user->employee_id, 'position_id' => $seat->id, 'contract_type_id' => $contractTypeId,
            'type' => EmploymentType::FullTime, 'start_date' => now()->subMonths(2)->toDateString(),
            'end_date' => now()->addMonth()->toDateString(), 'currency' => 2, 'salary_per' => 1, 'weekly_hours' => 40,
            'is_active' => true, 'auto_renew' => false,
        ]);

        return $user->fresh();
    }

    private function leaveFor(User $user, ?User $cover, int $status, int $startsInDays = 0): LeaveRequest
    {
        $contract = Contract::query()->where('employee_id', $user->employee_id)->latest('id')->firstOrFail();
        $type = LeaveType::query()->firstOrCreate(['name_en' => 'Annual Leave'], ['name_ar' => 'إجازة سنوية', 'base_days' => 20]);
        $balance = LeaveBalance::query()->forceCreate(['contract_id' => $contract->id, 'type_id' => $type->id, 'deserved' => 160, 'used' => 0]);

        return LeaveRequest::query()->forceCreate([
            'leave_balance_id' => $balance->id,
            'type' => 'day',
            'start_at' => today()->addDays($startsInDays),
            'end_at' => today()->addDays($startsInDays + 2),
            'reason' => 'Annual leave.',
            'status' => $status,
            'reject_reason' => $status === LeaveRequestStatus::Rejected ? 'Not this week.' : null,
            'alternative_employee_id' => $cover?->employee_id,
        ])->fresh();
    }

    private function trialReviewFor(User $officer): ProbationReview
    {
        $contract = Contract::query()->where('employee_id', $officer->employee_id)->firstOrFail();

        return ProbationReview::query()->forceCreate([
            'contract_id' => $contract->id, 'employee_id' => $officer->employee_id, 'started_at' => now(),
        ])->fresh();
    }

    private function stepAt(RecruitmentWorkflowInstance $instance, int $order): RecruitmentWorkflowInstanceStep
    {
        return $instance->steps()
            ->whereHas('workflowStep', fn ($query) => $query->where('step_order', $order))
            ->with(['workflowStep', 'workflowInstance.requestVersion'])
            ->sole();
    }
}
