<?php

namespace App\Services;

use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\LeaveRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who is away now, and who covers for them (decided 2026-12-02).
 *
 * A manager on an accepted leave keeps every decision that is theirs; nothing
 * is handed to the alternative they named. The alternative is *told* what
 * waits on the manager (CopyToLeaveCover), and when every holder of the
 * manager position is away, HR of the city decides in their place, recorded
 * as on behalf of them: the rule leave requests have always followed
 * (LeaveDecisionAuthority::ON_BEHALF), now shared by every path that waits on
 * a direct manager.
 *
 * "Away" is an accepted leave covering now: a day leave its whole days, an
 * hourly one its hours.
 */
class ManagerAbsence
{
    /** The accepted leave $employee is on right now, if any. */
    public function currentLeave(Employee $employee): ?LeaveRequest
    {
        return $this->coveringNow($employee)->with('alternativeEmployee.account')->orderByDesc('id')->first();
    }

    public function isAway(Employee $employee): bool
    {
        return $this->coveringNow($employee)->exists();
    }

    /**
     * Is every one of these managers away? False for nobody at all: an empty
     * seat is a different case (HR decides because there is no manager, not
     * on anyone's behalf).
     *
     * @param  Collection<int, Employee>  $managers
     */
    public function allAway(Collection $managers): bool
    {
        return $managers->isNotEmpty() && $managers->every(fn (Employee $manager) => $this->isAway($manager));
    }

    /** The active colleague named to cover $employee's current leave, if any. */
    public function coverFor(Employee $employee): ?Employee
    {
        $cover = $this->currentLeave($employee)?->alternativeEmployee;

        return $cover?->is_active && $cover->id !== $employee->id ? $cover : null;
    }

    /**
     * The leaves of others this request's employee is the named alternative
     * for, on dates that meet this request's: they would be away while
     * covering. Never a reason to refuse (decided 2026-12-02): the decider is
     * warned, and decides.
     *
     * Accepted leaves, and pending ones of the requester's own team (the same
     * direct-manager position): a pending request elsewhere is not the
     * decider's to see.
     *
     * @return list<array{employee_id: int, name: string, status: string, from: string, to: string}>
     */
    public function coverDuties(LeaveRequest $leave): array
    {
        $leave->loadMissing('leaveBalance.contract.position');
        $contract = $leave->leaveBalance?->contract;

        if ($contract === null || $leave->start_at === null || $leave->end_at === null) {
            return [];
        }

        $team = $contract->position?->direct_manager_id;

        return LeaveRequest::query()
            ->where('alternative_employee_id', $contract->employee_id)
            ->whereKeyNot($leave->getKey())
            ->whereIn('status', [LeaveRequestStatus::Accepted, LeaveRequestStatus::Pending])
            ->whereDate('start_at', '<=', $leave->end_at->toDateString())
            ->whereDate('end_at', '>=', $leave->start_at->toDateString())
            ->with('leaveBalance.contract.employee', 'leaveBalance.contract.position')
            ->orderBy('start_at')
            ->get()
            ->filter(fn (LeaveRequest $other) => (int) $other->status === LeaveRequestStatus::Accepted
                || ($team !== null && (int) $other->leaveBalance?->contract?->position?->direct_manager_id === (int) $team))
            ->map(fn (LeaveRequest $other) => [
                'employee_id' => (int) $other->leaveBalance?->contract?->employee_id,
                'name' => (string) $other->leaveBalance?->contract?->employee?->name,
                'status' => (int) $other->status === LeaveRequestStatus::Accepted ? 'accepted' : 'pending',
                'from' => $other->start_at->toDateString(),
                'to' => $other->end_at->toDateString(),
            ])
            ->values()
            ->all();
    }

    /** @return Builder<LeaveRequest> */
    private function coveringNow(Employee $employee): Builder
    {
        $now = now();

        return LeaveRequest::query()
            ->where('status', LeaveRequestStatus::Accepted)
            ->whereHas('leaveBalance.contract', fn (Builder $contract) => $contract->where('employee_id', $employee->id))
            ->where(fn (Builder $covers) => $covers
                ->where(fn (Builder $hour) => $hour->where('type', 'hour')->where('start_at', '<=', $now)->where('end_at', '>=', $now))
                ->orWhere(fn (Builder $day) => $day->where('type', '!=', 'hour')
                    ->whereDate('start_at', '<=', $now->toDateString())
                    ->whereDate('end_at', '>=', $now->toDateString())));
    }
}
