<?php

namespace App\Console\Commands;

use App\Enums\ContractType as ContractTypeEnum;
use App\Enums\LeaveTypeCases;
use App\Exports\AnnualLeave2027ComparisonExport;
use App\Models\AnnualLeaveRule;
use App\Models\Contract;
use App\Services\Leave\AnnualEntitlementCalculator;
use App\Services\Leave\ServicePeriod;
use App\Services\LeaveBalanceService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

/**
 * The comparison HR reviews before the 2027 rules are applied (L5 of
 * docs/annual-leave-2027-tasks-ar.md): for every contract starting from
 * leave.annual.new_rules_from, the annual balance on file against the one
 * leaves:recalculate --new-rules would write.
 *
 * The new figure comes from the real LeaveBalanceService::update(), run
 * oldest first inside one transaction that is always rolled back, so the
 * report shows exactly what an apply writes and the database is left as it
 * was. No pay figure is read or written.
 */
class CompareAnnualLeave2027 extends Command
{
    protected $signature = 'leaves:compare-2027
        {--output= : Path on the local disk for the Excel file (default reports/annual-leave-2027-comparison-<timestamp>.xlsx)}';

    protected $description = 'Write an Excel comparison of current annual leave balances against the 2027 rules, without changing anything.';

    public function handle(LeaveBalanceService $service): int
    {
        $from = Carbon::parse(config('leave.annual.new_rules_from', '2027-01-01'))->toDateString();

        $contracts = Contract::query()
            ->has('leaveBalances')
            ->whereDate('start_date', '>=', $from)
            ->with(['employee.city', 'contractType', 'leaveBalances'])
            ->orderBy('employee_id')->orderBy('start_date')->orderBy('id')
            ->get()
            ->reject(fn (Contract $c) => (int) $c->type === ContractTypeEnum::Draft)
            ->values();

        // Read before anything is repriced.
        $current = $contracts->mapWithKeys(fn (Contract $c) => [$c->id => $this->annualHours($c)]);

        $tiers = AnnualLeaveRule::query()
            ->pluck('days', 'years_of_volunteering')
            ->mapWithKeys(fn ($days, $years) => [(int) $years => (int) $days])
            ->all();

        if ($tiers === []) {
            $this->error('No annual leave tiers. Run: php artisan db:seed --class=AnnualLeaveRuleSeeder');

            return self::FAILURE;
        }

        $calculator = AnnualEntitlementCalculator::fromConfig();
        $rows = [];
        $failures = [];

        DB::beginTransaction();

        try {
            foreach ($contracts as $contract) {
                try {
                    // Read the continuity before this contract is repriced:
                    // its predecessor already carries its new figure.
                    $continuity = $service->continuityWith($contract);
                    $carried = $this->carriedDays($continuity, $contract);

                    $service->update($contract);
                    $new = $this->annualHours($contract->fresh('leaveBalances'));
                } catch (Throwable $e) {
                    $failures[] = [$contract->id, $contract->employee?->name ?? '—', $e->getMessage()];

                    continue;
                }

                $rows[] = $this->row($contract, $current[$contract->id], $new, $continuity, $carried, $calculator, $tiers);
            }
        } finally {
            DB::rollBack();
        }

        $path = $this->option('output')
            ?: 'reports/annual-leave-2027-comparison-'.now()->format('Ymd-His').'.xlsx';

        Excel::store(new AnnualLeave2027ComparisonExport($rows), $path);

        $this->info(sprintf('%d contract(s) compared. Nothing was written to the database.', count($rows)));
        $this->info("Report: storage/app/{$path}");

        if ($failures) {
            $this->warn(count($failures).' contract(s) could not be priced:');
            $this->table(['Contract', 'Employee', 'Reason'], $failures);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  array{previous: ?Contract, gapDays: ?int, needsChoice: bool}  $continuity
     * @param  array<int, int>  $tiers
     * @return array<int, mixed>
     */
    private function row(
        Contract $contract,
        ?float $currentHours,
        ?float $newHours,
        array $continuity,
        ?float $carried,
        AnnualEntitlementCalculator $calculator,
        array $tiers,
    ): array {
        $employee = $contract->employee;
        $hoursPerDay = max(1, $contract->work_hour_per_day);

        $currentDays = $currentHours === null ? null : round($currentHours / $hoursPerDay, 2);
        $newDays = $newHours === null ? null : round($newHours / $hoursPerDay, 2);

        $history = $employee->allContracts()->with('contractType')->get()
            ->reject(fn (Contract $c) => (int) $c->type === ContractTypeEnum::Draft);

        $periods = $history->map(fn (Contract $c) => $this->period($c))->filter()->values()->all();
        $own = $this->period($contract);
        $priced = $own ? $calculator->price($periods, $own, null, $tiers) : null;

        return [
            $employee?->id,
            $employee?->name,
            $employee?->city?->name,
            $contract->id,
            $contract->contractType?->name,
            $contract->start_date?->toDateString(),
            $contract->end_date?->toDateString(),
            $currentDays,
            $newDays,
            $currentDays !== null && $newDays !== null ? round($newDays - $currentDays, 2) : null,
            $priced ? $this->tierLabel($priced->months) : null,
            $priced?->serviceMonthsBefore,
            $carried,
            $this->continuityLabel($continuity, $contract),
            $continuity['gapDays'],
            implode(' | ', $this->notes($contract, $history, $continuity)),
        ];
    }

    /** "18", or "14 → 18" when the tier changes inside the contract. */
    private function tierLabel(array $months): ?string
    {
        $tiers = array_values(array_unique(array_column($months, 'tierDays')));

        return $tiers === [] ? null : implode(' → ', $tiers);
    }

    /**
     * none: no previous contract to continue, or one of another year (R11).
     * chain: a gap of at most interruption_gap_days (R9). carry / reset: HR's
     * choice after a longer gap (R10); undecided when it was never made.
     */
    private function continuityLabel(array $continuity, Contract $contract): string
    {
        $previous = $continuity['previous'];

        if (! $previous || ! $this->sameYear($previous, $contract)) {
            return 'none';
        }

        if ($continuity['gapDays'] <= (int) config('leave.annual.interruption_gap_days', 30)) {
            return 'chain';
        }

        return $contract->getAttribute('leave_carry_over') ?: 'undecided';
    }

    /** What is left of the previous contract and moves across, in days; null when nothing moves. */
    private function carriedDays(array $continuity, Contract $contract): ?float
    {
        if (! in_array($this->continuityLabel($continuity, $contract), ['chain', 'carry'], true)) {
            return null;
        }

        $previous = $continuity['previous'];
        $balance = $previous->leaveBalances()->where('type_id', LeaveTypeCases::Annual)->first();

        if (! $balance || $previous->work_hour_per_day < 1) {
            return 0.0;
        }

        $left = (float) $balance->deserved + (float) $balance->overtime_credit - (float) $balance->used;

        return round(max(0.0, $left / $previous->work_hour_per_day), 2);
    }

    /**
     * @param  Collection<int, Contract>  $history
     * @return list<string>
     */
    private function notes(Contract $contract, Collection $history, array $continuity): array
    {
        $notes = [];
        $employee = $contract->employee;
        $firstStart = $history->min(fn (Contract $c) => $c->start_date?->toDateString());

        // R16: the new rules count from the first contract, never joined_at.
        if ($employee?->joined_at && $firstStart && $employee->joined_at->toDateString() !== $firstStart) {
            $notes[] = "joined_at {$employee->joined_at->toDateString()} differs from first contract start {$firstStart}";
        }

        if ($continuity['needsChoice'] && ! $contract->getAttribute('leave_carry_over')) {
            $notes[] = "gap of {$continuity['gapDays']} days needs HR's carry/reset decision";
        }

        // A2: service contracts count in seniority until HR decides otherwise.
        if ($history->contains(fn (Contract $c) => $c->contractType?->category === 'service')) {
            $notes[] = 'seniority includes a service contract (assumption A2)';
        }

        return $notes;
    }

    private function period(Contract $contract): ?ServicePeriod
    {
        $ends = array_values(array_filter([
            $contract->getAttribute('leave_notice_at'),
            $contract->terminated_at,
            $contract->end_date,
        ], fn ($end) => $end !== null && $end !== ''));

        if (! $contract->start_date || $ends === []) {
            return null;
        }

        return ServicePeriod::until($contract->start_date, ...$ends);
    }

    private function sameYear(Contract $previous, Contract $contract): bool
    {
        $end = $this->period($previous)?->accrualEnd;

        return $end !== null && $end->year === $contract->start_date->year;
    }

    private function annualHours(Contract $contract): ?float
    {
        $deserved = $contract->leaveBalances->firstWhere('type_id', LeaveTypeCases::Annual)?->deserved;

        return $deserved === null ? null : (float) $deserved;
    }
}
