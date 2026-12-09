<?php

namespace App\Services\Leave;

use App\Enums\LeaveTypeCases;
use App\Models\Contract;
use App\Services\LeaveBalanceService;
use Carbon\CarbonImmutable;

/**
 * HR's question after an interruption (R10): bring the previous contract's
 * unused annual leave across ("carry") or start the new contract from zero
 * ("reset"). Stored in contracts.leave_carry_over; null whenever the question
 * does not arise.
 *
 * Whether it arises is LeaveBalanceService::continuityWith()'s call (L2). This
 * class only adds what the screens show with it and the rule that it is only
 * asked of a contract priced under the 2027 rules (R15): the older path never
 * reads the choice.
 */
class CarryOverChoice
{
    public const CARRY = 'carry';

    public const RESET = 'reset';

    public const OPTIONS = [self::CARRY, self::RESET];

    public function __construct(private readonly LeaveBalanceService $balances) {}

    /**
     * The question for $contract (saved or not), or null when there is none.
     *
     * @return array{gapDays: int, carryDays: float, previousId: int}|null
     */
    public function question(Contract $contract): ?array
    {
        if (! $contract->employee_id || ! $contract->start_date) {
            return null;
        }

        $start = CarbonImmutable::parse($contract->start_date)->startOfDay();
        $from = CarbonImmutable::parse(config('leave.annual.new_rules_from', '2027-01-01'))->startOfDay();

        if ($start->lt($from)) {
            return null;
        }

        if (! $this->mayHaveGap($contract, $start)) {
            return null;
        }

        $continuity = $this->balances->continuityWith($contract);

        if (! $continuity['needsChoice'] || ! $continuity['previous']) {
            return null;
        }

        return [
            'gapDays' => (int) $continuity['gapDays'],
            'carryDays' => $this->carryDays($continuity['previous']),
            'previousId' => (int) $continuity['previous']->getKey(),
        ];
    }

    /**
     * What a contract is stored with: the choice when the question arises,
     * null otherwise, so a stale answer never lingers on a contract the
     * question no longer applies to.
     */
    public function normalize(Contract $contract, ?string $choice): ?string
    {
        if ($this->question($contract) === null) {
            return null;
        }

        return in_array($choice, self::OPTIONS, true) ? $choice : null;
    }

    /**
     * A cheap pre-check, so most saves skip continuityWith() entirely: the
     * question needs a previous contract whose accrual end (R3) falls in the
     * same year (R11) and more than the gap before $start. That end is one of
     * its three dates, so at least one of them must lie in that window.
     * continuityWith() still has the final word.
     */
    private function mayHaveGap(Contract $contract, CarbonImmutable $start): bool
    {
        $window = [
            $start->startOfYear()->toDateString(),
            $start->subDays((int) config('leave.annual.interruption_gap_days', 30) + 1)->toDateString(),
        ];

        if ($window[1] < $window[0]) {
            return false;
        }

        return Contract::query()
            ->where('employee_id', $contract->employee_id)
            ->when($contract->getKey(), fn ($query, $id) => $query->whereKeyNot($id))
            ->where(fn ($query) => $query
                ->whereBetween('end_date', $window)
                ->orWhereBetween('terminated_at', $window)
                ->orWhereBetween('leave_notice_at', $window))
            ->exists();
    }

    /** R9: max(0, deserved + overtime_credit − used), in the previous contract's days. */
    private function carryDays(Contract $previous): float
    {
        $dailyHours = (float) $previous->work_hour_per_day;
        $balance = $previous->leaveBalances()->where('type_id', LeaveTypeCases::Annual)->first();

        if (! $balance || $dailyHours <= 0) {
            return 0.0;
        }

        $hours = max(0.0, (float) $balance->deserved + (float) $balance->overtime_credit - (float) $balance->used);

        return round($hours / $dailyHours, 2);
    }
}
