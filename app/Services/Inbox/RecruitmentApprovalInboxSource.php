<?php

namespace App\Services\Inbox;

use App\Enums\WorkflowStepKey;
use App\Models\RecruitmentWorkflowInstanceStep;
use App\Models\User;
use App\Services\RecruitmentPendingApprovalQuery;
use App\Services\RecruitmentScopeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class RecruitmentApprovalInboxSource
{
    public function __construct(
        private readonly RecruitmentPendingApprovalQuery $pending,
        private readonly RecruitmentScopeResolver $scopes,
    ) {}

    public function visibleTo(User $user): bool
    {
        return $user->hasActivePermission('recruitment-requests.view')
            && ($user->hasActivePermission('recruitment-requests.approve')
                || $user->hasActivePermission('recruitment-requests.reject')
                || $user->hasActivePermission('recruitment-requests.request-changes'));
    }

    /** @return array{0: Collection<int, array<string, mixed>>, 1: int} */
    public function collect(User $user, int $limit): array
    {
        if (! $this->visibleTo($user)) {
            return [collect(), 0];
        }

        $query = $this->pending->forUser($user)
            ->whereHas('workflowInstance.request', fn (Builder $requests) => $this->scopes->scopeRequests($requests, $user));

        $eligible = $query
            ->withOnly(['workflowStep', 'workflowInstance.request.scopeCity'])
            ->addSelect(['waiting_since' => $this->pending->waitingSince()])
            ->withCasts(['waiting_since' => 'datetime'])
            ->reorder('waiting_since')
            ->orderBy('recruitment_workflow_instance_steps.id')
            ->lazy($limit)
            ->filter(fn (RecruitmentWorkflowInstanceStep $step) => $this->scopes->canActOnStep($user, $step));

        $rows = collect();
        $total = 0;

        foreach ($eligible as $step) {
            $total++;

            if ($rows->count() < $limit) {
                $rows->push($this->row($step));
            }
        }

        return [$rows, $total];
    }

    /** @return array<string, mixed> */
    private function row(RecruitmentWorkflowInstanceStep $step): array
    {
        $request = $step->workflowInstance->request;

        return [
            'key' => "recruitment:{$request->id}:recruitment",
            'source' => 'recruitment',
            'action' => 'recruitment',
            'id' => $request->id,
            'subject' => null,
            'subject_name' => $request->request_number,
            'label' => __('recruitment.navigation_pending_approvals'),
            'item' => WorkflowStepKey::getLocalizedName((int) $step->workflowStep->step_key)['value'],
            'url' => route('recruitment.requests.show', $request),
            'city' => $request->scopeCity?->name,
            'waiting_since' => $step->waiting_since,
            'urgent' => false,
            'version' => null,
            'bulk' => false,
        ];
    }
}
