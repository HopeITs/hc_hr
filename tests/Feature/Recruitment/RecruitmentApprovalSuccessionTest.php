<?php

namespace Tests\Feature\Recruitment;

use App\Enums\ApprovalDecision;
use App\Enums\RecruitmentEventType;
use App\Models\Contract;
use App\Models\Position;
use App\Models\RecruitmentWorkflowInstance;
use App\Models\RecruitmentWorkflowInstanceStep;
use App\Models\User;
use App\Notifications\RecruitmentApprovalAwaiting;
use App\Services\RecruitmentApprovalService;
use App\Services\RecruitmentWorkflowInstanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsWorkflowFixtures;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * An open recruitment approval belongs to the seat, not to the person who held
 * it when the request was sent (Recruitment\ApprovalSuccession): when the
 * approver leaves the seat, the nightly run hands the step to whoever holds
 * it now, and that person decides it with nobody reassigning anything by hand.
 */
class RecruitmentApprovalSuccessionTest extends TestCase
{
    use BuildsWorkflowFixtures, CreatesHrFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Notification::fake();
    }

    public function test_a_manager_who_leaves_hands_the_open_step_to_the_new_holder_of_the_seat(): void
    {
        ['request' => $request, 'instance' => $instance, 'manager' => $oldManager] = $this->workflow();
        $step = $this->stepAt($instance, 1);
        $seat = Position::query()->findOrFail($step->assigned_scope_id);
        $this->assertSame($oldManager->id, (int) $step->assigned_user_id);

        $this->leave($oldManager);
        $newManager = $this->takeSeat($seat, 'manager');

        $this->artisan('access:sync-org-roles')->assertSuccessful();

        $this->assertSame($newManager->id, (int) $step->fresh()->assigned_user_id);
        $this->assertDatabaseHas('recruitment_request_events', [
            'recruitment_request_id' => $request->id,
            'event_type' => RecruitmentEventType::StepReassigned,
        ]);
        Notification::assertSentTo($newManager, RecruitmentApprovalAwaiting::class);

        app(RecruitmentApprovalService::class)->approve($newManager->fresh(), $this->stepAt($instance, 1), 1);
        $this->assertSame(ApprovalDecision::Approve, (int) $step->fresh()->decision);
        $this->assertSame(2, (int) $instance->fresh()->current_step_order);
    }

    public function test_a_step_sent_while_the_seat_was_empty_goes_to_whoever_fills_it(): void
    {
        ['instance' => $instance, 'manager' => $oldManager] = $this->workflow();
        $step = $this->stepAt($instance, 1);
        $seat = Position::query()->findOrFail($step->assigned_scope_id);
        $step->forceFill(['assigned_user_id' => null])->save();
        $this->leave($oldManager);

        $this->artisan('access:sync-org-roles')->assertSuccessful();
        $this->assertNull($step->fresh()->assigned_user_id, 'Nobody holds the seat yet: HR was told, nothing moves.');

        $newManager = $this->takeSeat($seat, 'manager');
        $this->artisan('access:sync-org-roles')->assertSuccessful();

        $this->assertSame($newManager->id, (int) $step->fresh()->assigned_user_id);
    }

    public function test_a_seat_with_two_holders_moves_nothing(): void
    {
        ['instance' => $instance, 'manager' => $oldManager] = $this->workflow();
        $step = $this->stepAt($instance, 1);
        $seat = Position::query()->findOrFail($step->assigned_scope_id);
        $seat->forceFill(['max_emp' => 3])->save();

        $this->leave($oldManager);
        $this->takeSeat($seat, 'manager');
        $this->takeSeat($seat, 'manager');

        $this->artisan('access:sync-org-roles')->assertSuccessful();

        $this->assertSame($oldManager->id, (int) $step->fresh()->assigned_user_id, 'Two people hold the seat: which one is HR\'s call.');
    }

    public function test_an_approver_still_in_the_seat_keeps_the_step(): void
    {
        ['instance' => $instance, 'manager' => $manager] = $this->workflow();
        $step = $this->stepAt($instance, 1);

        $this->artisan('access:sync-org-roles')->assertSuccessful();

        $this->assertSame($manager->id, (int) $step->fresh()->assigned_user_id);
        $this->assertSame(0, $instance->request->events()->where('event_type', RecruitmentEventType::StepReassigned)->count());
    }

    public function test_city_hr_working_as_an_employee_is_still_the_hr_approver(): void
    {
        ['instance' => $instance, 'hr' => $hr] = $this->workflowWithHrSwitchedToEmployee();

        $this->assertSame($hr->id, (int) $this->stepAt($instance, 2)->assigned_user_id,
            'Holding HR-HMS is what counts, not the role they were working in when the request was sent.');
    }

    public function test_the_city_hr_step_follows_the_hr_role_to_whoever_inherited_it(): void
    {
        ['instance' => $instance, 'manager' => $manager, 'hr' => $oldHr] = $this->workflow();
        app(RecruitmentApprovalService::class)->approve($manager, $this->stepAt($instance, 1), 1);
        $step = $this->stepAt($instance, 2);
        $this->assertSame($oldHr->id, (int) $step->assigned_user_id);

        // The old HR leaves; the newcomer holds HR-HMS but works as an employee until they sign in.
        $this->leave($oldHr);
        $hrSeat = Position::query()->findOrFail($this->stepAt($instance, 1)->assigned_scope_id)
            ->replicate()->fill(['direct_manager_id' => null, 'title_en' => 'HR Officer', 'exist_emp' => 0]);
        $hrSeat->save();
        $newHr = $this->assignInactiveRole($this->takeSeat($hrSeat, 'employee'), 'HR-HMS');

        $this->artisan('access:sync-org-roles')->assertSuccessful();
        $this->assertSame($newHr->id, (int) $step->fresh()->assigned_user_id);

        // Working in the HR role, they decide it.
        $newHr->setActiveRole($newHr->roles()->where('name', 'HR-HMS')->value('roles.id'));
        app(RecruitmentApprovalService::class)->approve($newHr->fresh(), $this->stepAt($instance, 2), 1);
        $this->assertSame(ApprovalDecision::Approve, (int) $step->fresh()->decision);
    }

    // ── helpers ───────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function workflowWithHrSwitchedToEmployee(): array
    {
        $fixture = $this->workflow();
        $hr = $this->assignInactiveRole($fixture['hr'], 'employee');
        $hr->setActiveRole($hr->roles()->where('name', 'employee')->value('roles.id'));
        $this->assertSame('employee', $hr->fresh()->myRole());

        // A second request from the same requester, sent while HR works as an employee.
        $request = $fixture['request']->replicate(['request_number'])->fill(['request_number' => 'RR-'.uniqid()]);
        $request->save();
        $version = $request->versions()->create([
            'version_no' => 1, 'snapshot_json' => [], 'created_by_user_id' => $fixture['requester']->id, 'submitted_at' => now(),
        ]);
        $instance = app(RecruitmentWorkflowInstanceService::class)->start($request->fresh(), $version);

        return ['instance' => $instance, 'hr' => $hr];
    }

    private function leave(User $user): void
    {
        Contract::query()->where('employee_id', $user->employee_id)->get()->each(fn (Contract $contract) => $contract->forceFill([
            'end_date' => now()->subDay()->toDateString(), 'is_active' => false,
        ])->save());
        $user->profile->update(['is_active' => false]);
    }

    private function takeSeat(Position $seat, string $role): User
    {
        $city = $seat->city;
        $user = $this->makeUser($city, $role);
        Contract::query()->forceCreate([
            'employee_id' => $user->employee_id,
            'position_id' => $seat->id,
            'contract_type_id' => Contract::query()->value('contract_type_id'),
            'start_date' => now()->subDay(),
            'end_date' => now()->addYear(),
            'currency' => 2,
            'salary_per' => 1,
            'weekly_hours' => 40,
            'is_active' => true,
        ]);

        return $user->fresh();
    }

    private function stepAt(RecruitmentWorkflowInstance $instance, int $order): RecruitmentWorkflowInstanceStep
    {
        return $instance->steps()
            ->whereHas('workflowStep', fn ($query) => $query->where('step_order', $order))
            ->with(['workflowStep', 'workflowInstance.requestVersion'])
            ->sole();
    }
}
