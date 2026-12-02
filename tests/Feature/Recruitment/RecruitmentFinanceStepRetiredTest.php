<?php

namespace Tests\Feature\Recruitment;

use App\Enums\RecruitmentEventType;
use App\Enums\RecruitmentRequestMode;
use App\Enums\RecruitmentRequestStatus;
use App\Enums\RecruitmentRequestType;
use App\Enums\RecruitmentScopeType;
use App\Enums\WorkflowSkipReason;
use App\Enums\WorkflowStepKey;
use App\Models\ContractType;
use App\Models\Department;
use App\Models\JobLevel;
use App\Models\Program;
use App\Models\RecruitmentRequest;
use App\Models\RecruitmentWorkflowDefinition;
use App\Models\RecruitmentWorkflowDefinitionVersion;
use App\Models\RecruitmentWorkflowInstance;
use App\Models\RecruitmentWorkflowInstanceStep;
use App\Models\User;
use App\Notifications\RecruitmentApprovalAwaiting;
use App\Services\RecruitmentApprovalService;
use App\Services\RecruitmentWorkflowInstanceService;
use App\Support\AccessPermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsWorkflowFixtures;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * The migration that retires the financial step, run against requests that
 * started on the old three-step workflow (manager, finance, governorate HR).
 */
class RecruitmentFinanceStepRetiredTest extends TestCase
{
    use BuildsWorkflowFixtures, CreatesHrFixtures, RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_06_000001_retire_recruitment_finance_step.php';

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
    }

    public function test_a_request_waiting_on_finance_moves_on_to_governorate_hr_who_is_told(): void
    {
        ['instance' => $instance, 'manager' => $manager, 'hr' => $hr, 'request' => $request] = $this->oldWorkflow();

        $this->stepAt($instance, 1)->forceFill([
            'decision' => 1, 'acted_at' => now(), 'acted_by_user_id' => $manager->id,
        ])->save();
        $instance->forceFill(['current_step_order' => 2])->save();

        Notification::fake();
        $this->retireFinance();

        $finance = $this->stepAt($instance, 2);
        $this->assertNull($finance->decision);
        $this->assertSame('skip:'.WorkflowSkipReason::StepRetired, $finance->decision_reason);
        $this->assertNotNull($finance->acted_at);

        $this->assertSame(3, (int) $instance->fresh()->current_step_order);
        $this->assertSame($hr->id, $this->stepAt($instance, 3)->assigned_user_id);

        $this->assertDatabaseHas('recruitment_request_events', [
            'recruitment_request_id' => $request->id,
            'event_type' => RecruitmentEventType::StepSkipped,
            'workflow_step_id' => $finance->workflow_step_id,
        ]);
        $this->assertDatabaseHas('recruitment_request_events', [
            'recruitment_request_id' => $request->id,
            'event_type' => RecruitmentEventType::WorkflowAdvanced,
        ]);
        Notification::assertSentTo($hr, RecruitmentApprovalAwaiting::class);
        Notification::assertNotSentTo($manager, RecruitmentApprovalAwaiting::class);
    }

    public function test_the_definition_gets_a_new_version_without_finance_and_keeps_the_old_one(): void
    {
        ['definitionVersion' => $old] = $this->oldWorkflow();

        $this->retireFinance();

        $this->assertFalse((bool) $old->fresh()->is_active);
        $this->assertSame(3, $old->steps()->count(), 'The old version keeps its steps for the history.');

        $new = RecruitmentWorkflowDefinitionVersion::query()
            ->where('definition_id', $old->definition_id)
            ->where('is_active', true)
            ->sole();

        $this->assertSame(2, (int) $new->version_no);
        $this->assertSame(['manager', 'governorate_hr'], $new->rules_json['normal_path']);
        $this->assertSame(
            [1 => WorkflowStepKey::ManagerApproval, 2 => WorkflowStepKey::GovernorateHrApproval],
            $new->steps()->orderBy('step_order')->get()
                ->mapWithKeys(fn ($step) => [(int) $step->step_order => (int) $step->step_key])
                ->all(),
        );
    }

    public function test_a_request_still_with_the_manager_goes_from_the_manager_straight_to_governorate_hr(): void
    {
        ['instance' => $instance, 'manager' => $manager, 'hr' => $hr] = $this->oldWorkflow();

        $this->retireFinance();

        $this->assertSame(1, (int) $instance->fresh()->current_step_order, 'The manager is still deciding.');
        $this->assertSame('skip:'.WorkflowSkipReason::StepRetired, $this->stepAt($instance, 2)->decision_reason);

        app(RecruitmentApprovalService::class)->approve($manager, $this->stepAt($instance, 1), 1);

        $this->assertSame(3, (int) $instance->fresh()->current_step_order);
        $this->assertSame(RecruitmentRequestStatus::UnderReview, (int) $instance->request->fresh()->status);
        $this->assertSame($hr->id, $this->stepAt($instance, 3)->assigned_user_id);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        ['instance' => $instance, 'request' => $request, 'definitionVersion' => $old] = $this->oldWorkflow();
        $instance->forceFill(['current_step_order' => 2])->save();

        $this->retireFinance();
        $versions = RecruitmentWorkflowDefinitionVersion::query()->where('definition_id', $old->definition_id)->count();
        $events = $request->events()->count();
        $actedAt = $this->stepAt($instance, 2)->acted_at;

        Notification::fake();
        $this->retireFinance();

        $this->assertSame($versions, RecruitmentWorkflowDefinitionVersion::query()->where('definition_id', $old->definition_id)->count());
        $this->assertSame($events, $request->events()->count());
        $this->assertEquals($actedAt, $this->stepAt($instance, 2)->acted_at);
        Notification::assertNothingSent();
    }

    public function test_a_new_request_after_the_retirement_walks_two_steps(): void
    {
        ['requester' => $requester, 'position' => $position] = $this->oldWorkflow();

        $this->retireFinance();

        $request = $this->submittedRequest($requester, $position->city_id, $position->id);
        $instance = app(RecruitmentWorkflowInstanceService::class)->start($request, $request->versions()->sole());

        $this->assertSame(
            [WorkflowStepKey::ManagerApproval, WorkflowStepKey::GovernorateHrApproval],
            $instance->steps()->with('workflowStep')->get()
                ->sortBy(fn ($step) => $step->workflowStep->step_order)
                ->map(fn ($step) => (int) $step->workflowStep->step_key)
                ->values()
                ->all(),
        );
    }

    private function retireFinance(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    /**
     * A request started on the three-step workflow that ran before the
     * retirement, the way production holds it.
     *
     * @return array{request: RecruitmentRequest, instance: RecruitmentWorkflowInstance, definitionVersion: RecruitmentWorkflowDefinitionVersion, requester: User, manager: User, hr: User, position: \App\Models\Position}
     */
    private function oldWorkflow(): array
    {
        $city = $this->makeCity('HMS', (string) random_int(100, 899));
        $requester = $this->makeUser($city, 'manager');
        $manager = $this->makeUser($city, 'manager');
        $hr = $this->makeUser($city, 'HR-HMS', AccessPermissionCatalog::roleGrantableNames());

        $department = Department::query()->forceCreate(['name' => 'Department '.uniqid(), 'code' => strtoupper(uniqid('D'))]);
        $level = JobLevel::query()->forceCreate(['name_en' => 'Manager', 'name_ar' => 'مدير', 'grade' => 3]);
        $contractType = ContractType::query()->forceCreate(['name_en' => 'Annual', 'name_ar' => 'سنوي']);
        $program = Program::query()->forceCreate([
            'name' => 'Program '.uniqid(), 'code' => strtoupper(uniqid('P')),
            'slug' => 'program-'.uniqid(), 'start_date' => now()->subYear(), 'is_active' => true,
        ]);

        $managerPosition = $this->workflowPosition($manager, $city, $program, $department, $level, $contractType, null, 'manager');
        $position = $this->workflowPosition($requester, $city, $program, $department, $level, $contractType, $managerPosition, 'requester');

        $definitionVersion = $this->threeStepDefinition($requester);
        $request = $this->submittedRequest($requester, $city->id, $position->id);

        Notification::fake();
        $instance = app(RecruitmentWorkflowInstanceService::class)->start($request, $request->versions()->sole());

        return compact('request', 'instance', 'definitionVersion', 'requester', 'manager', 'hr', 'position');
    }

    private function threeStepDefinition(User $creator): RecruitmentWorkflowDefinitionVersion
    {
        $definition = RecruitmentWorkflowDefinition::query()->create([
            'name' => 'Before the retirement '.uniqid(),
            'request_type' => RecruitmentRequestType::FillVacancy,
            'is_active' => true,
            'created_by_user_id' => $creator->id,
        ]);

        $version = $definition->versions()->create([
            'version_no' => 1,
            'rules_json' => ['normal_path' => ['manager', 'finance', 'governorate_hr']],
            'is_active' => true,
            'published_at' => now(),
        ]);

        $normal = ['modes' => [RecruitmentRequestMode::Normal]];

        $version->steps()->createMany([
            ['step_order' => 1, 'step_key' => WorkflowStepKey::ManagerApproval, 'role_key' => 'manager', 'scope_rule' => RecruitmentScopeType::DirectReports, 'required_condition_json' => $normal],
            ['step_order' => 2, 'step_key' => WorkflowStepKey::FinanceApproval, 'role_key' => 'finance-approver', 'scope_rule' => RecruitmentScopeType::Organization, 'required_condition_json' => $normal],
            ['step_order' => 3, 'step_key' => WorkflowStepKey::GovernorateHrApproval, 'role_key' => 'governorate-hr', 'scope_rule' => RecruitmentScopeType::City, 'required_condition_json' => $normal],
        ]);

        return $version;
    }

    private function submittedRequest(User $requester, int $cityId, int $positionId): RecruitmentRequest
    {
        $request = RecruitmentRequest::query()->create([
            'request_number' => 'RR-'.uniqid(),
            'requester_user_id' => $requester->id,
            'request_type' => RecruitmentRequestType::FillVacancy,
            'mode' => RecruitmentRequestMode::Normal,
            'status' => RecruitmentRequestStatus::Submitted,
            'scope_city_id' => $cityId,
            'target_position_id' => $positionId,
            'submitted_at' => now(),
        ]);

        $request->versions()->create([
            'version_no' => 1,
            'snapshot_json' => [],
            'created_by_user_id' => $requester->id,
            'submitted_at' => now(),
        ]);

        return $request->fresh();
    }

    /** The instance step whose definition step sits at this order, read fresh. */
    private function stepAt(RecruitmentWorkflowInstance $instance, int $order): RecruitmentWorkflowInstanceStep
    {
        return $instance->steps()
            ->whereHas('workflowStep', fn ($query) => $query->where('step_order', $order))
            ->with(['workflowStep', 'workflowInstance.requestVersion'])
            ->sole();
    }
}
