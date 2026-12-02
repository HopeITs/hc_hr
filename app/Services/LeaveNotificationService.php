<?php

namespace App\Services;

use App\Enums\LeaveRequestStatus;
use App\Models\City;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\ActionLeaveRequest;
use App\Notifications\ExceptionalLeaveAwaitsHr;
use App\Notifications\HRSawLeaveRequest;
use App\Notifications\LeaveAlternativeChanged;
use App\Notifications\LeaveRequestCancelled;
use App\Notifications\LeaveRequestObjected;
use App\Notifications\NamedAsLeaveCover;
use App\Notifications\NewLeaveRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

class LeaveNotificationService
{
    public function sendNewRequest(LeaveRequest $leaveRequest, ?User $actor = null): void
    {
        $audience = $this->newRequestAudience($leaveRequest, $actor);

        $recipients = $audience['managers']
            ->merge($audience['hr'])
            ->pipe(fn (Collection $users) => $this->eligibleUniqueUsers($users));

        Notification::send($recipients, new NewLeaveRequest($this->loadContext($leaveRequest)));
    }

    /**
     * Who is told about a new request, split by group. sendNewRequest() sends
     * to exactly these accounts, and LeaveRequestNextStep reads the same lists,
     * so the "who acts next" text on screen can never drift from the people
     * actually notified.
     *
     * @return array{managers: Collection<int, User>, hr: Collection<int, User>}
     */
    public function newRequestAudience(LeaveRequest $leaveRequest, ?User $actor = null): array
    {
        $leaveRequest = $this->loadContext($leaveRequest);

        return [
            'managers' => $this->eligibleUniqueUsers($this->managerRecipients($leaveRequest), [$actor?->id]),
            'hr' => $this->eligibleUniqueUsers($this->hrRecipients($leaveRequest), [$actor?->id]),
        ];
    }

    public function sendDecision(LeaveRequest $leaveRequest, ?User $actor = null): void
    {
        $leaveRequest = $this->loadContext($leaveRequest);

        // T1: the manager approved an exceptional December leave. Not a decision
        // yet: HR is asked to decide, and the employee told where it stands.
        if ($leaveRequest->awaitsHrApproval()) {
            $employeeRecipients = $this->eligibleUniqueUsers(
                collect([$leaveRequest->leaveBalance->contract->employee->account]),
                [$actor?->id],
            );
            Notification::send($employeeRecipients, new ExceptionalLeaveAwaitsHr($leaveRequest, 'employee'));
            Notification::send(
                $this->eligibleUniqueUsers($this->hrRecipients($leaveRequest), [$actor?->id, ...$employeeRecipients->pluck('id')->all()]),
                new ExceptionalLeaveAwaitsHr($leaveRequest, 'hr'),
            );

            return;
        }
        $employee = $leaveRequest->leaveBalance->contract->employee->account;
        $excludedIds = [$actor?->id];

        $employeeRecipients = $this->eligibleUniqueUsers(
            collect([$employee]),
            $excludedIds,
        );

        Notification::send(
            $employeeRecipients,
            new ActionLeaveRequest($leaveRequest),
        );

        $hrRecipients = $this->eligibleUniqueUsers(
            $this->hrRecipients($leaveRequest),
            [...$excludedIds, ...$employeeRecipients->pluck('id')->all()],
        );

        Notification::send(
            $hrRecipients,
            new ActionLeaveRequest($leaveRequest, 'hr'),
        );

        $this->sendCoverNamed($leaveRequest, $actor);
    }

    /**
     * The alternative of an accepted leave is told they cover (decided
     * 2026-12-02). Once per leave and person, whichever path names them.
     */
    public function sendCoverNamed(LeaveRequest $leaveRequest, ?User $actor = null): void
    {
        $leaveRequest = $this->loadContext($leaveRequest)->loadMissing('alternativeEmployee.account');
        $cover = $leaveRequest->alternativeEmployee;

        if ((int) $leaveRequest->status !== LeaveRequestStatus::Accepted || ! $cover?->is_active || $cover->account === null) {
            return;
        }

        $recipients = $this->eligibleUniqueUsers(collect([$cover->account]), [$actor?->id]);
        $ledger = app(NotificationDeliveryLedger::class);

        foreach ($recipients as $user) {
            if ($ledger->claim('leave-cover-named', (int) $user->id, [(int) $leaveRequest->id], $leaveRequest->start_at) === []) {
                continue;
            }

            $user->notify(new NamedAsLeaveCover($leaveRequest));
        }
    }

    public function sendHrReview(LeaveRequest $leaveRequest, ?User $actor = null): void
    {
        $leaveRequest = $this->loadContext($leaveRequest);
        $employee = $leaveRequest->leaveBalance->contract->employee->account;
        $excludedIds = [$actor?->id];

        $employeeRecipients = $this->eligibleUniqueUsers(
            collect([$employee]),
            $excludedIds,
        );

        Notification::send(
            $employeeRecipients,
            new HRSawLeaveRequest($leaveRequest, 'employee'),
        );

        $managerRecipients = $this->eligibleUniqueUsers(
            $this->managerRecipients($leaveRequest),
            [...$excludedIds, ...$employeeRecipients->pluck('id')->all()],
        );

        Notification::send(
            $managerRecipients,
            new HRSawLeaveRequest($leaveRequest, 'manager'),
        );
    }

    /**
     * HR objected (C3 G3): the direct manager is asked to decide again and the
     * requester is told why the request is pending once more.
     */
    public function sendObjection(LeaveRequest $leaveRequest, ?User $actor, string $note): void
    {
        $leaveRequest = $this->loadContext($leaveRequest);
        $excludedIds = [$actor?->id];

        $managerRecipients = $this->eligibleUniqueUsers($this->managerRecipients($leaveRequest), $excludedIds);
        Notification::send($managerRecipients, new LeaveRequestObjected($leaveRequest, $note, 'manager'));

        $employeeRecipients = $this->eligibleUniqueUsers(
            collect([$leaveRequest->leaveBalance->contract->employee->account]),
            [...$excludedIds, ...$managerRecipients->pluck('id')->all()],
        );
        Notification::send($employeeRecipients, new LeaveRequestObjected($leaveRequest, $note, 'employee'));
    }

    /**
     * An accepted leave was cancelled before it started (HR-027). The direct
     * manager is always told. The requester is told unless they cancelled it
     * themselves. The city's HR is told when the employee cancelled; when one
     * of that HR team cancelled it, the team was the source and is left out.
     */
    public function sendCancellation(LeaveRequest $leaveRequest, ?User $actor = null): void
    {
        $leaveRequest = $this->loadContext($leaveRequest);
        $excludedIds = [$actor?->id];

        $employeeRecipients = $this->eligibleUniqueUsers(
            collect([$leaveRequest->leaveBalance->contract->employee->account]),
            $excludedIds,
        );
        Notification::send($employeeRecipients, new LeaveRequestCancelled($leaveRequest, 'employee'));

        $managerRecipients = $this->eligibleUniqueUsers(
            $this->managerRecipients($leaveRequest),
            [...$excludedIds, ...$employeeRecipients->pluck('id')->all()],
        );
        Notification::send($managerRecipients, new LeaveRequestCancelled($leaveRequest, 'manager'));

        $hr = $this->hrRecipients($leaveRequest);

        if ($actor !== null && $hr->contains('id', $actor->id)) {
            return;
        }

        $hrRecipients = $this->eligibleUniqueUsers(
            $hr,
            [...$excludedIds, ...$employeeRecipients->pluck('id')->all(), ...$managerRecipients->pluck('id')->all()],
        );
        Notification::send($hrRecipients, new LeaveRequestCancelled($leaveRequest, 'hr'));
    }

    /**
     * The decider named another alternative (meeting 19/11): the requester is
     * told who was replaced and by whom. Nothing when nothing changed.
     */
    public function sendAlternativeChanged(LeaveRequest $leaveRequest, ?int $fromId, ?int $toId, ?User $actor = null): void
    {
        if ($fromId === $toId) {
            return;
        }

        $leaveRequest = $this->loadContext($leaveRequest);
        $names = Employee::query()->whereKey(array_filter([$fromId, $toId]))->get()->keyBy('id');

        $recipients = $this->eligibleUniqueUsers(
            collect([$leaveRequest->leaveBalance->contract->employee->account]),
            [$actor?->id],
        );

        Notification::send($recipients, new LeaveAlternativeChanged(
            $leaveRequest,
            $fromId !== null ? $names->get($fromId) : null,
            $toId !== null ? $names->get($toId) : null,
        ));
        $this->sendCoverNamed($leaveRequest->unsetRelation('alternativeEmployee'), $actor);
    }

    private function loadContext(LeaveRequest $leaveRequest): LeaveRequest
    {
        return $leaveRequest->loadMissing([
            'leaveBalance.leaveType',
            'leaveBalance.contract.employee.account',
            'leaveBalance.contract.employee.city',
            'leaveBalance.contract.position.directManager.activeContracts.employee.account',
        ]);
    }

    /**
     * Every active employee holding either manager position is a recipient.
     * A manager position may legitimately have multiple active contracts.
     *
     * @return Collection<int, User>
     */
    private function managerRecipients(LeaveRequest $leaveRequest): Collection
    {
        $position = $leaveRequest->leaveBalance->contract->position;

        // The direct manager only: the technical manager no longer exists (C3 G2).
        return collect([$position->directManager])
            ->filter()
            ->flatMap(fn ($managerPosition) => $managerPosition->activeContracts)
            ->map(fn ($contract) => $contract->employee)
            ->filter(fn ($employee) => $employee?->is_active && $employee->account)
            ->map(fn ($employee) => $employee->account)
            ->values();
    }

    /**
     * Notify every active HR account in the employee's city, not an arbitrary
     * first match. Role activity controls the current UI context, not whether an
     * assigned HR account should receive an actionable notification.
     *
     * @return Collection<int, User>
     */
    private function hrRecipients(LeaveRequest $leaveRequest): Collection
    {
        $citySlug = $leaveRequest->leaveBalance->contract->employee->city?->slug;

        if (! $citySlug) {
            return collect();
        }

        return User::query()
            ->whereHas('roles', fn ($query) => $query->whereIn('name', City::hrRolesForSlug($citySlug)))
            ->whereHas('profile', fn ($query) => $query->where('is_active', true))
            ->get();
    }

    /**
     * @param  Collection<int, User|null>  $users
     * @param  array<int, int|null>  $excludedIds
     * @return Collection<int, User>
     */
    private function eligibleUniqueUsers(Collection $users, array $excludedIds = []): Collection
    {
        $excludedIds = array_filter($excludedIds, fn ($id) => $id !== null);

        return $users
            ->filter(fn ($user) => $user instanceof User)
            ->reject(fn (User $user) => in_array($user->id, $excludedIds, true))
            ->unique('id')
            ->values();
    }
}
