<?php

namespace App\Models;

use App\Casts\EncryptedSalary;
use App\Enums\ContractAmendmentStatus;
use App\Enums\ContractType as ContractTypeEnum;
use App\Enums\ScheduleMode;
use App\Traits\RedactsSensitiveActivityLog;
use Carbon\Carbon;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Contract extends Model
{
    use HasFactory, LogsActivity, RedactsSensitiveActivityLog;

    /**
     * The contract this row is being created as the successor of.
     *
     * Transient and never persisted — it exists only between building the model
     * and ContractObserver::creating() reading it. It MUST stay a declared
     * property: assigned dynamically, Eloquent would treat it as an attribute
     * and try to insert a `renewal_source_id` column that does not exist.
     */
    public ?int $renewalSourceId = null;

    /**
     * Salary is logged by name only.
     *
     * @see RedactsSensitiveActivityLog
     */
    protected array $sensitiveLogAttributes = [
        'salary',
    ];

    protected $fillable = [
        'employee_id',
        'position_id',
        'contract_type_id',
        'type',
        'place',
        'start_date',
        'end_date',
        'termination_reason_id',
        'terminated_at',
        'leave_notice_at',
        'reason_of_termination',
        'salary',
        'currency',
        'salary_per',
        'work_hours_from',
        'work_hours_to',
        'work_hours_2_from',
        'work_hours_2_to',
        'work_days_en',
        'work_days_ar',
        'weekly_hours',
        'schedule_mode',
        'work_day_from',
        'work_day_to',
        'work_weekdays',
        'show_days_per_week',
        'show_hours_per_week',
        'show_hours_per_day',
        'show_day_range',
        'show_weekend_clause',
        'flex_days_per_week',
        'flex_hours_per_week',
        'flex_hours_per_month',
        'flex_varies_by_requirements',
        'flex_coordinated_with_manager',
        'flex_custom_en',
        'flex_custom_ar',
        'pay_mode',
        'session_duration',
        'is_active',
        'auto_renew',
        'probation_days',
        'other_terms',
        'leave_carry_over',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'terminated_at' => 'date',
        'leave_notice_at' => 'date',
        'is_active' => 'boolean',
        'weekly_hours' => 'integer',
        'type' => 'integer',
        'place' => 'integer',
        'schedule_mode' => 'integer',
        'work_day_from' => 'integer',
        'work_day_to' => 'integer',
        'show_days_per_week' => 'boolean',
        'show_hours_per_week' => 'boolean',
        'show_hours_per_day' => 'boolean',
        'show_day_range' => 'boolean',
        'show_weekend_clause' => 'boolean',
        'flex_days_per_week' => 'integer',
        'flex_hours_per_week' => 'integer',
        'flex_hours_per_month' => 'integer',
        'flex_varies_by_requirements' => 'boolean',
        'flex_coordinated_with_manager' => 'boolean',
        'pay_mode' => 'integer',
        'session_duration' => 'integer',
        'currency' => 'integer',
        'salary' => EncryptedSalary::class,
        'auto_renew' => 'boolean',
        'probation_days' => 'integer',
    ];

    //    protected function work_days(): Attribute
    //    {
    //        return Attribute::make(
    //            get: fn() => $this->getTranslatableAttribute('work_days'),
    //            set: fn($value) => $this->setTranslatableAttribute('work_days', $value)
    //        );
    //    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function position()
    {
        return $this->belongsTo(Position::class, 'position_id');
    }

    public function scopeActiveNow(Builder $query): Builder
    {
        return $query
            ->where($query->qualifyColumn('is_active'), true)
            ->whereDate($query->qualifyColumn('start_date'), '<=', now())
            ->whereDate($query->qualifyColumn('end_date'), '>=', now());
    }

    /**
     * Contracts working at $center: on a position placed at it, or on a
     * position without a center in its city whose program it serves
     * (Position::scopeServingCenter; Study Zone's volunteers).
     */
    public function scopeServingCenter(Builder $query, Center $center): Builder
    {
        return $query->whereHas('position', fn (Builder $position): Builder => $position->servingCenter($center));
    }

    /** Restrict contracts to assignments belonging to one center. */
    public function scopeAtCenter(Builder $query, int $centerId): Builder
    {
        return $query->whereHas(
            'position',
            fn (Builder $position): Builder => $position->where('center_id', $centerId),
        );
    }

    /**
     * A named contracts view (B4 presets): `active` (default), `ending-soon`,
     * `ended`, `not-renewed`, `draft`. Shared by the contracts table and the home page's
     * "ending soon" figure (C4), so the count and the list it opens agree.
     * It only narrows; combine it with visibleTo() for the role's scope.
     */
    public function scopeInView(Builder $query, string $view, int $endingSoonDays = 30): Builder
    {
        $today = today();
        $notDraft = fn (Builder $q) => $q->where(fn (Builder $w) => $w
            ->whereNull('contracts.type')->orWhere('contracts.type', '!=', ContractTypeEnum::Draft));
        $running = function (Builder $q) use ($notDraft, $today) {
            $notDraft($q);
            $q->where('contracts.is_active', true)
                ->whereNull('contracts.terminated_at')
                ->whereNull('contracts.termination_reason_id')
                ->where(fn (Builder $w) => $w->whereNull('contracts.end_date')->orWhereDate('contracts.end_date', '>=', $today));
        };

        match ($view) {
            'ending-soon' => $query->where(function (Builder $q) use ($running, $today, $endingSoonDays) {
                $running($q);
                $q->whereNotNull('contracts.end_date')
                    ->whereDate('contracts.end_date', '<=', $today->copy()->addDays($endingSoonDays));
            }),
            'ended' => $query->where(function (Builder $q) use ($notDraft, $today) {
                $notDraft($q);
                $q->where(fn (Builder $w) => $w
                    ->whereNotNull('contracts.terminated_at')
                    ->orWhereNotNull('contracts.termination_reason_id')
                    ->orWhere('contracts.is_active', false)
                    ->orWhereDate('contracts.end_date', '<', $today));
            }),
            // Ended (not ended early) within the last $endingSoonDays days, the
            // person is still on staff, and nothing newer was made for them:
            // the home page's late band (prompt 7) counts this very view.
            'not-renewed' => $query->where(function (Builder $q) use ($notDraft, $today, $endingSoonDays) {
                $notDraft($q);
                $q->whereNull('contracts.terminated_at')
                    ->whereNull('contracts.termination_reason_id')
                    ->whereNotNull('contracts.end_date')
                    ->whereDate('contracts.end_date', '<', $today)
                    ->whereDate('contracts.end_date', '>=', $today->copy()->subDays($endingSoonDays))
                    ->whereHas('employee', fn (Builder $e) => $e->where('is_active', true))
                    ->whereNotExists(fn ($later) => $later->selectRaw('1')
                        ->from('contracts as later')
                        ->whereColumn('later.employee_id', 'contracts.employee_id')
                        ->whereColumn('later.id', '!=', 'contracts.id')
                        ->whereColumn('later.start_date', '>=', 'contracts.start_date'));
            }),
            'draft' => $query->where('contracts.type', ContractTypeEnum::Draft),
            default => $query->where($running),
        };

        return $query;
    }

    /**
     * The contracts $user's active role may see. The single source of truth for
     * contract visibility: ContractsTable lists through it and ContractPolicy
     * checks single records through it, so a direct URL can never reach a
     * contract the list would not show.
     *
     * - manager: contracts of their direct reports (the direct_manager_id
     *   line), the same team as Team leaves, the calendar and the inbox
     *   (DEC-05 rev. 2, G-C-8: the technical-manager line no longer counts).
     *   "Their" positions are the ones on their own currently active contracts,
     *   so someone who has left a managerial post stops seeing that team.
     * - regional HR: contracts of employees in the role's cities.
     * - everyone else (HR-SYR, general-manager, super-admin): every contract.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->activeRoleIs('manager')) {
            $managedPositionIds = $user->employee_id
                ? static::query()->activeNow()->where('employee_id', $user->employee_id)->pluck('position_id')->all()
                : [];

            if ($managedPositionIds === []) {
                return $query->whereRaw('1 = 0');
            }

            return $query->whereHas('position', fn (Builder $position): Builder => $position->whereIn('direct_manager_id', $managedPositionIds));
        }

        $cityIds = $user->activeCityIds();

        return $query->when(
            $cityIds !== null,
            fn (Builder $q): Builder => $q->whereHas('employee', fn (Builder $e): Builder => $e->whereIn('city_id', $cityIds)),
        );
    }

    /**
     * Restrict the query to exactly one contract per employee: the most recent
     * one by start_date, ties broken by the higher id.
     *
     * WHY: every dashboard statistic needs "the employee's current contract".
     * The previous approach was to load all employees with all their contracts
     * eager-loaded and then call ->sortByDesc('start_date')->first() in PHP,
     * which pulls the entire employees + contracts + positions tables into
     * memory to produce what is ultimately a GROUP BY COUNT.
     *
     * Do NOT replace this with `->with(['contracts' => fn ($q) => $q->limit(1)])`.
     * A limit inside an eager load applies to the combined result set, not per
     * parent row, so it returns one contract for the entire page rather than
     * one per employee — that exact bug was live in JobLevelEmployeeStatistics.
     *
     * Implemented as NOT EXISTS ("no newer contract exists for this employee")
     * rather than a window function, because the suite runs on SQLite in-memory
     * while dev/prod run MySQL, and NOT EXISTS behaves identically on both.
     *
     * @param  Closure|null  $constrain  Optional filter applied to BOTH the outer query
     *                                   and the inner "is there a newer one" subquery.
     *                                   Passing it only to the outer query would ask
     *                                   "latest contract overall, that happens to be
     *                                   active" instead of "latest active contract" —
     *                                   which silently drops employees whose newest
     *                                   contract is expired. Callers that need an
     *                                   active-only view must go through this argument.
     */
    public function scopeLatestPerEmployee(Builder $query, ?Closure $constrain = null): Builder
    {
        if ($constrain) {
            $constrain($query);
        }

        return $query->whereNotExists(function ($sub) use ($constrain) {
            $sub->selectRaw('1')
                ->from('contracts as newer')
                ->whereColumn('newer.employee_id', 'contracts.employee_id')
                ->where(function ($tie) {
                    $tie->whereColumn('newer.start_date', '>', 'contracts.start_date')
                        ->orWhere(function ($sameDate) {
                            $sameDate->whereColumn('newer.start_date', '=', 'contracts.start_date')
                                ->whereColumn('newer.id', '>', 'contracts.id');
                        });
                });

            if ($constrain) {
                // Re-apply against the aliased table so the comparison stays
                // within the same population as the outer query.
                $constrain($sub, 'newer');
            }
        });
    }

    public function contractType()
    {
        return $this->belongsTo(ContractType::class, 'contract_type_id');
    }

    /** The last-third review of a trial (meeting 19/11, track 4). */
    public function probationReview()
    {
        return $this->hasOne(ProbationReview::class);
    }

    public function terminationReason()
    {
        return $this->belongsTo(TerminationReason::class, 'termination_reason_id');
    }

    public function leaveBalances()
    {
        return $this->hasMany(LeaveBalance::class, 'contract_id');
    }

    public function payTiers()
    {
        return $this->hasMany(ContractPayTier::class)->orderBy('sort_order');
    }

    /** The days worked from each date on, oldest first (ContractWorkPatterns). */
    public function workPatterns()
    {
        return $this->hasMany(ContractWorkPattern::class)->orderBy('effective_from');
    }

    /**
     * The days this contract works on $date: the work pattern in force then
     * (a day off moved, an amendment, the picked days), else the days its own
     * terms state — the picked days, or every day of its day range. Null when
     * it states none (flexible, or nothing set): the center's weekend alone.
     *
     * @return array<int, int>|null
     */
    public function workWeekdaysOn(DateTimeInterface|string $date): ?array
    {
        if (! $this->exists) {
            return self::termsDays($this->getAttributes());
        }

        $day = Carbon::parse($date)->toDateString();
        $rows = $this->loadMissing('workPatterns')->workPatterns;

        // Never changed: the contract's own terms say it.
        if ($rows->isEmpty()) {
            return self::termsDays($this->getAttributes());
        }

        // Changed since: the row in force. Before the first one the contract
        // stated no days (its start row is written whenever it did).
        return $rows->last(fn (ContractWorkPattern $pattern) => $pattern->effective_from->toDateString() <= $day)?->days();
    }

    /**
     * The days a set of terms (a contract's, or an amendment's before/after)
     * says are worked: its picked days, else each day of its from–to range.
     * Null for a flexible schedule or one that names no days.
     *
     * @param  array<string, mixed>  $terms
     * @return array<int, int>|null
     */
    public static function termsDays(array $terms): ?array
    {
        if ((int) ($terms['schedule_mode'] ?? ScheduleMode::Fixed) === ScheduleMode::Flexible) {
            return null;
        }

        $picked = self::parseWeekdays($terms['work_weekdays'] ?? null);

        if ($picked !== []) {
            return $picked;
        }

        $from = $terms['work_day_from'] ?? null;
        $to = $terms['work_day_to'] ?? null;

        if (! is_numeric($from) || ! is_numeric($to) || (int) $to < (int) $from) {
            return null;
        }

        return range((int) $from, (int) $to);
    }

    public function amendments()
    {
        return $this->hasMany(ContractAmendment::class)->orderBy('effective_from')->orderBy('number');
    }

    /** The amendments in effect, oldest first: the contract's history of terms. */
    public function appliedAmendments()
    {
        return $this->hasMany(ContractAmendment::class)
            ->where('status', ContractAmendmentStatus::Applied)
            ->orderBy('effective_from')
            ->orderBy('number');
    }

    /**
     * The contract as it was signed: this row with the amendable terms put back
     * to what the first amendment in effect recorded as its "before".
     *
     * The row itself holds the *current* terms, which is what leave pricing,
     * exports and renewals need; the contract document (its page and its PDF)
     * is the signed paper, and an amendment is a sheet of its own beside it
     * ("يحافظ على كافة بنود العقد الأساسي"). In memory only — never saved.
     */
    public function asSigned(): self
    {
        $first = $this->relationLoaded('appliedAmendments')
            ? $this->appliedAmendments->first()
            : $this->appliedAmendments()->with('payTiers')->first();

        if ($first === null) {
            return $this;
        }

        $signed = clone $this;
        $signed->forceFill($first->terms_before ?? []);
        $signed->salary = $first->salary_before;
        $signed->setRelation('payTiers', $first->payTiersBefore()->get()->map(
            fn (ContractAmendmentPayTier $tier) => new ContractPayTier([
                'condition_en' => $tier->condition_en,
                'condition_ar' => $tier->condition_ar,
                'amount' => $tier->amount,
                'sort_order' => $tier->sort_order,
            ]),
        ));

        return $signed;
    }

    /**
     * Only a contract in force can be amended: not a draft, not terminated,
     * and today within its term. A contract yet to start is still edited
     * directly; one that has ended has nothing left to amend.
     */
    public function canBeAmended(): bool
    {
        $today = now()->startOfDay();

        return $this->is_active
            && (int) $this->type !== ContractTypeEnum::Draft
            && ! $this->isTerminated()
            && $this->start_date !== null && $this->start_date->lte($today)
            && $this->end_date !== null && $this->end_date->gte($today);
    }

    /**
     * Once an amendment has changed a contract's terms, they change only
     * through amendments, or the history they record stops being true.
     */
    public function hasAppliedAmendments(): bool
    {
        return $this->amendments()->where('status', ContractAmendmentStatus::Applied)->exists();
    }

    public function nextAmendmentNumber(): int
    {
        // Not through amendments(): its ORDER BY on an aggregate trips MySQL's ONLY_FULL_GROUP_BY.
        return (int) ContractAmendment::query()->where('contract_id', $this->getKey())->max('number') + 1;
    }

    /**
     * The dates a renewal of this contract should default to: it picks up the
     * day after this one ends and runs for the same number of months.
     *
     * The length is measured in whole months rather than days so a Jan–Jun
     * contract renews as Jul–Dec instead of ending three days short, and it is
     * clamped to [1, 12] because ContractForm::validateTerms() rejects a term
     * longer than a year and a zero-month term would end before it starts.
     *
     * @return array{0: string, 1: string} [start_date, end_date]
     */
    public function renewalWindow(): array
    {
        $sourceStart = Carbon::parse($this->start_date);
        $sourceEnd = Carbon::parse($this->end_date);

        $start = $sourceEnd->copy()->addDay();
        $months = min(12, max(1, (int) round($sourceStart->diffInMonths($sourceEnd))));

        return [
            $start->toDateString(),
            $start->copy()->addMonthsNoOverflow($months)->subDay()->toDateString(),
        ];
    }

    /**
     * Is a contract created from $sourceId onto $positionId a renewal in place?
     *
     * Such a renewal does not add headcount — the seat is already counted for
     * this employee — so the position capacity check is skipped for it, which
     * is what makes renewing a max_emp = 1 position possible at all. Renewing
     * onto a *different* position is a real new assignment and stays checked.
     */
    public static function isRenewalOfPosition(?int $sourceId, ?int $positionId): bool
    {
        return $sourceId !== null
            && $positionId !== null
            && static::query()
                ->whereKey($sourceId)
                ->where('position_id', $positionId)
                ->exists();
    }

    public function isRenewalInPlace(): bool
    {
        return static::isRenewalOfPosition($this->renewalSourceId, $this->position_id);
    }

    /**
     * Does a termination recorded with this date and reason end the contract
     * at once? Yes when its date is today or past, or when only a reason is
     * given. A future-dated one keeps the contract running (seat, card, roles)
     * until that date; deactivate:contract ends it that night (R2-3, decided
     * by HR). The rule ContractForm::saveTerms() and ContractEdit apply on save.
     */
    public static function terminationEndsNow(mixed $terminatedAt, mixed $terminationReasonId): bool
    {
        if (filled($terminatedAt)) {
            return Carbon::parse($terminatedAt)->toDateString() <= today()->toDateString();
        }

        return filled($terminationReasonId);
    }

    /**
     * A termination is recorded by either half of it: the date, or the reason.
     * Whether it ends the contract today: terminationEndsNow().
     */
    public function isTerminated(): bool
    {
        return filled($this->terminated_at) || filled($this->termination_reason_id);
    }

    /**
     * A termination recorded for a later date (R2-3): the contract still runs
     * until that night, when deactivate:contract ends it (R2-3b decisions,
     * 2026-11-27: shown as running with its end date, its days off can still
     * move up to that date, and it counts down to it).
     */
    public function hasPendingTermination(): bool
    {
        return filled($this->terminated_at)
            && Carbon::parse($this->terminated_at)->toDateString() > today()->toDateString();
    }

    /** Terminated and already past it: a pending termination does not count. */
    public function hasEndedByTermination(): bool
    {
        return $this->isTerminated() && ! $this->hasPendingTermination();
    }

    /**
     * A trial is meant to end and be evaluated, never roll over silently.
     * Keyed off config('contracts.map_by_id'), the same source as
     * ContractType::$category, without loading the type row.
     */
    public static function isTrialType(?int $contractTypeId): bool
    {
        return (config('contracts.map_by_id')[$contractTypeId] ?? null) === 'trial';
    }

    public function isTrial(): bool
    {
        return static::isTrialType($this->contract_type_id);
    }

    /** A service agreement, not employment: keyed off the same config map. */
    public function isServiceAgreement(): bool
    {
        return (config('contracts.map_by_id')[$this->contract_type_id] ?? null) === 'service';
    }

    /**
     * May this contract be set to renew automatically at all? Neither a
     * terminated contract nor a trial ever may — ContractObserver::saving()
     * forces the flag off for both.
     */
    public function canAutoRenew(): bool
    {
        return ! $this->isTerminated() && ! $this->isTrial();
    }

    public function getDurationAttribute()
    {
        $start_date = Carbon::parse($this->start_date);
        $end_date = Carbon::parse($this->end_date);

        return round($start_date->diffInMonths($end_date), 1);
    }

    /**
     * The days picked one by one (work_weekdays), Carbon numbering, sorted;
     * null when the contract states a from–to range (or nothing) instead.
     *
     * @return array<int, int>|null
     */
    public function workWeekdays(): ?array
    {
        $days = self::parseWeekdays($this->work_weekdays);

        return $days === [] ? null : $days;
    }

    /**
     * "0,1,3" (or an array) as sorted, distinct day numbers 0–6.
     *
     * @return array<int, int>
     */
    public static function parseWeekdays(string|array|null $value): array
    {
        $parts = is_array($value) ? $value : explode(',', (string) $value);

        $days = array_values(array_unique(array_map('intval', array_filter(
            array_map(fn ($day) => trim((string) $day), $parts),
            fn (string $day) => $day !== '' && ctype_digit($day) && (int) $day <= 6,
        ))));
        sort($days);

        return $days;
    }

    public function getWorkHourPerDayAttribute(): int
    {
        return $this->weekly_hours / 5;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('contract')
            ->logOnly([
                'employee_id',
                'position_id',
                'contract_type_id',
                'type',
                'place',
                'start_date',
                'end_date',
                'terminated_at',
                'leave_notice_at',
                'is_active',
                'weekly_hours',
                'currency',
                'salary_per',
                'work_days_en',
                'work_days_ar',
                'work_weekdays',
                'leave_carry_over',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
