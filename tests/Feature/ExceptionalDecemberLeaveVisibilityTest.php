<?php

namespace Tests\Feature;

use App\Enums\LeaveRequestStatus;
use App\Enums\LeaveTypeCases;
use App\Livewire\Employee\Leave\AllLeaveRequestModule;
use App\Livewire\Employee\Leave\AllLeaveRequestTable;
use App\Livewire\Inbox\Index as Inbox;
use App\Models\Center;
use App\Models\City;
use App\Models\Contract;
use App\Models\ContractType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\JobLevel;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Position;
use App\Models\Program;
use App\Models\User;
use App\Notifications\ExceptionalLeaveAwaitsHr;
use App\Services\LeaveDecisionAuthority;
use App\Services\LeaveRequestNextStep;
use App\Services\WorkInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * T1: a leave marked exceptional (December) is tagged where the manager
 * decides it (decision dialog, Team leaves row) and on the HR inbox card,
 * and listed first in the inbox. Synthetic data only.
 */
class ExceptionalDecemberLeaveVisibilityTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private City $city;

    private Position $managerSeat;

    private Position $teamSeat;

    private User $manager;

    private User $hr;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->city = $this->makeCity('HMS', '002');
        $center = Center::query()->create([
            'name_en' => 'Center', 'name_ar' => 'مركز', 'city_id' => $this->city->id,
            'is_active' => true, 'weekends' => '5,6', 'open_at' => '08:00:00', 'close_at' => '16:00:00',
        ]);
        LeaveType::query()->forceCreate(['id' => LeaveTypeCases::Annual, 'name_en' => 'Annual', 'name_ar' => 'سنوية', 'base_days' => 14]);
        ContractType::query()->firstOrCreate(['id' => 1], ['name_en' => 'Annual', 'name_ar' => 'سنوي']);

        $defaults = [
            'center_id' => $center->id, 'city_id' => $this->city->id,
            'department_id' => Department::query()->firstOrCreate(['code' => 'OPS'], ['name' => 'OPS'])->id,
            'job_level_id' => JobLevel::query()->forceCreate(['name_en' => 'Team', 'name_ar' => 'فريق', 'grade' => 6])->id,
            'program_id' => Program::query()->forceCreate(['name' => 'Study Zone', 'slug' => 'study-zone', 'code' => 'SZ', 'is_active' => true])->id,
            'max_emp' => 50, 'exist_emp' => 0, 'is_active' => true,
        ];
        $this->managerSeat = Position::query()->forceCreate($defaults + ['title_en' => 'Manager', 'title_ar' => 'مدير']);
        $this->teamSeat = Position::query()->forceCreate($defaults + ['title_en' => 'Team', 'title_ar' => 'فريق', 'direct_manager_id' => $this->managerSeat->id]);
        $hrSeat = Position::query()->forceCreate($defaults + ['title_en' => 'HR', 'title_ar' => 'HR']);

        $this->manager = $this->makeUser($this->city, 'manager', ['leaves.decide'], $this->employeeOn($this->managerSeat));
        $this->hr = $this->makeUser($this->city, 'HR-HMS', ['leaves.decide', 'leaves.review', 'leaves.view-all'], $this->employeeOn($hrSeat));
    }

    public function test_the_manager_sees_the_tag_in_the_decision_dialog_and_the_team_row(): void
    {
        $exceptional = $this->request(LeaveRequestStatus::Pending, exceptional: true);
        $plain = $this->request(LeaveRequestStatus::Pending, exceptional: false);
        $tag = __('leaves.exceptional-december');

        Livewire::actingAs($this->manager)->test(AllLeaveRequestModule::class)
            ->call('openDecision', $exceptional->id)
            ->assertSeeHtml('data-testid="decision-exceptional"')
            ->assertSee($tag);

        Livewire::actingAs($this->manager)->test(AllLeaveRequestModule::class)
            ->call('openDecision', $plain->id)
            ->assertDontSeeHtml('data-testid="decision-exceptional"');

        // Rendered as a tag, not escaped markup (found in the browser check).
        Livewire::actingAs($this->manager)->test(AllLeaveRequestTable::class)
            ->assertSeeHtml('data-variant="act"')
            ->assertDontSee('&lt;span class="hc-tag', false)
            ->assertSee($tag);
    }

    public function test_hr_sees_the_tag_and_exceptional_requests_come_first(): void
    {
        // The plain one waits longer, so only the exceptional rule can put the other first.
        $plain = $this->request(LeaveRequestStatus::Accepted, exceptional: false, approvedAt: now()->subDays(5));
        $exceptional = $this->request(LeaveRequestStatus::Accepted, exceptional: true, approvedAt: now()->subDay());

        $review = app(WorkInbox::class)->snapshot($this->hr)['rows']->where('action', 'review')->values();

        $this->assertSame([$exceptional->id, $plain->id], $review->pluck('id')->all());
        $this->assertTrue($review[0]['exceptional']);
        $this->assertFalse($review[1]['exceptional']);

        Livewire::actingAs($this->hr)->test(Inbox::class)
            ->set('filter', 'review')
            ->assertSeeHtml('data-testid="exceptional-tag"')
            ->assertSee(__('leaves.exceptional-december'));
    }

    public function test_the_inbox_card_has_no_tag_for_an_ordinary_request(): void
    {
        $this->request(LeaveRequestStatus::Accepted, exceptional: false, approvedAt: now()->subDay());

        Livewire::actingAs($this->hr)->test(Inbox::class)
            ->assertDontSeeHtml('data-testid="exceptional-tag"');
    }

    // --- HR approval gate (T1, option 2) -----------------------------------

    public function test_the_managers_acceptance_leaves_an_exceptional_leave_pending_for_hr(): void
    {
        Notification::fake();
        $leave = $this->request(LeaveRequestStatus::Pending, exceptional: true);
        $requester = $this->makeUser($this->city, 'employee', [], $leave->leaveBalance->contract->employee);

        $this->decide($this->manager, $leave, LeaveRequestStatus::Accepted)->assertHasNoErrors();

        $leave->refresh();
        $this->assertSame(LeaveRequestStatus::Pending, (int) $leave->status);
        $this->assertNotNull($leave->manager_approved_at);
        $this->assertSame((int) $this->manager->employee_id, (int) $leave->manager_approved_by);
        $this->assertNull($leave->approved_by);
        $this->assertTrue($leave->awaitsHrApproval());
        $this->assertSame(0.0, (float) $leave->leaveBalance->fresh()->used, 'nothing deducted before HR approves');

        // The manager has had their say; HR now decides, on its own basis.
        $this->assertFalse(Gate::forUser($this->manager)->allows('decide', $leave));
        $this->assertSame(LeaveDecisionAuthority::HR_APPROVAL, app(LeaveDecisionAuthority::class)->basisFor($this->hr, $leave));

        Notification::assertSentTo($this->hr, ExceptionalLeaveAwaitsHr::class);
        Notification::assertSentTo($requester, ExceptionalLeaveAwaitsHr::class);
        $this->assertSame(
            __('leaves.next-step.awaiting-hr-approval', ['manager' => "\u{2068}{$this->manager->profile->name}\u{2069}", 'city' => $this->city->name]),
            app(LeaveRequestNextStep::class)->describe($leave->fresh(), $requester),
        );

        $decide = app(WorkInbox::class)->snapshot($this->hr)['rows']->where('action', 'decide');
        $this->assertSame([$leave->id], $decide->pluck('id')->all());
        $this->assertSame([], app(WorkInbox::class)->snapshot($this->manager)['rows']->where('action', 'decide')->pluck('id')->all());

        Livewire::actingAs($this->hr)->test(Inbox::class)
            ->set('filter', 'decide')
            ->assertSeeHtml('data-testid="hr-approval-basis"');

        // The status no longer reads like an untouched request: it says it waits on HR.
        Livewire::actingAs($this->manager)->test(AllLeaveRequestTable::class)
            ->assertSeeHtml('data-testid="status-awaiting-hr"')
            ->assertSee(__('leaves.status.awaiting-hr'));
    }

    public function test_hr_approval_accepts_and_deducts(): void
    {
        $leave = $this->request(LeaveRequestStatus::Pending, exceptional: true);
        $this->decide($this->manager, $leave, LeaveRequestStatus::Accepted);

        $this->decide($this->hr, $leave->fresh(), LeaveRequestStatus::Accepted)->assertHasNoErrors();

        $leave->refresh();
        $this->assertSame(LeaveRequestStatus::Accepted, (int) $leave->status);
        $this->assertSame(LeaveDecisionAuthority::HR_APPROVAL, $leave->decision_basis);
        $this->assertSame((int) $this->hr->employee_id, (int) $leave->approved_by);
        $this->assertTrue($leave->hr_approved, 'HR approved it: nothing left to mark as seen');
        $this->assertGreaterThan(0, (float) $leave->leaveBalance->fresh()->used);
    }

    public function test_hr_can_reject_after_the_manager_approved(): void
    {
        $leave = $this->request(LeaveRequestStatus::Pending, exceptional: true);
        $this->decide($this->manager, $leave, LeaveRequestStatus::Accepted);

        $this->decide($this->hr, $leave->fresh(), LeaveRequestStatus::Rejected, 'Not in December.')->assertHasNoErrors();

        $leave->refresh();
        $this->assertSame(LeaveRequestStatus::Rejected, (int) $leave->status);
        $this->assertSame(0.0, (float) $leave->leaveBalance->fresh()->used);
    }

    public function test_an_ordinary_leave_is_still_decided_by_the_manager_alone(): void
    {
        $leave = $this->request(LeaveRequestStatus::Pending, exceptional: false);

        $this->decide($this->manager, $leave, LeaveRequestStatus::Accepted)->assertHasNoErrors();

        $leave->refresh();
        $this->assertSame(LeaveRequestStatus::Accepted, (int) $leave->status);
        $this->assertNull($leave->manager_approved_at);
    }

    public function test_the_manager_rejecting_an_exceptional_leave_is_final(): void
    {
        $leave = $this->request(LeaveRequestStatus::Pending, exceptional: true);

        $this->decide($this->manager, $leave, LeaveRequestStatus::Rejected, 'No.')->assertHasNoErrors();

        $this->assertSame(LeaveRequestStatus::Rejected, (int) $leave->fresh()->status);
    }

    private function decide(User $user, LeaveRequest $leave, int $status, ?string $reason = null): Testable
    {
        return Livewire::actingAs($user)->test(AllLeaveRequestModule::class)
            ->call('openDecision', $leave->id)
            ->set('form.status', $status)
            ->set('form.reject_reason', $reason)
            ->call('submitDecision');
    }

    private function employeeOn(Position $seat): Employee
    {
        $employee = $this->makeEmployee($this->city, 'person-'.(++$this->seq).'-'.uniqid());

        Contract::query()->create([
            'employee_id' => $employee->id, 'position_id' => $seat->id, 'contract_type_id' => 1,
            'start_date' => today()->subMonths(6)->toDateString(), 'end_date' => today()->addMonths(6)->toDateString(),
            'currency' => 2, 'salary_per' => 1, 'salary' => 1000, 'weekly_hours' => 40, 'is_active' => true, 'auto_renew' => false,
        ]);

        return $employee;
    }

    private function request(int $status, bool $exceptional, $approvedAt = null): LeaveRequest
    {
        $contract = Contract::query()->where('employee_id', $this->employeeOn($this->teamSeat)->id)->firstOrFail();
        $balance = LeaveBalance::query()->create(['contract_id' => $contract->id, 'type_id' => LeaveTypeCases::Annual, 'deserved' => 112, 'used' => 0]);
        $start = today()->setDate((int) today()->year, 12, 15);

        return LeaveRequest::query()->forceCreate([
            'leave_balance_id' => $balance->id, 'type' => 'day', 'reason' => 'private', 'status' => $status,
            'start_at' => $start, 'end_at' => $start, 'is_exceptional' => $exceptional,
            'approved_at' => $approvedAt, 'approved_by' => $approvedAt ? $this->manager->employee_id : null,
        ]);
    }
}
