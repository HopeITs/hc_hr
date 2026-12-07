<?php

namespace App\Services\Recruitment;

use App\Enums\ContractType;
use App\Enums\RecruitmentEventType;
use App\Enums\RecruitmentScopeType;
use App\Enums\WorkflowInstanceStatus;
use App\Enums\WorkflowStepKey;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\RecruitmentWorkflowInstanceStep;
use App\Models\User;
use App\Notifications\RecruitmentApprovalAwaiting;
use App\Services\ManagerAbsence;
use App\Services\NotificationDeliveryLedger;
use App\Services\RecruitmentApproverResolver;
use App\Services\RecruitmentScopeResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An open approval belongs to the seat it was routed to, not to the person who
 * held the seat that day (decided 2026-12-02, the same rule as
 * Access\SeatSuccession for roles and hand-overs).
 *
 * A step stores its approver when the workflow starts, and only that person
 * may decide it. When they leave, move to another position or stop holding
 * the city's HR role, nobody could decide the step any more. Nightly, each
 * open step whose approver no longer holds its scope, or that never had one
 * (the seat was empty when the request was sent), goes to whoever holds the
 * scope now: the one active holder of the manager position, or of the HR role
 * the city (or HR Syria) is reviewed by.
 *
 * The resolver's rules stand: zero or several holders move nothing (HR was
 * already told, and decides), and the requester is never made their own
 * approver.
 */
class ApprovalSuccession
{
    public function __construct(
        private readonly RecruitmentApproverResolver $approvers,
        private readonly RecruitmentScopeResolver $scopes,
    ) {}

    /** @return int how many steps went to a new approver */
    public function handOverOpenSteps(): int
    {
        $moved = 0;

        RecruitmentWorkflowInstanceStep::query()
            ->whereNull('decision')
            ->whereNull('acted_at')
            ->whereHas('workflowInstance', fn ($instance) => $instance->where('status', WorkflowInstanceStatus::Running))
            ->with(['workflowInstance.request', 'workflowStep', 'assignedUser.profile'])
            ->chunkById(200, function ($steps) use (&$moved): void {
                foreach ($steps as $step) {
                    if ($this->handOver($step)) {
                        $moved++;
                    }
                }
            });

        return $moved;
    }

    /**
     * Tell the city's HR about a manager step that waits on managers who are
     * all on leave: HR may decide it in their place
     * (RecruitmentScopeResolver::decidesOnBehalf). Once per step and leave.
     *
     * @return int notices sent
     */
    public function tellHrOfAbsentApprovers(): int
    {
        $sent = 0;
        $absence = app(ManagerAbsence::class);
        $ledger = app(NotificationDeliveryLedger::class);

        RecruitmentWorkflowInstanceStep::query()
            ->whereNull('decision')
            ->whereNull('acted_at')
            ->where('assigned_scope_type', RecruitmentScopeType::DirectReports)
            ->whereNotNull('assigned_scope_id')
            ->whereHas('workflowInstance', fn ($instance) => $instance->where('status', WorkflowInstanceStatus::Running))
            ->with(['workflowInstance.request', 'workflowStep'])
            ->each(function (RecruitmentWorkflowInstanceStep $step) use ($absence, $ledger, &$sent): void {
                $request = $step->workflowInstance?->request;

                if ($request === null || $request->scope_city_id === null
                    || (int) $step->workflowStep?->step_order !== (int) $step->workflowInstance->current_step_order) {
                    return;
                }

                $managers = Employee::query()
                    ->where('is_active', true)
                    ->whereHas('contracts', fn ($contract) => $contract->activeNow()->where('position_id', $step->assigned_scope_id))
                    ->get();

                if (! $absence->allAway($managers)) {
                    return;
                }

                $since = $managers->map(fn (Employee $manager) => $absence->currentLeave($manager)?->start_at)->filter()->min();

                foreach ($this->approvers->holderIdsForScope(RecruitmentScopeType::City, (int) $request->scope_city_id) as $hrId) {
                    if ($hrId === (int) $request->requester_user_id
                        || $ledger->claim('recruitment-on-behalf', $hrId, [(int) $step->id], $since) === []) {
                        continue;
                    }

                    try {
                        User::query()->find($hrId)?->notify(new RecruitmentApprovalAwaiting($request, [
                            'en' => __('recruitment-workflow.on_behalf_of_absent_manager', [], 'en'),
                            'ar' => __('recruitment-workflow.on_behalf_of_absent_manager', [], 'ar'),
                        ]));
                        $sent++;
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });

        return $sent;
    }

    private function handOver(RecruitmentWorkflowInstanceStep $step): bool
    {
        $scopeType = $step->assigned_scope_type;
        $scopeId = $step->assigned_scope_id;
        $request = $step->workflowInstance?->request;

        if ($request === null || ($step->assignedUser !== null && $this->stillHolds($step->assignedUser, $scopeType, $scopeId))) {
            return false;
        }

        $holders = $this->approvers->holderIdsForScope($scopeType, $scopeId);

        if (count($holders) !== 1 || $holders[0] === (int) $request->requester_user_id || $holders[0] === (int) $step->assigned_user_id) {
            return false;
        }

        $to = User::query()->find($holders[0]);
        $from = $step->assigned_user_id === null ? null : (int) $step->assigned_user_id;

        DB::transaction(function () use ($step, $request, $to, $from, $scopeType, $scopeId): void {
            $step->forceFill([
                'assigned_user_id' => $to->id,
                'assigned_role' => $scopeType === RecruitmentScopeType::City && $scopeId !== null
                    ? $this->scopes->governorateHrRole($scopeId)
                    : $step->assigned_role,
            ])->save();

            $request->events()->create([
                'request_version_id' => $step->workflowInstance->request_version_id,
                'event_type' => RecruitmentEventType::StepReassigned,
                'workflow_instance_id' => $step->workflow_instance_id,
                'workflow_step_id' => $step->workflow_step_id,
                'actor_role' => 'system',
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'meta' => ['from_user_id' => $from, 'to_user_id' => $to->id],
            ]);
        });

        if ((int) $step->workflowStep?->step_order === (int) $step->workflowInstance->current_step_order) {
            try {
                $to->notify(new RecruitmentApprovalAwaiting($request, $this->stepNames((int) $step->workflowStep?->step_key)));
            } catch (Throwable $exception) {
                Log::warning('A recruitment notification could not be sent.', [
                    'request_id' => $request->getKey(),
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        return true;
    }

    /**
     * Does the assigned approver still hold the seat the step was routed to?
     * Asked of the seat itself, not of the role they happen to be switched
     * into, so an HR officer working as an employee today keeps their steps.
     */
    private function stillHolds(User $user, ?int $scopeType, ?int $scopeId): bool
    {
        if (! $user->profile?->is_active) {
            return false;
        }

        return match ($scopeType) {
            RecruitmentScopeType::DirectReports => $scopeId !== null && Contract::query()
                ->activeNow()
                ->where('type', '!=', ContractType::Draft)
                ->where('employee_id', $user->employee_id)
                ->where('position_id', $scopeId)
                ->exists(),
            RecruitmentScopeType::City => $scopeId !== null && $user->hasRole($this->scopes->governorateHrRole($scopeId)),
            RecruitmentScopeType::Organization => $user->hasRole('HR-SYR'),
            // A scope this does not know is left to HR, never guessed at.
            default => true,
        };
    }

    /**
     * The step's name in both languages: these notices are sent at night,
     * outside any request, where the app's default language would otherwise
     * be written into both.
     *
     * @return array{en: ?string, ar: ?string}
     */
    private function stepNames(int $stepKey): array
    {
        $current = app()->getLocale();

        try {
            return collect(['en', 'ar'])->mapWithKeys(function (string $locale) use ($stepKey): array {
                app()->setLocale($locale);

                return [$locale => WorkflowStepKey::getLocalizedName($stepKey)['value'] ?? null];
            })->all();
        } finally {
            app()->setLocale($current);
        }
    }
}
