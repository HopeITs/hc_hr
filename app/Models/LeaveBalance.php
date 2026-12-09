<?php

namespace App\Models;

use App\Enums\LeaveTypeCases;
use App\Services\LeaveRequestPricing;
use App\Support\Leave\DayFigure;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class LeaveBalance extends Model
{
    use HasFactory, LogsActivity;

    protected $fillable = ['contract_id', 'type_id', 'deserved', 'used', 'amendment_offset', 'overtime_credit'];

    protected $casts = ['deserved' => 'float', 'overtime_credit' => 'float'];

    /** @var array{0: float|null}|null */
    private ?array $workHoursPerDay = null;

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'contract_id');
    }

    public function getIntTotalAttribute(): int
    {
        [$days] = $this->splitIntoDays(($this->deserved ?? 0) + $this->creditHours());

        return (int) $days;
    }

    public function getDeservedFormattedAttribute(): string
    {
        if ($this->usesNewRules()) {
            return $this->exactLabel(($this->deserved ?? 0) + $this->creditHours());
        }

        [$days, $remaining] = $this->splitIntoDays(($this->deserved ?? 0) + $this->creditHours());

        return $this->getFormattedLabel($days, $remaining);
    }

    public function getUsedFormattedAttribute(): string
    {
        if ($this->usesNewRules()) {
            return $this->exactLabel((float) ($this->used ?? 0));
        }

        [$days, $remaining] = $this->splitIntoDays($this->used ?? 0);

        return $this->getFormattedLabel($days, $remaining);
    }

    public function eligibleAnnualLeaveHours(?Carbon $contractStart = null, ?Carbon $contractEnd = null): float
    {
        $contract = $this->contract;
        if (! $contract) {
            return 0.0;
        }

        $start = Carbon::parse($contract->start_date);
        $end = Carbon::parse($contract->end_date);
        $now = now();

        // If contract hasn’t started yet, no leave
        if ($now->lt($start)) {
            return 0.0;
        }

        $totalHours = $this->deserved ?? 0; // e.g. 96 hours
        if ($totalHours <= 0) {
            return round($this->creditHours(), 2);
        }

        // Contract duration in months
        $contractMonths = max(1, $start->diffInMonths($end));
        // Divide into 3 equal sections
        $sectionMonths = ceil($contractMonths / 3);
        $hoursPerSection = $totalHours / 3;

        // Figure out how many sections have passed
        $monthsPassed = $start->diffInMonths($now);
        $sectionsPassed = floor($monthsPassed / $sectionMonths) + 1;

        // Cap at total. Overtime given back as free days is not earned over the contract: it is
        // there in full from the moment it is credited.
        return round(min($sectionsPassed * $hoursPerSection, $totalHours) + $this->creditHours(), 2);
    }

    /** Hours of overtime given back as free days (AppServicesAttendanceMonthWorkflow). */
    public function creditHours(): float
    {
        return (float) ($this->overtime_credit ?? 0);
    }

    /**
     * Whether employee can request specific number of hours right now.
     */
    public function canRequestAnnualLeave($requestedHours): bool
    {
        $eligible = $this->eligibleAnnualLeaveHours();

        $used = $this->used ?? 0;

        $remaining = $eligible - $used;

        return $requestedHours <= $remaining;
    }

    public function isAnnual(): bool
    {
        return $this->leaveType->id === LeaveTypeCases::Annual;
    }

    public function getIntRemainingAttribute(): int
    {
        [$days] = $this->splitIntoDays($this->remainingEntitlementHours());

        return (int) $days;
    }

    /**
     * What may be requested today, in hours: for annual leave only the share of
     * the entitlement earned so far (eligibleAnnualLeaveHours), for every other
     * type the whole of it. The one figure the leave form, its validation and
     * the balance cards all show. Pending requests are not taken off here; they
     * are listed beside it.
     */
    public function availableHours(): float
    {
        $base = (int) $this->type_id === LeaveTypeCases::Annual
            ? (float) $this->eligibleAnnualLeaveHours()
            : (float) ($this->deserved ?? 0);

        return round($base - (float) ($this->used ?? 0), 2);
    }

    public function getIntAvailableAttribute(): int
    {
        [$days] = $this->splitIntoDays(max(0, $this->availableHours()));

        return (int) $days;
    }

    public function getAvailableFormattedAttribute(): string
    {
        if ($this->usesNewRules()) {
            return $this->exactLabel($this->availableHours());
        }

        [$days, $remaining] = $this->splitIntoDays(max(0, $this->availableHours()));

        return $this->getFormattedLabel($days, $remaining);
    }

    /**
     * The same figures in whole hours, for the employee's own cards (my leaves,
     * the dashboard tile): "6 days and 1 hour" reads at a glance where "6 days,
     * 1 hour and 20 minutes" does not. Every figure rounds DOWN to the half hour
     * (roundedParts): what may still be taken never promises time the request
     * form would refuse, and an untouched balance shows the same figure as its total
     * (rounding them two ways made "14 days and 2 hours" left of "14 days and 3
     * hours"). Requests themselves still take any number of minutes. HR's tables and the exports keep the exact *_formatted.
     */
    public function getAvailableRoundedAttribute(): string
    {
        return $this->roundedLabel(max(0, $this->availableHours()));
    }

    public function getUsedRoundedAttribute(): string
    {
        return $this->roundedLabel((float) ($this->used ?? 0));
    }

    public function getDeservedRoundedAttribute(): string
    {
        return $this->roundedLabel((float) ($this->deserved ?? 0) + $this->creditHours());
    }

    /** pending_days / pending_hours are set by Employee::availableLeaves() (days, then the hours left over). */
    public function getPendingRoundedAttribute(): string
    {
        return $this->roundedParts((int) ($this->pending_days ?? 0), (float) ($this->pending_hours ?? 0));
    }

    public function roundedLabel(float $hours): string
    {
        // A 2027 balance is shown as it is: half days and parts of an hour
        // are not rounded down to the half hour.
        if ($this->usesNewRules()) {
            return $this->exactLabel($hours);
        }

        [$days, $rest] = $this->splitIntoDays($hours);

        return $this->roundedParts((int) $days, (float) $rest);
    }

    public function getRemainingAttribute(): string
    {
        if ($this->usesNewRules()) {
            return $this->exactLabel($this->remainingEntitlementHours());
        }

        [$days, $remaining] = $this->splitIntoDays($this->remainingEntitlementHours());

        return $this->getFormattedLabel($days, $remaining);
    }

    /**
     * The total as a day count for the big figures (the dashboard ring, "My
     * leaves"): whole days before 2027, as they always were; from 2027 the
     * figure as it is ("17½", R7).
     */
    public function getTotalDaysFigureAttribute(): string
    {
        return $this->usesNewRules()
            ? $this->dayFigure(($this->deserved ?? 0) + $this->creditHours(), $this->int_total)
            : (string) $this->int_total;
    }

    /** What may be taken today, as a day count; never below zero (R13). */
    public function getAvailableDaysFigureAttribute(): string
    {
        return $this->usesNewRules()
            ? $this->dayFigure($this->availableHours(), $this->int_available)
            : (string) $this->int_available;
    }

    /**
     * Whether the balance belongs to a contract priced by the 2027 rules
     * (R15): those balances are kept to the half day, so they are shown to
     * the half day and to the minute. Older ones keep the display they had.
     */
    public function usesNewRules(): bool
    {
        $start = $this->contract?->start_date;

        return $start !== null
            && Carbon::parse($start)->startOfDay()
                ->gte(Carbon::parse(config('leave.annual.new_rules_from', '2027-01-01'))->startOfDay());
    }

    public function getFormattedLabel($days, $remaining): string
    {
        // Split remaining into hours + minutes
        $hours = (int) $remaining;
        $minutes = (int) round(($remaining - $hours) * 60);

        // Normalize: 60 minutes → +1 hour
        if ($minutes >= 60) {
            $hours += intdiv($minutes, 60);
            $minutes = $minutes % 60;
        }

        // -------------------------------------------
        // Build the original text for days
        // -------------------------------------------
        $text = '';
        if ($days > 0) {
            $text = trans_choice('general.count.days', $days, ['count' => '<strong class="text-secondary-dark">'.$days.'</strong>']).' ';
        }

        $result = $text;

        // -------------------------------------------
        // Now handle hours + minutes
        // -------------------------------------------
        if ($hours > 0 || $minutes > 0) {

            $timeText = [];

            if ($hours > 0) {
                $timeText[] = trans_choice('general.count.hours', $hours, ['count' => '<strong class="text-secondary-dark">'.$hours.'</strong>']);
            }

            if ($minutes > 0) {
                $timeText[] = trans_choice('general.count.minutes', $minutes, ['count' => '<strong class="text-secondary-dark">'.$minutes.'</strong>']);
            }

            $finalTime = join_counts($timeText);

            if ($text !== '') {
                $result = __('general.and', [
                    'attr1' => $text,
                    'attr2' => $finalTime,
                ]);
            } else {
                $result = $finalTime;
            }
        }

        // Original fallback behavior
        if ($text === '' && $hours === 0 && $minutes === 0) {
            $result = trans_choice('general.count.days', 0, ['count' => '<strong class="text-secondary-dark">0</strong>']);
        }

        return $result;
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'type_id');
    }

    public function leaveRequests()
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('leave_balance')
            ->logOnly([
                'contract_id',
                'type_id',
                'deserved',
                'used',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    private function remainingEntitlementHours(): float
    {
        $remaining = ($this->deserved ?? 0) + $this->creditHours() - ($this->used ?? 0);

        return (int) $this->type_id === LeaveTypeCases::Annual ? max(0.0, $remaining) : $remaining;
    }

    /**
     * A 2027 figure in words, never below zero (R13): "17½ days" when what is
     * left over is exactly half a working day, otherwise days, hours and
     * minutes as they are.
     */
    private function exactLabel(float $hours): string
    {
        [$days, $rest] = $this->splitIntoDays(max(0.0, $hours));
        $dayLength = $this->workHoursPerDay();

        if ($dayLength && $rest > 0 && abs($rest - $dayLength / 2) < 0.01) {
            return trans_choice('leaves.balances.days-half', (int) $days, [
                'count' => '<strong class="text-secondary-dark">'.DayFigure::format($days + 0.5).'</strong>',
            ]);
        }

        return $this->getFormattedLabel($days, $rest);
    }

    /** Hours as a day figure ("17½"), or $fallback when the day length is unknown. */
    private function dayFigure(float $hours, int $fallback): string
    {
        $dayLength = $this->workHoursPerDay();

        return $dayLength
            ? DayFigure::format(max(0.0, round($hours, 2)) / $dayLength)
            : (string) $fallback;
    }

    /**
     * Whole and half hours only: the minutes beyond the last half hour are left
     * out until they add up to one ("2 hours and 40 minutes" shows "2½ hours").
     * Display only: a request may still be for any number of minutes.
     */
    private function roundedParts(int $days, float $rest): string
    {
        // A hair under a half hour after float arithmetic is that half hour, not the one below.
        $halves = (int) floor(($rest + 0.001) * 2);
        $hours = intdiv($halves, 2);

        if ($halves % 2 === 0) {
            return $this->getFormattedLabel($days, $hours);
        }

        $time = trans_choice('general.count.hours-half', $hours, ['count' => '<strong class="text-secondary-dark">'.$hours.'</strong>']);

        if ($days === 0) {
            return $time;
        }

        // The same joining as getFormattedLabel(): "14 days and 2½ hours".
        return __('general.and', [
            'attr1' => trans_choice('general.count.days', $days, ['count' => '<strong class="text-secondary-dark">'.$days.'</strong>']).' ',
            'attr2' => $time,
        ]);
    }

    /**
     * Length of one working day of the contract, from the same pricing
     * service as the leave request preview (weekly hours ÷ working days of
     * the center's weekend), so the balance card and the preview word the
     * same hours as the same days. Null when unknown (no hours, irregular
     * schedule); the figures then stay in hours. Memoized: a card reads it
     * three times.
     */
    private function workHoursPerDay(): ?float
    {
        if (! $this->contract) {
            return null;
        }

        $this->workHoursPerDay ??= [app(LeaveRequestPricing::class)->hoursPerDayFor($this->contract)];

        return $this->workHoursPerDay[0];
    }

    /**
     * Split an amount of hours into [whole days, remaining hours].
     * When the daily work hours are unknown, everything stays as hours.
     */
    private function splitIntoDays(float $hours): array
    {
        return LeaveRequestPricing::splitDays($hours, $this->workHoursPerDay());
    }
}
