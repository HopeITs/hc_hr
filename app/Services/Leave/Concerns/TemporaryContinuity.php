<?php

namespace App\Services\Leave\Concerns;

use App\Enums\ContractType as ContractTypeEnum;
use App\Enums\LeaveTypeCases;
use App\Models\Contract;
use Carbon\CarbonImmutable;

/**
 * TEMPORARY (L4): a stand-in for LeaveBalanceService::continuityWith(), which
 * task L2 owns (docs/annual-leave-2027-tasks-ar.md, section 3). It exists so
 * the HR carry-over question can be built before L2 is merged.
 *
 * Once L2 is merged its own method takes precedence over this trait's (a
 * class's method always wins over a trait's), so nothing breaks: delete this
 * file and the `use` line in LeaveBalanceService.
 */
trait TemporaryContinuity
{
    /**
     * The contract before $new, the days without any contract between them,
     * and whether HR has to choose between carry and reset (R9–R11).
     *
     * Works on an unsaved contract too: it only reads employee_id, start_date
     * and, when set, the key to leave out.
     *
     * @return array{previous: ?Contract, gapDays: ?int, needsChoice: bool}
     */
    public function continuityWith(Contract $new): array
    {
        $none = ['previous' => null, 'gapDays' => null, 'needsChoice' => false];

        if (! $new->employee_id || ! $new->start_date) {
            return $none;
        }

        $start = CarbonImmutable::parse($new->start_date)->startOfDay();

        $previous = Contract::query()
            ->where('employee_id', $new->employee_id)
            ->when($new->getKey(), fn ($query, $id) => $query->whereKeyNot($id))
            ->where('type', '!=', ContractTypeEnum::Draft)
            ->get()
            ->map(fn (Contract $contract) => [$contract, $this->accrualEndOf($contract)])
            ->filter(fn (array $pair) => $pair[1] !== null && $pair[1]->lt($start))
            ->sortByDesc(fn (array $pair) => $pair[1]->toDateString())
            ->first();

        if (! $previous) {
            return $none;
        }

        [$contract, $end] = $previous;

        // Days no contract covers: 31 March then 1 April is no gap at all.
        $gapDays = max(0, (int) $end->diffInDays($start) - 1);

        $needsChoice = $gapDays > (int) config('leave.annual.interruption_gap_days', 30)
            && $end->year === $start->year
            && $this->remainingAnnualHours($contract) > 0;

        return ['previous' => $contract, 'gapDays' => $gapDays, 'needsChoice' => $needsChoice];
    }

    /** R3: the earliest of the notice, the termination and the end. */
    private function accrualEndOf(Contract $contract): ?CarbonImmutable
    {
        return collect([
            $contract->getAttribute('leave_notice_at'),
            $contract->terminated_at,
            $contract->end_date,
        ])
            ->filter()
            ->map(fn ($date) => CarbonImmutable::parse($date)->startOfDay())
            ->sort()
            ->first();
    }

    private function remainingAnnualHours(Contract $contract): float
    {
        $balance = $contract->leaveBalances()->where('type_id', LeaveTypeCases::Annual)->first();

        if (! $balance) {
            return 0.0;
        }

        return max(0.0, (float) $balance->deserved + (float) $balance->overtime_credit - (float) $balance->used);
    }
}
