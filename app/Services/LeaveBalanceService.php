<?php

namespace App\Services;

use App\Enums\ContractType as ContractTypeEnum;
use App\Enums\Gender;
use App\Enums\LeaveType as LeaveTypeEnum;
use App\Enums\LeaveTypeCases;
use App\Enums\MaritalStatus;
use App\Models\AnnualLeaveRule;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Services\Leave\AnnualEntitlementCalculator;
use App\Services\Leave\EntitlementResult;
use App\Services\Leave\ServicePeriod;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * Generates and reconciles the leave balances a contract is entitled to.
 *
 * This is the single source of truth for leave-balance calculation, shared by
 * the contract create/edit forms (LeaveBalanceForm) and the leaves:backfill
 * console command. Keep all entitlement logic here — not duplicated elsewhere.
 */
class LeaveBalanceService
{
    /**
     * A new contract starting this soon after the previous one was ended early
     * continues it — the employee moved to another position rather than left.
     */
    private const POSITION_CHANGE_GAP_DAYS = 7;

    /**
     * Create the full set of leave balances for a brand-new contract.
     */
    public function create(Contract $contract): void
    {
        $contract->load(['employee', 'contractType']);

        // A draft has no schedule/pay yet, so there is nothing to price an
        // entitlement from; a service contract carries no leave clause at
        // all in any real contract on file. Neither gets any balance, not
        // even annual.
        if ($this->isExemptFromLeave($contract)) {
            return;
        }

        $employee = $contract->employee->load('contracts', 'allContracts');
        $leaveRule = $this->getAnnualLeaveRule($employee);
        $leaveTypes = LeaveType::whereNot('base_days', 12)->get();

        $dailyWorkHours = $contract->work_hour_per_day;
        [$extra, $annualMonths] = $this->annualCarryOver($employee, $contract, $leaveRule);

        [$yearly, $sick, $unpaid] = $this->calculateDeservedLeaves($contract->duration, $annualMonths, $leaveRule, $dailyWorkHours, $extra);

        if ($this->usesNewRules($contract)) {
            $yearly = $this->annualHours2027($contract);
        }

        // Annual leave
        LeaveBalance::create([
            'contract_id' => $contract->id,
            'type_id' => LeaveTypeCases::Annual,
            'deserved' => $yearly,
        ]);

        // Skip if in trial period
        if ($contract->contractType->category === 'trial') {
            return;
        }

        // Common leave types
        $this->createCommonLeaves($contract, $sick, $unpaid);

        // Gender and marital-specific leaves
        $this->createSpecificLeaves($employee, $contract, $leaveTypes, $dailyWorkHours);
    }

    /**
     * Annual-leave entitlement a contract *would* receive, in days.
     *
     * Read-only sibling of create(): it runs the same two calculators against
     * an unsaved Contract so the create screen can show the entitlement before
     * committing, rather than creating it silently afterwards. Nothing is
     * persisted and no relation on the passed model is mutated.
     *
     * Returns null when the contract is not yet complete enough to price.
     */
    public function previewAnnual(Contract $contract): ?float
    {
        if (! $contract->employee_id || ! $contract->start_date || ! $contract->end_date) {
            return null;
        }

        $dailyWorkHours = $contract->work_hour_per_day;

        if ($dailyWorkHours < 1) {
            return null;
        }

        $employee = Employee::with('allContracts')->find($contract->employee_id);

        if (! $employee) {
            return null;
        }

        // From 2027 the screen shows exactly the figure create() will write.
        if ($this->usesNewRules($contract)) {
            return $this->annualDays2027($contract);
        }

        // annualCarryOver() excludes the contract being priced by primary
        // key. An unsaved model has none, and `whereNot('id', null)` matches
        // no rows at all — which would silently drop every previous contract
        // from the carry-over check. A zero key excludes nothing instead.
        $probe = clone $contract;

        if (! $probe->getKey()) {
            $probe->setAttribute('id', 0);
        }

        $rule = $this->getAnnualLeaveRule($employee);
        [$extra, $annualMonths] = $this->annualCarryOver($employee, $probe, $rule);

        [$yearly] = $this->calculateDeservedLeaves($probe->duration, $annualMonths, $rule, $dailyWorkHours, $extra);

        // Balances are stored in hours; the screen speaks in days.
        return round($yearly / $dailyWorkHours, 1);
    }

    /**
     * Recalculate and reconcile the leave balances of an existing contract.
     *
     * A balance an amendment converted to a new working day keeps that
     * conversion: every figure written here goes through reprice(), which adds
     * that balance's amendment_offset (see rescaleForDailyHours()).
     */
    public function update(Contract $contract): void
    {
        $contract->load(['employee', 'contractType', 'leaveBalances']);

        if ($this->isExemptFromLeave($contract)) {
            return;
        }

        $employee = $contract->employee;
        $leaveRule = $this->getAnnualLeaveRule($employee);
        $leaveTypes = LeaveType::whereNot('base_days', 12)->get();

        $dailyWorkHours = $contract->work_hour_per_day;
        [$extra, $annualMonths] = $this->annualCarryOver($employee, $contract, $leaveRule);

        [$yearly, $sick, $unpaid] = $this->calculateDeservedLeaves($contract->duration, $annualMonths, $leaveRule, $dailyWorkHours, $extra);

        if ($this->usesNewRules($contract)) {
            $yearly = $this->annualHours2027($contract);
        }

        // Annual
        $annual = $contract->leaveBalances->where('type_id', LeaveTypeCases::Annual)->first();

        if ($annual) {
            $this->reprice($annual, $yearly);
        }

        // Skip if in trial period
        if ($contract->contractType->category === 'trial') {
            return;
        }

        // Common leaves
        $this->updateCommonLeaves($contract, $sick, $unpaid);

        // Gender and marital-specific leaves
        $this->updateSpecificLeaves($employee, $contract, $leaveTypes, $dailyWorkHours);
    }

    /**
     * Whether create() gives this contract no balance at all, so "no balances"
     * is the expected state rather than a gap (read by the renewal journey).
     */
    public function exemptFromLeave(Contract $contract): bool
    {
        $contract->loadMissing('contractType');

        return $this->isExemptFromLeave($contract);
    }

    /**
     * An amendment changed the length of this contract's working day: convert
     * its balances so the employee keeps the same number of days left.
     *
     * Balances are stored in hours of the contract's own working day, so 40
     * hours left is 10 days on a 4-hour day but under 7 on a 6-hour one. The
     * hours already used stay exactly as deducted — leave requests refund and
     * re-price against those very hours (computed_hours), and an hourly leave
     * of 2 hours is still 2 hours — and only what is left is scaled:
     * deserved = used + (deserved − used) × new ÷ old.
     *
     * Pricing the term from scratch on the new day (update()) would instead
     * scale the used hours too. The difference, used × (1 − new ÷ old), is
     * kept as amendment_offset so update() can add it back; a second
     * amendment scales the offset already there by its own ratio.
     */
    public function rescaleForDailyHours(Contract $contract, int $oldDailyHours, int $newDailyHours): void
    {
        if ($oldDailyHours < 1 || $newDailyHours < 1 || $oldDailyHours === $newDailyHours) {
            return;
        }

        $contract->load(['contractType', 'leaveBalances']);

        if ($this->isExemptFromLeave($contract)) {
            return;
        }

        $ratio = $newDailyHours / $oldDailyHours;

        foreach ($contract->leaveBalances as $balance) {
            $used = (float) ($balance->used ?? 0);
            $left = (float) $balance->deserved - $used;

            $balance->update([
                'deserved' => round($used + $left * $ratio, 2),
                'amendment_offset' => round($used * (1 - $ratio) + (float) $balance->amendment_offset * $ratio, 2),
                // Free days from overtime keep their number of days when the working day changes.
                'overtime_credit' => round((float) $balance->overtime_credit * $ratio, 2),
            ]);
        }
    }

    /**
     * How a contract follows the one before it (R9–R11 of
     * docs/annual-leave-2027-tasks-ar.md): the previous contract, the days
     * with no contract between the previous one's end of accrual and this
     * one's start, and whether HR must choose carry or reset — a gap of more
     * than interruption_gap_days after a contract of the same year that still
     * has leave left. Works on an unsaved contract too.
     *
     * @return array{previous: ?Contract, gapDays: ?int, needsChoice: bool}
     */
    public function continuityWith(Contract $new): array
    {
        $none = ['previous' => null, 'gapDays' => null, 'needsChoice' => false];

        if (! $new->employee_id || ! $new->start_date) {
            return $none;
        }

        $previous = $this->previousContract($new);

        if (! $previous) {
            return $none;
        }

        $gapDays = $this->gapDays($previous, $new);

        return [
            'previous' => $previous,
            'gapDays' => $gapDays,
            'needsChoice' => $gapDays > $this->interruptionGapDays()
                && $this->sameYear($previous, $new)
                && $this->remainingDays($previous) > 0,
        ];
    }

    /**
     * What the preview explains a 2027 figure with: the calculator's result for
     * the contract's own months (service before it, the tier of each month)
     * and the days carried over from the contract it continues (R9). Null for
     * a contract priced the old way, or one that cannot be priced yet.
     *
     * @return array{result: EntitlementResult, carriedDays: float}|null
     */
    public function explainAnnual(Contract $contract): ?array
    {
        if (! $contract->employee_id || ! $contract->end_date || ! $this->usesNewRules($contract)) {
            return null;
        }

        $own = $this->servicePeriod($contract);

        if (! $own) {
            return null;
        }

        $result = AnnualEntitlementCalculator::fromConfig()
            ->price($this->allPeriods($contract, $own), $own, null, $this->annualTiers());

        $previous = $this->carriedFrom($contract);

        return [
            'result' => $result,
            'carriedDays' => $previous ? $this->remainingDays($previous) : 0.0,
        ];
    }

    /**
     * Set an existing balance to a freshly priced figure, keeping the
     * conversion an amendment made to it (zero for a balance never converted).
     */
    private function reprice(LeaveBalance $balance, int|float $hours): void
    {
        $balance->update(['deserved' => round($hours + (float) $balance->amendment_offset, 2)]);
    }

    /**
     * A draft has no schedule/pay to price a leave entitlement from yet, and
     * a service contract carries no leave clause in any real contract on
     * file — both are fully exempt, not even annual leave.
     */
    private function isExemptFromLeave(Contract $contract): bool
    {
        return (int) $contract->type === ContractTypeEnum::Draft
            || $contract->contractType->category === 'service';
    }

    /** ------------------------------------------------------------
     *  ANNUAL LEAVE FROM 2027 (R1–R17)
     * -------------------------------------------------------------*/

    /** Contracts starting on or after new_rules_from are priced by the calculator (R15). */
    private function usesNewRules(Contract $contract): bool
    {
        return $contract->start_date !== null
            && Carbon::parse($contract->start_date)->startOfDay()
                ->gte(Carbon::parse(config('leave.annual.new_rules_from', '2027-01-01'))->startOfDay());
    }

    /** The contract's annual entitlement in hours of its own working day (R8). */
    private function annualHours2027(Contract $contract): float
    {
        return round($this->annualDays2027($contract) * $contract->work_hour_per_day, 2);
    }

    /**
     * The contract's annual entitlement in days. Alone, it is the calculator's
     * price for its own months. Continuing a contract of the same year (a gap
     * of at most interruption_gap_days, or HR chose carry), it is what is
     * left of the previous one plus what the chain earns between the two ends,
     * so the month they share is priced once and rounded once (R9).
     */
    private function annualDays2027(Contract $contract): float
    {
        $own = $this->servicePeriod($contract);

        if (! $own) {
            return 0.0;
        }

        $tiers = $this->annualTiers();
        $calculator = AnnualEntitlementCalculator::fromConfig();
        $all = $this->allPeriods($contract, $own);

        $previous = $this->carriedFrom($contract);

        if (! $previous) {
            return $calculator->price($all, $own, null, $tiers)->days;
        }

        $chain = $this->chainEndingWith($previous);

        $withNew = $calculator->priceChain($all, [...$chain, $own], null, $tiers)->days;
        $withoutNew = $calculator->priceChain($all, $chain, null, $tiers)->days;

        return max(0.0, $this->remainingDays($previous) + $withNew - $withoutNew);
    }

    /** The tier table (R1), years of service => days. */
    private function annualTiers(): array
    {
        return AnnualLeaveRule::query()
            ->pluck('days', 'years_of_volunteering')
            ->mapWithKeys(fn ($days, $years) => [(int) $years => (int) $days])
            ->all();
    }

    /**
     * Every period that counts in seniority: the employee's other contracts
     * and this one (R2).
     *
     * @return list<ServicePeriod>
     */
    private function allPeriods(Contract $contract, ServicePeriod $own): array
    {
        return $this->otherContracts($contract)
            ->map(fn (Contract $c) => $this->servicePeriod($c))
            ->filter()
            ->values()
            ->push($own)
            ->all();
    }

    /**
     * The previous contract whose balance moves into this one, or null: none
     * moves from another year (R11), after an interruption HR did not choose
     * to carry over (R10), or from a contract with no balance of its own.
     */
    private function carriedFrom(Contract $contract): ?Contract
    {
        ['previous' => $previous, 'gapDays' => $gapDays] = $this->continuityWith($contract);

        if (! $previous || ! $this->continues($previous, $contract, $gapDays)) {
            return null;
        }

        return $previous;
    }

    private function continues(Contract $previous, Contract $next, int $gapDays): bool
    {
        if (! $this->sameYear($previous, $next) || $this->isExemptFromLeave($previous)) {
            return false;
        }

        return $gapDays <= $this->interruptionGapDays()
            || $next->getAttribute('leave_carry_over') === 'carry';
    }

    /**
     * The periods of the chain $last closes, earliest first: walk back while
     * each contract continues the one before it.
     *
     * @return list<ServicePeriod>
     */
    private function chainEndingWith(Contract $last): array
    {
        $chain = [];
        $seen = [];

        for ($current = $last; $current && ! isset($seen[$current->getKey()]); $current = $this->carriedFrom($current)) {
            $seen[$current->getKey()] = true;

            if ($period = $this->servicePeriod($current)) {
                array_unshift($chain, $period);
            }
        }

        return $chain;
    }

    /**
     * The contract before $new: of those that started earlier (drafts aside),
     * the one whose accrual ends last.
     */
    private function previousContract(Contract $new): ?Contract
    {
        $start = Carbon::parse($new->start_date)->startOfDay();

        return $this->otherContracts($new)
            ->filter(fn (Contract $c) => $c->start_date && Carbon::parse($c->start_date)->lt($start))
            ->filter(fn (Contract $c) => $this->servicePeriod($c) !== null)
            ->sortByDesc(fn (Contract $c) => $this->servicePeriod($c)->accrualEnd->timestamp)
            ->first();
    }

    /**
     * The employee's other contracts that count in seniority: every one but
     * drafts (R2).
     *
     * @return \Illuminate\Support\Collection<int, Contract>
     */
    private function otherContracts(Contract $contract)
    {
        return Contract::query()
            ->where('employee_id', $contract->employee_id)
            ->when($contract->getKey(), fn ($q) => $q->whereKeyNot($contract->getKey()))
            ->with([
                'contractType',
                'leaveBalances' => fn ($q) => $q->where('type_id', LeaveTypeCases::Annual),
            ])
            ->get()
            ->reject(fn (Contract $c) => (int) $c->type === ContractTypeEnum::Draft)
            ->values();
    }

    /** From the start to the earliest of notice, termination and end (R3); null without an end. */
    private function servicePeriod(Contract $contract): ?ServicePeriod
    {
        $ends = array_filter([
            $contract->getAttribute('leave_notice_at'),
            $contract->terminated_at,
            $contract->end_date,
        ], fn ($end) => $end !== null && $end !== '');

        if (! $contract->start_date || $ends === []) {
            return null;
        }

        return ServicePeriod::until(Carbon::parse($contract->start_date), ...array_values($ends));
    }

    /** Days with no contract between the previous accrual end and the new start; 0 when they meet or overlap. */
    private function gapDays(Contract $previous, Contract $new): int
    {
        $end = $this->servicePeriod($previous)->accrualEnd;
        $start = CarbonImmutable::parse($new->start_date)->startOfDay();

        return max(0, (int) round($end->diffInDays($start, false)) - 1);
    }

    private function sameYear(Contract $previous, Contract $new): bool
    {
        return $this->servicePeriod($previous)->accrualEnd->year === Carbon::parse($new->start_date)->year;
    }

    /**
     * What is left of a contract's annual balance in days of its own working
     * day: deserved + overtime_credit − used, never below zero (R9).
     */
    private function remainingDays(Contract $contract): float
    {
        $balance = $contract->relationLoaded('leaveBalances')
            ? $contract->leaveBalances->firstWhere('type_id', LeaveTypeCases::Annual)
            : $contract->leaveBalances()->where('type_id', LeaveTypeCases::Annual)->first();

        $dailyHours = $contract->work_hour_per_day;

        if (! $balance || $dailyHours < 1) {
            return 0.0;
        }

        $hours = (float) $balance->deserved + (float) $balance->overtime_credit - (float) $balance->used;

        return max(0.0, $hours / $dailyHours);
    }

    private function interruptionGapDays(): int
    {
        return (int) config('leave.annual.interruption_gap_days', 30);
    }

    /** ------------------------------------------------------------
     *  HELPER METHODS
     * -------------------------------------------------------------*/
    /**
     * Seniority is the employee's current one, measured from
     * Employee::serviceStartDate() — the stored joined_at, or the first
     * contract's start when no joining date has been recorded. For someone who
     * has left it stops at the end of their last contract.
     */
    private function getAnnualLeaveRule($employee): AnnualLeaveRule
    {
        return AnnualLeaveRule::where('years_of_volunteering', '<=', $employee->years_of_service)
            ->orderBy('days', 'desc')
            ->first()
            ?? AnnualLeaveRule::first();
    }

    /**
     * How a contract's annual leave continues from the contract before it in
     * the same calendar year (leave never rolls over from an earlier year),
     * as [carried-over hours, months still to price on this contract].
     *
     * An employee moved to another position keeps their place in the year:
     * the old contract was priced up to its own end, so its unused balance
     * moves across whole and only the months past that end are priced again.
     * A trial followed by its annual contract carries its unused balance too.
     * Someone who left and came back later only brings what they earned.
     */
    private function annualCarryOver($employee, $contract, AnnualLeaveRule $rule): array
    {
        $months = $contract->duration;

        if ($employee->allContracts->count() < 2) {
            return [0, $months];
        }

        // The contract that actually precedes this one. Ordering by end_date
        // alone would pick the *latest* contract even when it starts after
        // this one, which made two consecutive contracts carry leave over from
        // each other and inflate on every recalculation. A contract terminated
        // early ends on terminated_at — its end_date can lie well after the
        // successor's start (a position change mid-contract).
        $prevContract = $employee->allContracts()
            ->whereNot('id', $contract->id)
            ->whereRaw('COALESCE(terminated_at, end_date) <= ?', [$contract->start_date])
            ->with([
                'leaveBalances' => fn ($q) => $q->where('type_id', LeaveTypeCases::Annual),
                'contractType',
            ])
            ->orderByRaw('COALESCE(terminated_at, end_date) desc')
            ->first();

        if (! $prevContract || $this->isExemptFromLeave($prevContract)) {
            return [0, $months];
        }

        $prevEnd = $prevContract->terminated_at ?? $prevContract->end_date;

        if ($prevEnd->year !== $contract->start_date->year) {
            return [0, $months];
        }

        $prevBalance = $prevContract->leaveBalances->first();
        $prevDailyHours = $prevContract->work_hour_per_day;

        if (! $prevBalance || $prevDailyHours < 1) {
            return [0, $months];
        }

        $endedEarly = $prevContract->terminated_at && $prevContract->terminated_at < $prevContract->end_date;
        $forfeitedDays = 0;

        if ($endedEarly && $prevContract->terminated_at->diffInDays($contract->start_date) <= self::POSITION_CHANGE_GAP_DAYS) {
            $pricedUntil = $prevContract->end_date->max($contract->start_date);

            $months = $pricedUntil < $contract->end_date
                ? round($pricedUntil->diffInMonths($contract->end_date), 1)
                : 0;
        } elseif ($endedEarly) {
            // The previous balance was priced for its full term up front; the
            // months after the employee left were never worked.
            $forfeitedDays = round($prevContract->terminated_at->diffInMonths($prevContract->end_date) * $rule->day_per_month);
        }

        // Balances are stored in hours of each contract's own working day.
        $remainDays = max(0, ($prevBalance->deserved - $prevBalance->used) / $prevDailyHours - $forfeitedDays);

        // A previous contract that spans the new year only carries over what
        // was earned in this year.
        if ($prevContract->start_date->year !== $prevEnd->year) {
            $monthsInYear = round(Carbon::create($prevEnd->year, 1, 1)->diffInMonths($prevEnd));
            $remainDays = min($remainDays, $monthsInYear * $rule->day_per_month);
        }

        return [$remainDays * $contract->work_hour_per_day, $months];
    }

    private function calculateDeservedLeaves($duration, $annualMonths, $rule, $dailyWorkHours, $extra): array
    {
        $yearly = $annualMonths < 12
            ? (round($annualMonths * $rule->day_per_month) * $dailyWorkHours) + $extra
            : ($rule->days * $dailyWorkHours) + $extra;

        $sick = $unpaid = min($duration, 12) * $dailyWorkHours;

        return [$yearly, $sick, $unpaid];
    }

    private function createCommonLeaves($contract, $sick, $unpaid): void
    {
        foreach ([
            LeaveTypeCases::FullSick => $sick,
            LeaveTypeCases::HalfSick => $sick,
            LeaveTypeCases::Unpaid => $unpaid,
        ] as $type => $deserved) {
            LeaveBalance::create([
                'contract_id' => $contract->id,
                'type_id' => $type,
                'deserved' => $deserved,
            ]);
        }
    }

    private function updateCommonLeaves($contract, $sick, $unpaid): void
    {
        $updates = [
            LeaveTypeCases::FullSick => $sick,
            LeaveTypeCases::HalfSick => $sick,
            LeaveTypeCases::Unpaid => $unpaid,
        ];

        foreach ($updates as $type => $deserved) {
            $balance = $contract->leaveBalances->where('type_id', $type)->first();

            if ($balance) {
                $this->reprice($balance, $deserved);
            }
        }
    }

    private function createSpecificLeaves($employee, $contract, $leaveTypes, $dailyWorkHours): void
    {
        $allowedForAll = $leaveTypes->filter(fn ($t) => $t->allowed_gender === LeaveTypeEnum::GENDER_ANY &&
            $t->marital_status === LeaveTypeEnum::MARITAL_STATUS_ANY,
        );

        foreach ($allowedForAll as $type) {
            LeaveBalance::create([
                'contract_id' => $contract->id,
                'type_id' => $type->id,
                'deserved' => $type->base_days * $dailyWorkHours,
            ]);
        }

        if ($employee->marital_status === MaritalStatus::Single) {
            $this->createSingleLeaves($employee, $contract, $leaveTypes, $dailyWorkHours);
        } elseif ($employee->marital_status === MaritalStatus::Married) {
            $this->createMarriedLeaves($employee, $contract, $leaveTypes, $dailyWorkHours);
        }
    }

    private function updateSpecificLeaves($employee, $contract, $leaveTypes, $dailyWorkHours): void
    {
        if ($employee->marital_status === MaritalStatus::Single) {
            $this->updateSingleLeaves($employee, $contract, $leaveTypes, $dailyWorkHours);
        } elseif ($employee->marital_status === MaritalStatus::Married) {
            $this->updateMarriedLeaves($employee, $contract, $leaveTypes, $dailyWorkHours);
        }
    }

    private function createSingleLeaves($employee, $contract, $leaveTypes, $dailyWorkHours): void
    {
        $types = $leaveTypes->filter(fn ($t) => $t->marital_status === LeaveTypeEnum::MARITAL_STATUS_SINGLE);

        foreach ($types as $type) {
            if ($employee->gender === $type->allowed_gender || $type->allowed_gender === LeaveTypeEnum::GENDER_ANY) {
                LeaveBalance::create([
                    'contract_id' => $contract->id,
                    'type_id' => $type->id,
                    'deserved' => $type->base_days * $dailyWorkHours,
                ]);
            }
        }
    }

    private function updateSingleLeaves($employee, $contract, $leaveTypes, $dailyWorkHours): void
    {
        $types = $leaveTypes->filter(fn ($t) => $t->marital_status === LeaveTypeEnum::MARITAL_STATUS_SINGLE);

        $contract->leaveBalances
            ->whereIn('type_id', [LeaveTypeCases::MaternityFirst, LeaveTypeCases::MaternitySecond, LeaveTypeCases::Paternity])
            ->each(fn ($balance) => $balance->delete());

        foreach ($types as $type) {
            if ($employee->gender === $type->allowed_gender || $type->allowed_gender === LeaveTypeEnum::GENDER_ANY) {
                $balance = $contract->leaveBalances->where('type_id', $type->id)->first();
                if ($balance) {
                    $this->reprice($balance, $type->base_days * $dailyWorkHours);
                } else {
                    LeaveBalance::create([
                        'contract_id' => $contract->id,
                        'type_id' => $type->id,
                        'deserved' => $type->base_days * $dailyWorkHours,
                    ]);
                }
            }
        }
    }

    private function createMarriedLeaves($employee, $contract, $leaveTypes, $dailyWorkHours): void
    {
        $types = $leaveTypes->filter(fn ($t) => $t->marital_status === LeaveTypeEnum::MARITAL_STATUS_MARRIED &&
            $t->allowed_gender === $employee->gender,
        );
        foreach ($types as $type) {
            if ($employee->gender === Gender::Female && ! $employee->abilityToTakeLeave($type->id)) {
                LeaveBalance::create([
                    'contract_id' => $contract->id,
                    'type_id' => $type->id,
                    'deserved' => $type->base_days * $dailyWorkHours,
                ]);
            } elseif ($employee->gender === Gender::Male) {
                LeaveBalance::create([
                    'contract_id' => $contract->id,
                    'type_id' => $type->id,
                    'deserved' => $type->base_days * $dailyWorkHours,
                ]);
            }
        }
    }

    private function updateMarriedLeaves($employee, $contract, $leaveTypes, $dailyWorkHours): void
    {
        $contract->leaveBalances->where('type_id', LeaveTypeCases::Marriage)->first()?->delete();

        $types = $leaveTypes->filter(fn ($t) => $t->marital_status === LeaveTypeEnum::MARITAL_STATUS_MARRIED &&
            $t->allowed_gender === $employee->gender,
        );

        foreach ($types as $type) {
            $balance = $contract->leaveBalances->where('type_id', $type->id)->first();
            $deserved = $type->base_days * $dailyWorkHours;

            if ($employee->gender === Gender::Female && ! $employee->abilityToTakeLeave($type->id)) {
                $balance
                    ? $this->reprice($balance, $deserved)
                    : LeaveBalance::create(['contract_id' => $contract->id, 'type_id' => $type->id, 'deserved' => $deserved]);
            } elseif ($employee->gender === Gender::Male) {
                $balance
                    ? $this->reprice($balance, $deserved)
                    : LeaveBalance::create(['contract_id' => $contract->id, 'type_id' => $type->id, 'deserved' => $deserved]);
            }
        }
    }
}
