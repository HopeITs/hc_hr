<?php

namespace App\Services;

use App\Enums\RecruitmentEventType;
use App\Enums\RecruitmentRequestStatus;
use App\Enums\RecruitmentScopeType;
use App\Enums\WorkflowStepKey;
use App\Models\Contract;
use App\Models\Position;
use App\Models\RecruitmentRequest;
use App\Models\RecruitmentRequestEvent;
use App\Models\RecruitmentRequestNotifiedParty;
use App\Models\RecruitmentRequestVersion;
use App\Models\User;
use App\Notifications\RecruitmentAccountantMissing;
use App\Notifications\RecruitmentRequestForInformation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The people told about a request without being asked to decide it (M3).
 *
 * The accountants of the request's city, and HR Syria when it is not already
 * the governorate HR on the request. An accountant is whoever holds an active
 * position today in the finance department (departments.code, see
 * config('recruitment.finance_department_code')) in that city, and the city
 * is read only through Position::scopeInCity. Nothing is granted by hand: the
 * position is the grant, so a person who leaves the department loses the
 * request the same day.
 *
 * Being told is not being asked. Accountants read the request and may add a
 * note; they never approve, reject or ask for changes.
 */
class RecruitmentNotifiedParties
{
    public function __construct(private readonly RecruitmentScopeResolver $scopes) {}

    public function financeDepartmentCode(): string
    {
        return (string) config('recruitment.finance_department_code', 'Fin');
    }

    /**
     * Everyone holding an active finance position in the request's city.
     *
     * @return Collection<int, int>
     */
    public function accountantUserIds(RecruitmentRequest $request): Collection
    {
        if ($request->scope_city_id === null) {
            return collect();
        }

        return User::query()
            ->whereHas('profile', fn (Builder $employee): Builder => $employee->where('is_active', true))
            ->whereIn('employee_id', Contract::query()->activeNow()
                ->whereIn('position_id', $this->financePositions()
                    ->inCity((int) $request->scope_city_id)
                    ->select('positions.id'))
                ->select('employee_id'))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values();
    }

    /** Whether this person is an accountant of the request's city, on a request past its draft. */
    public function isAccountantFor(User $user, RecruitmentRequest $request): bool
    {
        return (int) $request->status !== RecruitmentRequestStatus::Draft
            && $request->scope_city_id !== null
            && in_array((int) $request->scope_city_id, $this->accountantCityIds($user), true);
    }

    /**
     * The cities this person is an accountant of, today.
     *
     * A position belongs to a city through its own city_id or its center's,
     * exactly as Position::scopeInCity reads it, so both count here.
     *
     * @return array<int, int>
     */
    public function accountantCityIds(User $user): array
    {
        if ($user->employee_id === null) {
            return [];
        }

        return $user->remember('recruitment-accountant-city-ids', function () use ($user): array {
            if (! $user->profile?->is_active) {
                return [];
            }

            return $this->financePositions()
                ->whereIn('positions.id', Contract::query()->activeNow()
                    ->where('employee_id', $user->employee_id)
                    ->select('position_id'))
                ->with('center:id,city_id')
                ->get(['positions.id', 'positions.city_id', 'positions.center_id'])
                ->flatMap(fn (Position $position): array => [$position->city_id, $position->center?->city_id])
                ->filter()
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
        });
    }

    /**
     * HR Syria, unless HR Syria is already the governorate HR on this request
     * and so hears about it as an approver.
     *
     * @return Collection<int, int>
     */
    public function hrSyriaUserIds(RecruitmentRequest $request): Collection
    {
        if ($this->governorateHrRoleOn($request) === 'HR-SYR') {
            return collect();
        }

        return DB::table(config('permission.table_names.model_has_roles').' as assignments')
            ->join(config('permission.table_names.roles').' as roles', 'roles.id', '=', 'assignments.role_id')
            ->join('users', 'users.id', '=', 'assignments.model_id')
            ->join('employees', 'employees.id', '=', 'users.employee_id')
            ->where('assignments.model_type', User::class)
            ->where('assignments.is_active', true)
            ->where('roles.name', 'HR-SYR')
            ->where('employees.is_active', true)
            ->distinct()
            ->orderBy('users.id')
            ->pluck('users.id')
            ->map(fn ($id): int => (int) $id)
            ->values();
    }

    /**
     * Record and send the notice for the request's latest version.
     *
     * Called once the submission has committed. Never raises: a notice that
     * fails must not look like a submission that failed. A second call for the
     * same version (a retried click) finds the event and sends nothing.
     */
    public function inform(RecruitmentRequest $request, User $actor): void
    {
        try {
            $parties = $this->record($request, $actor);
        } catch (Throwable $exception) {
            $this->swallow($request, $exception);

            return;
        }

        if ($parties === null) {
            return;
        }

        $users = User::query()->whereIn('id', array_keys($parties))->get()->keyBy('id');

        foreach ($parties as $userId => $party) {
            $this->send($users->get($userId), new RecruitmentRequestForInformation($request, $party), $request);
        }

        if (! in_array(RecruitmentRequestNotifiedParty::ACCOUNTANT, $parties, true)) {
            $this->tellHrNoAccountant($request);
        }
    }

    /**
     * Who was told about the latest version, for the approval track.
     *
     * @return array<int, array{name: string, party: string, at: ?string}>
     */
    public function forTrack(RecruitmentRequest $request): array
    {
        $versionId = $request->versions()->orderByDesc('version_no')->value('id');

        if ($versionId === null) {
            return [];
        }

        return RecruitmentRequestNotifiedParty::query()
            ->where('request_id', $request->getKey())
            ->where('request_version_id', $versionId)
            ->with('user.profile')
            ->orderBy('party')
            ->orderBy('id')
            ->get()
            ->map(fn (RecruitmentRequestNotifiedParty $row): array => [
                'name' => (string) ($row->user?->profile?->name ?? $row->user?->name ?? '—'),
                'party' => (string) $row->party,
                'at' => $row->notified_at?->translatedFormat('j M Y'),
            ])
            ->all();
    }

    /**
     * Write the rows and the event in one go, under the request's lock.
     *
     * @return array<int, string>|null user id => party, or null when this version was already told
     */
    private function record(RecruitmentRequest $request, User $actor): ?array
    {
        return DB::transaction(function () use ($request, $actor): ?array {
            $fresh = RecruitmentRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if ((int) $fresh->status === RecruitmentRequestStatus::Draft) {
                return null;
            }

            /** @var RecruitmentRequestVersion|null $version */
            $version = $fresh->versions()->orderByDesc('version_no')->first();

            if ($version === null || RecruitmentRequestEvent::query()
                ->where('recruitment_request_id', $fresh->getKey())
                ->where('request_version_id', $version->getKey())
                ->where('event_type', RecruitmentEventType::NotifiedPartiesInformed)
                ->exists()) {
                return null;
            }

            $requester = (int) $fresh->requester_user_id;
            $parties = [];

            // An accountant who is also HR Syria is told once, as the accountant.
            foreach ($this->hrSyriaUserIds($fresh) as $id) {
                $parties[$id] = RecruitmentRequestNotifiedParty::HR_SYRIA;
            }
            foreach ($this->accountantUserIds($fresh) as $id) {
                $parties[$id] = RecruitmentRequestNotifiedParty::ACCOUNTANT;
            }
            // The requester wrote it; telling him is noise.
            unset($parties[$requester]);

            $now = now();
            RecruitmentRequestNotifiedParty::query()->insertOrIgnore(collect($parties)
                ->map(fn (string $party, int $userId): array => [
                    'request_id' => $fresh->getKey(),
                    'request_version_id' => $version->getKey(),
                    'user_id' => $userId,
                    'party' => $party,
                    'notified_at' => $now,
                ])->values()->all());

            $fresh->events()->create([
                'request_version_id' => $version->getKey(),
                'event_type' => RecruitmentEventType::NotifiedPartiesInformed,
                'actor_user_id' => $actor->getKey(),
                'actor_role' => (string) ($actor->myRole() ?? 'system'),
                'scope_type' => $this->scopes->scopeType($actor),
                'scope_id' => $this->scopes->scopeType($actor) === RecruitmentScopeType::DirectReports
                    ? $this->scopes->position($actor)?->getKey() : null,
                'meta' => [
                    'accountants' => count(array_keys($parties, RecruitmentRequestNotifiedParty::ACCOUNTANT, true)),
                    'hr_syria' => count(array_keys($parties, RecruitmentRequestNotifiedParty::HR_SYRIA, true)),
                ],
            ]);

            return $parties;
        });
    }

    /** No accountant in the city: HR is told, so the finance chart gets fixed. */
    private function tellHrNoAccountant(RecruitmentRequest $request): void
    {
        try {
            User::broadcastRecipientsQuery()
                ->get()
                ->filter(fn (User $user): bool => $user->activeRoleIs('HR')
                    && $user->hasActivePermission('recruitment-requests.manage')
                    && $this->scopes->canAccessRequest($user, $request))
                ->each(fn (User $user) => $this->send($user, new RecruitmentAccountantMissing($request), $request));
        } catch (Throwable $exception) {
            $this->swallow($request, $exception);
        }
    }

    /** The governorate HR role the request's workflow assigned, or would assign. */
    private function governorateHrRoleOn(RecruitmentRequest $request): string
    {
        $assigned = $request->workflowInstances()
            ->latest('id')
            ->first()
            ?->steps()
            ->whereHas('workflowStep', fn (Builder $step): Builder => $step
                ->where('step_key', WorkflowStepKey::GovernorateHrApproval))
            ->value('assigned_role');

        return strtoupper((string) ($assigned
            ?? $this->scopes->governorateHrRole($request->scope_city_id === null ? null : (int) $request->scope_city_id)));
    }

    /** @return Builder<Position> */
    private function financePositions(): Builder
    {
        return Position::query()->whereHas('department', fn (Builder $department): Builder => $department
            ->where('code', $this->financeDepartmentCode()));
    }

    private function send(?User $user, object $notification, RecruitmentRequest $request): void
    {
        if ($user === null) {
            return;
        }

        try {
            $user->notify($notification);
        } catch (Throwable $exception) {
            $this->swallow($request, $exception);
        }
    }

    private function swallow(RecruitmentRequest $request, Throwable $exception): void
    {
        Log::warning('A recruitment notification could not be sent.', [
            'request_id' => $request->getKey(),
            'exception' => $exception->getMessage(),
        ]);
    }
}
