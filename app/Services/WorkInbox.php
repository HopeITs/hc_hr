<?php

namespace App\Services;

use App\Enums\LeaveRequestStatus;
use App\Models\Checklist;
use App\Models\LeaveRequest;
use App\Models\ProbationReview;
use App\Models\ProfileChangeRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\Inbox\JourneyInbox;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The work inbox (C3; approval-source-contract.md §3): everything waiting on
 * the signed-in user, from the sources that exist (§2.1):
 *
 *   leave:{id}:decide       S1  pending request the user may decide (LeaveDecisionAuthority)
 *   leave:{id}:review       S2  decided, not yet seen by HR (LeaveRequestPolicy::review)
 *   checklist:{id}:deliver  S3  item the user is to hand over
 *   checklist:{id}:receive  S4  item the user is to take back
 *   checklist:{id}:finalize S5  returned item HR is to close
 *   profile:{id}:approve    D1  a change an employee proposed to their own profile (profile-contract.md §5.1)
 *   {journey}:{id}:journey  J*  an employee-journey step waiting on HR (JourneyInbox; DEC-09 increment 2):
 *                               onboarding today, renewal and exit as they land. Listed only: the
 *                               row opens the employee edit page, where the journey acts.
 *
 * The inbox lists and launches; each domain decides. Every row comes from
 * the source's own scoped query and, where a policy owns the decision, is
 * kept only if that policy allows the action now. The badge counts the same
 * rows, never an unscoped query. Rows carry no leave reason, pay or
 * national id (§3.2).
 */
final class WorkInbox
{
    /**
     * At most this many rows per source are listed (c3-implementation.md §6).
     * The counts are not capped: each source counts every row it would list
     * (G-C-7), and the page says when it shows fewer.
     */
    public const PER_SOURCE = 100;

    /** A decision waiting this many days for "Seen by HR" is flagged as overdue (T3). */
    public const REVIEW_STALE_DAYS = 14;

    /** Thresholds offered for "mark all seen older than" (T3). */
    public const REVIEW_BULK_THRESHOLDS = [30, 60, 90];

    /** @return Collection<int, array<string, mixed>> */
    public function rows(User $user): Collection
    {
        return $this->snapshot($user)['rows'];
    }

    public function count(User $user): int
    {
        return $this->snapshot($user)['counts']['all'];
    }

    /**
     * snapshot() read once per HTTP request, for the places that only show it:
     * the sidebar badge, the bottom bar, the dashboard header and its inbox
     * shortcut all draw on one dashboard load (they were four passes, ~25
     * queries each for city HR). Kept on the request, so the next request
     * reads afresh. The inbox page itself decides and re-reads within one
     * request, so it keeps calling snapshot().
     *
     * @return array{rows: Collection<int, array<string, mixed>>, counts: array{all: int, decide: int, review: int, checklist: int, profile: int, journey: int, recruitment: int}}
     */
    public function shared(User $user): array
    {
        $attributes = request()->attributes;
        $key = 'work-inbox:'.$user->getKey().':'.$user->myRole();

        if (! $attributes->has($key)) {
            $attributes->set($key, $this->snapshot($user));
        }

        return $attributes->get($key);
    }

    /**
     * The listed rows and the exact counts, from one pass over the sources.
     *
     * @return array{rows: Collection<int, array<string, mixed>>, counts: array{all: int, decide: int, review: int, checklist: int, profile: int, journey: int, recruitment: int}}
     */
    public function snapshot(User $user): array
    {
        // One authority for the pass, so the managers of a position, whether
        // each is on leave and the user's scope are read once, not per request.
        $authority = LeaveDecisionAuthority::forOnePass();

        [$decide, $decideTotal] = $this->leaveDecisions($user, $authority);
        [$review, $reviewTotal] = $this->leaveReviews($user, $authority);
        [$checklist, $checklistTotal] = $this->checklistConfirmations($user);
        [$finalize, $finalizeTotal] = $this->checklistFinalizations($user);
        [$profile, $profileTotal] = $this->profileChanges($user);
        [$journey, $journeyTotal] = app(JourneyInbox::class)->collect($user, self::PER_SOURCE);
        [$evaluations, $evaluationTotal] = app(Inbox\RecruitmentEvaluationInboxSource::class)->collect($user, self::PER_SOURCE);
        $journey = $journey->merge($evaluations);
        $journeyTotal += $evaluationTotal;
        // A trial's last-third review waits on the direct manager, not on HR: listed with the journeys.
        [$probation, $probationTotal] = $this->probationRequests($user);
        $journey = $journey->merge($probation);
        $journeyTotal += $probationTotal;
        // Track 7: onboarding work that waits on the direct manager (their session) or on a deliverer (electronics, the Mug).
        [$owned, $ownedTotal] = app(Inbox\OnboardingOwnerInbox::class)->collect($user, self::PER_SOURCE);
        $journey = $journey->merge($owned);
        $journeyTotal += $ownedTotal;
        [$recruitment, $recruitmentTotal] = app(Inbox\RecruitmentApprovalInboxSource::class)->collect($user, self::PER_SOURCE);

        return [
            'rows' => collect()
                ->merge($decide)
                ->merge($review)
                ->merge($checklist)
                ->merge($finalize)
                ->merge($profile)
                ->merge($journey)
                ->merge($recruitment)
                // Exceptional December leave first (T1), then the longest waiting.
                ->sortBy([
                    fn (array $a, array $b) => ($b['exceptional'] ?? false) <=> ($a['exceptional'] ?? false),
                    fn (array $a, array $b) => $a['waiting_since'] <=> $b['waiting_since'],
                ])
                ->values(),
            'counts' => [
                'all' => $decideTotal + $reviewTotal + $checklistTotal + $finalizeTotal + $profileTotal + $journeyTotal + $recruitmentTotal,
                'decide' => $decideTotal,
                'review' => $reviewTotal,
                'checklist' => $checklistTotal + $finalizeTotal,
                'profile' => $profileTotal,
                'journey' => $journeyTotal,
                'recruitment' => $recruitmentTotal,
            ],
        ];
    }

    /**
     * What waits on the user's other roles (T11): HR Syria signs in as manager
     * (login_role_order) and meets an empty inbox while its HR work waits.
     * Each role is counted on an in-memory copy of the user with that role
     * flagged active, through the same snapshot, so the number is the one the
     * inbox would show after a switch. Nothing is written; the session keeps
     * its role.
     *
     * @return list<array{id: int, name: string, count: int}>
     */
    public function waitingUnderOtherRoles(User $user): array
    {
        $active = $user->activeRole();
        $roles = $user->roles;

        if ($roles->count() < 2) {
            return [];
        }

        return $roles
            ->reject(fn (Role $role) => $role->is($active))
            ->map(fn (Role $role) => [
                'id' => (int) $role->getKey(),
                'name' => (string) $role->name,
                'count' => $this->snapshot($this->asRole($user, $role))['counts']['all'],
            ])
            ->filter(fn (array $role) => $role['count'] > 0)
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    /** Whether the user's active role has any inbox source at all (the menu item shows then). */
    public function hasSources(User $user): bool
    {
        return collect(['leaves.decide', 'leaves.review', 'checklists.receive'])
            ->contains(fn (string $permission) => $user->hasActivePermission($permission))
            || app(Inbox\RecruitmentEvaluationInboxSource::class)->visibleTo($user)
            || $user->canHandOutItems()
            || ($this->isHr($user) && $user->hasActivePermission('employees.update'))
            || app(JourneyInbox::class)->hasSources($user)
            || app(Inbox\RecruitmentApprovalInboxSource::class)->visibleTo($user)
            // A direct manager decides whatever their role (DEC-05 revision 2).
            || app(LeaveDecisionAuthority::class)->holdsManagerPosition($user);
    }

    /** What the decider saw: changes when the requester edits the request or someone decides it (§4.1 `changed`). */
    public function leaveVersion(LeaveRequest $leave): string
    {
        return $leave->status.':'.$leave->updated_at?->format('Y-m-d H:i:s.u');
    }

    /**
     * S2 as a query: decided leave this user is to mark as seen, exceptional
     * December leave first (T1), then the longest waiting since the decision,
     * so the per-source cap never hides the oldest (T3). Null when the active
     * role has no review source. The policy still re-checks each row.
     */
    public function reviewQuery(User $user): ?Builder
    {
        if (! $this->isHr($user) || ! $user->hasActivePermission('leaves.review')) {
            return null;
        }

        // The query is the review policy (HR role, permission, scope, decided,
        // not yet seen), so its count is exact; the policy re-checks what is listed.
        return $this->leaveQuery($user)
            ->reorder()
            ->orderByDesc('leave_requests.is_exceptional')
            ->orderByRaw(self::decidedAtSql())
            ->orderBy('leave_requests.id')
            ->where('status', '!=', LeaveRequestStatus::Pending)
            ->where('hr_approved', false)
            // Not the reviewer's own decision (N-07), as the policy says.
            ->when($user->employee_id !== null, fn (Builder $q) => $q->where(fn (Builder $by) => $by
                ->whereNull('approved_by')
                ->orWhere('approved_by', '!=', $user->employee_id)))
            // Nor their own request.
            ->when($user->employee_id !== null, fn (Builder $q) => $q->whereDoesntHave(
                'leaveBalance.contract',
                fn (Builder $contract) => $contract->where('employee_id', $user->employee_id),
            ));
    }

    /** Reviews waiting longer than $days since the decision (T3 "mark all seen"). */
    public function reviewsOlderThan(User $user, int $days): ?Builder
    {
        return $this->reviewQuery($user)
            ?->whereRaw(self::decidedAtSql().' < ?', [now()->subDays($days)]);
    }

    /**
     * When a review's decision was made, as SQL: wrapped by the grammar so
     * the table prefix applies (hr_db's tables are `hchr_`; a raw
     * `leave_requests.` name failed there while SQLite tests passed).
     */
    public static function decidedAtSql(): string
    {
        $grammar = DB::connection()->getQueryGrammar();

        return 'COALESCE('.$grammar->wrap('leave_requests.approved_at').', '.$grammar->wrap('leave_requests.updated_at').')';
    }

    /** A copy of $user operating under $role, in memory only. */
    private function asRole(User $user, Role $role): User
    {
        $copy = clone $user;
        $copy->setRelation('roles', $user->roles->map(function (Role $held) use ($role) {
            $held = clone $held;
            $pivot = clone $held->pivot;
            $pivot->is_active = (int) $held->is($role);

            return $held->setRelation('pivot', $pivot);
        }));

        return $copy;
    }

    /** @return array{0: Collection<int, array<string, mixed>>, 1: int} */
    private function leaveDecisions(User $user, LeaveDecisionAuthority $authority): array
    {
        // No permission check here: the direct manager decides whatever their
        // role (DEC-05 revision 2); the decide policy below is the gate. It
        // cannot be put in SQL, so it runs on every pending request before the
        // cap, never after it (G-C-7): a decidable request is never pushed out
        // by ones the user may only see.
        $rows = collect();
        $total = 0;

        $this->leaveQuery($user)
            ->where('status', LeaveRequestStatus::Pending)
            ->lazy(self::PER_SOURCE)
            ->each(function (LeaveRequest $leave) use ($user, $rows, &$total, $authority): void {
                if (! Gate::forUser($user)->allows('decide', [$leave, $authority])) {
                    return;
                }

                $total++;

                if ($rows->count() < self::PER_SOURCE) {
                    $rows->push($this->leaveRow($leave, 'decide'));
                }
            });

        return [$rows, $total];
    }

    /** @return array{0: Collection<int, array<string, mixed>>, 1: int} */
    private function leaveReviews(User $user, LeaveDecisionAuthority $authority): array
    {
        $query = $this->reviewQuery($user);

        if (! $query) {
            return [collect(), 0];
        }

        $listed = (clone $query)->limit(self::PER_SOURCE)->get();
        $authority->primeScope($user, $listed->modelKeys());

        return [
            $listed
                ->filter(fn (LeaveRequest $leave) => Gate::forUser($user)->allows('review', [$leave, $authority]))
                ->map(fn (LeaveRequest $leave) => $this->leaveRow($leave, 'review')),
            $query->count(),
        ];
    }

    /** @return array{0: Collection<int, array<string, mixed>>, 1: int} */
    private function checklistConfirmations(User $user): array
    {
        if (! $user->employee_id) {
            return [collect(), 0];
        }

        $rows = collect();
        $total = 0;

        // The same permissions that open the pending-deliveries and pending-returns pages.
        if ($user->canHandOutItems()) {
            $query = $this->checklistQuery()
                ->where('delivered_id', $user->employee_id)
                ->where('delivered_status', 'pending');

            $rows = $rows->merge((clone $query)->limit(self::PER_SOURCE)->get()
                ->map(fn (Checklist $item) => $this->checklistRow($item, 'deliver', $item->created_at)));
            $total += $query->count();
        }

        if ($user->hasActivePermission('checklists.receive')) {
            $query = $this->checklistQuery()
                ->where('receiver_id', $user->employee_id)
                ->where('returned_status', 'pending');

            $rows = $rows->merge((clone $query)->limit(self::PER_SOURCE)->get()
                ->map(fn (Checklist $item) => $this->checklistRow($item, 'receive', $item->returned_at ?? $item->updated_at)));
            $total += $query->count();
        }

        return [$rows, $total];
    }

    /** @return array{0: Collection<int, array<string, mixed>>, 1: int} */
    private function checklistFinalizations(User $user): array
    {
        if (! $this->isHr($user) || ! $user->hasActivePermission('employees.update')) {
            return [collect(), 0];
        }

        $cityIds = $user->activeCityIds();

        // The city filter is EmployeePolicy::update's scope, so the count is
        // exact; the policy re-checks what is listed.
        $query = $this->checklistQuery()
            ->where('returned_status', 'received')
            ->whereHas('employee', fn (Builder $employee) => $employee
                ->when($cityIds !== null, fn (Builder $q) => $q->whereIn('city_id', $cityIds)));

        return [
            (clone $query)->limit(self::PER_SOURCE)->get()
                ->filter(fn (Checklist $item) => $item->employee && Gate::forUser($user)->allows('update', $item->employee))
                ->map(fn (Checklist $item) => $this->checklistRow($item, 'finalize', $item->returned_at ?? $item->updated_at)),
            $query->count(),
        ];
    }

    /**
     * D1: HR of the employee's city approves what an employee proposed to
     * their own profile; the same rule as editing the record.
     *
     * @return array{0: Collection<int, array<string, mixed>>, 1: int}
     */
    private function profileChanges(User $user): array
    {
        if (! $this->isHr($user) || ! $user->hasActivePermission('employees.update')) {
            return [collect(), 0];
        }

        $cityIds = $user->activeCityIds();

        // The city filter is EmployeePolicy::update's scope, so the count is
        // exact; the policy re-checks what is listed.
        $query = ProfileChangeRequest::query()->pending()
            ->whereHas('employee', fn (Builder $employee) => $employee->where('is_active', true)
                ->when($cityIds !== null, fn (Builder $q) => $q->whereIn('city_id', $cityIds)));

        return [(clone $query)
            ->with(['employee.city', 'media'])
            ->orderBy('created_at')
            ->limit(self::PER_SOURCE)
            ->get()
            ->filter(fn (ProfileChangeRequest $change) => Gate::forUser($user)->allows('update', $change->employee))
            ->map(fn (ProfileChangeRequest $change) => [
                'key' => "profile:{$change->id}:approve",
                'source' => 'profile',
                'action' => 'approve',
                'id' => $change->id,
                'subject' => $change->employee,
                'item' => __('employees.profile.change.sections.'.$change->section),
                'section' => $change->section,
                'proposed' => $change->proposed,
                'file_url' => ($media = $change->getFirstMedia('file') ?? $change->getFirstMedia('photo'))
                    ? route('employee-files.download', $media)
                    : null,
                'city' => $change->employee?->city?->name,
                'waiting_since' => $change->created_at,
                'urgent' => false,
                'version' => null,
                'bulk' => false,
            ]),
            $query->count(),
        ];
    }

    private function leaveQuery(User $user): Builder
    {
        return LeaveRequest::query()
            ->manageableBy($user)
            // Former staff and drafts never appear (approval-source-contract.md §5);
            // the decide policy refuses them too (G-C-11).
            ->whereHas('leaveBalance.contract.employee', fn (Builder $employee) => $employee->where('is_active', true))
            ->with(['leaveBalance.leaveType', 'leaveBalance.contract.employee.city', 'leaveBalance.contract.position.center'])
            // An exceptional December leave goes first, so the cap never pushes it out (T1).
            ->orderByDesc('is_exceptional')
            ->orderBy('created_at');
    }

    private function checklistQuery(): Builder
    {
        // Former staff included (decided 2026-10-27, G-C-6): taking equipment
        // back from a leaver is the main case for S4, and the Take back / Hand
        // out counters count these items too. The row says the person left.
        return Checklist::query()
            ->whereHas('employee')
            ->with(['employee.city', 'item'])
            ->orderBy('created_at');
    }

    /**
     * Trial reviews the user must answer as the direct manager of the trial's
     * position (ProbationReviews::pendingFor; HR standing in is notified, not
     * listed). The row opens the review page, which re-authorizes.
     *
     * @return array{0: Collection<int, array<string, mixed>>, 1: int}
     */
    private function probationRequests(User $user): array
    {
        if ($user->employee_id === null) {
            return [collect(), 0];
        }

        $query = app(ProbationReviews::class)->pendingFor($user);

        $rows = (clone $query)
            ->with(['employee.city', 'contract'])
            ->orderBy('started_at')
            ->limit(self::PER_SOURCE)
            ->get()
            ->filter(fn (ProbationReview $review) => $review->employee !== null
                && Gate::forUser($user)->allows('decide', $review))
            ->map(fn (ProbationReview $review) => [
                'key' => "probation:{$review->id}:journey",
                'source' => 'probation',
                'action' => 'journey',
                'id' => $review->id,
                'subject' => $review->employee,
                'former' => false,
                'label' => __('journey_inbox.probation.title'),
                'item' => __('journey_inbox.probation.step.request'),
                'steps' => [[
                    'key' => 'request',
                    'state' => 'manager',
                    'label' => __('journey_inbox.probation.step.request'),
                ]],
                'due' => $review->contract?->end_date,
                'late' => false,
                'url' => route('probation.show', $review),
                'open_label' => __('journey_inbox.probation.open'),
                'city' => $review->employee->city?->name,
                'waiting_since' => $review->started_at,
                'urgent' => false,
                'version' => null,
                'bulk' => false,
            ])
            ->values();

        return [$rows, $query->count()];
    }

    /** @return array<string, mixed> */
    private function leaveRow(LeaveRequest $leave, string $action): array
    {
        $employee = $leave->leaveBalance->contract->employee;

        return [
            'key' => "leave:{$leave->id}:{$action}",
            'source' => 'leave',
            'action' => $action,
            'id' => $leave->id,
            'subject' => $employee,
            'former' => false,
            'leave_type' => $leave->leaveBalance->leaveType?->name,
            'type' => $leave->type,
            'start_at' => $leave->start_at,
            'end_at' => $leave->end_at,
            'duration' => $leave->duration,
            'status' => (int) $leave->status,
            'city' => $employee->city?->name,
            'waiting_since' => $action === 'review' ? ($leave->approved_at ?? $leave->updated_at) : $leave->created_at,
            // Leave starting within two days, or already started, and still waiting.
            'urgent' => $action === 'decide' && $leave->start_at !== null && $leave->start_at->lte(now()->addDays(2)->endOfDay()),
            // A decision left without "Seen by HR" for two weeks or more (T3).
            'stale' => $action === 'review' && ($leave->approved_at ?? $leave->updated_at)?->lte(now()->subDays(self::REVIEW_STALE_DAYS)) === true,
            // Marked exceptional December leave (T1): tagged on the card and listed first.
            'exceptional' => (bool) $leave->is_exceptional,
            'version' => $this->leaveVersion($leave),
            'bulk' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function checklistRow(Checklist $item, string $action, $since): array
    {
        return [
            'key' => "checklist:{$item->id}:{$action}",
            'source' => 'checklist',
            'action' => $action,
            'id' => $item->id,
            'subject' => $item->employee,
            'former' => $item->employee !== null && ! $item->employee->is_active,
            'item' => $item->item?->name,
            'city' => $item->employee?->city?->name,
            'waiting_since' => $since,
            'urgent' => false,
            'version' => null,
            // The only bulk action (C3D-Q4): delivery and return confirmations.
            'bulk' => in_array($action, ['deliver', 'receive'], true),
        ];
    }

    private function isHr(User $user): bool
    {
        $role = (string) $user->myRole();

        return $role === 'super-admin' || str_starts_with($role, 'HR-');
    }
}
