<?php

namespace App\Services\Leave;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Annual leave for contracts starting from 2027 (docs/annual-leave-2027-tasks-ar.md,
 * rules R4–R7 and R9), the way HR's spreadsheet computes it:
 *
 * - every calendar month with at least one day under any contract is one
 *   service month, counted once however many contracts touch it (R4);
 * - a month earns the tier of floor(service months before it ÷ 12) years,
 *   so the higher tier starts in the anniversary month itself (R5);
 * - a month's share is that tier ÷ 12: the start month in full, the month
 *   accrual ends in by the days served from its 1st to the end (R6);
 * - the shares are summed exactly and rounded once, half up, to the
 *   rounding step (R7).
 *
 * Pure arithmetic: the tiers ([years => days]) and the periods are passed in,
 * nothing is read from the database.
 */
final class AnnualEntitlementCalculator
{
    /**
     * A common denominator for every monthly share: lcm(12 × 28, 12 × 29,
     * 12 × 30, 12 × 31). Each share tier × served ÷ (12 × month days) is a
     * whole number of these units, so the sum carries no rounding drift.
     */
    private const UNITS_PER_DAY = 4_530_960;

    private readonly int $stepsPerDay;

    /**
     * @param  float  $roundingStep  a fraction of a day whose inverse is whole (0.5, 0.25, 1)
     */
    public function __construct(float $roundingStep = 0.5)
    {
        $steps = $roundingStep > 0 ? 1 / $roundingStep : 0;

        if ($steps < 1 || abs($steps - round($steps)) > 1e-9) {
            throw new InvalidArgumentException("The rounding step must divide a day evenly, {$roundingStep} given.");
        }

        $this->stepsPerDay = (int) round($steps);
    }

    /** The calculator with the rounding step from config('leave.annual.rounding_step'), 0.5 by default. */
    public static function fromConfig(): self
    {
        return new self((float) (config('leave.annual.rounding_step') ?? 0.5));
    }

    /**
     * Distinct service months before $month (R4): months with no contract,
     * a gap, are not counted.
     *
     * @param  array<ServicePeriod>  $periods
     */
    public function serviceMonthsBefore(array $periods, CarbonImmutable $month): int
    {
        return $this->countBefore($this->serviceMonths($periods), $month->format('Y-m'));
    }

    /**
     * The tier for a month with $serviceMonths service months before it (R5):
     * the row with the most years not above floor($serviceMonths ÷ 12), like
     * the spreadsheet's LOOKUP. Below the first row, the first row.
     *
     * @param  array<int, int>  $tiers  years of service => days a year
     */
    public function tierFor(int $serviceMonths, array $tiers): int
    {
        if ($tiers === []) {
            throw new InvalidArgumentException('No annual leave tiers given.');
        }

        ksort($tiers);
        $years = intdiv(max(0, $serviceMonths), 12);
        $days = reset($tiers);

        foreach ($tiers as $fromYears => $tierDays) {
            if ($fromYears <= $years) {
                $days = $tierDays;
            }
        }

        return (int) $days;
    }

    /**
     * The leave $priced earns in its months of $year (R5–R7), with seniority
     * counted over $allPeriods (the priced period's own months included).
     * A null $year prices all of the period's months, for a contract that
     * runs across two years (assumption A1).
     *
     * @param  array<ServicePeriod>  $allPeriods
     * @param  array<int, int>  $tiers  years of service => days a year
     */
    public function price(array $allPeriods, ServicePeriod $priced, ?int $year, array $tiers): EntitlementResult
    {
        return $this->priceChain($allPeriods, [$priced], $year, $tiers);
    }

    /**
     * The leave a chain of contracts earns in $year, priced as one stretch of
     * service (R9): the months of all its contracts are joined, a month two of
     * them share is priced once on the days either covered, and the total is
     * rounded once.
     *
     * @param  array<ServicePeriod>  $allPeriods
     * @param  array<ServicePeriod>  $chain
     * @param  array<int, int>  $tiers  years of service => days a year
     */
    public function priceChain(array $allPeriods, array $chain, ?int $year, array $tiers): EntitlementResult
    {
        $this->assertPeriods($allPeriods);
        $this->assertPeriods($chain);

        $seniority = $this->serviceMonths([...$allPeriods, ...$chain]);
        $served = $this->servedDays($chain, $year);

        $units = 0;
        $months = [];

        foreach ($served as $ym => $servedDays) {
            $monthDays = CarbonImmutable::createFromFormat('!Y-m', $ym)->daysInMonth;
            $tierDays = $this->tierFor($this->countBefore($seniority, $ym), $tiers);

            $units += $tierDays * $servedDays * intdiv(self::UNITS_PER_DAY, 12 * $monthDays);
            $months[] = [
                'month' => $ym,
                'tierDays' => $tierDays,
                'servedDays' => $servedDays,
                'monthDays' => $monthDays,
                'share' => (float) ($tierDays * $servedDays / (12 * $monthDays)),
            ];
        }

        $firstMonth = array_key_first($served)
            ?? ($year !== null ? sprintf('%04d-01', $year) : null);

        return new EntitlementResult(
            days: $this->round($units),
            rawDays: (float) ($units / self::UNITS_PER_DAY),
            months: $months,
            serviceMonthsBefore: $firstMonth !== null ? $this->countBefore($seniority, $firstMonth) : 0,
        );
    }

    /**
     * Days served in each month of the chain within $year ('Y-m' => days), in
     * order. The start month counts from its 1st, so every period covers a
     * month from day 1 to its accrual end or the month's last day, and the
     * days two periods share in a month are the larger of the two.
     *
     * @param  array<ServicePeriod>  $chain
     * @return array<string, int>
     */
    private function servedDays(array $chain, ?int $year): array
    {
        $served = [];

        foreach ($chain as $period) {
            foreach ($this->monthsOf($period) as $month) {
                if ($year !== null && $month->year !== $year) {
                    continue;
                }

                $lastDay = $month->isSameMonth($period->accrualEnd)
                    ? $period->accrualEnd->day
                    : $month->daysInMonth;

                $ym = $month->format('Y-m');
                $served[$ym] = max($served[$ym] ?? 0, $lastDay);
            }
        }

        ksort($served);

        return $served;
    }

    /**
     * Every calendar month with at least one day of service, as a sorted set.
     *
     * @param  array<ServicePeriod>  $periods
     * @return list<string>
     */
    private function serviceMonths(array $periods): array
    {
        $this->assertPeriods($periods);

        $months = [];

        foreach ($periods as $period) {
            foreach ($this->monthsOf($period) as $month) {
                $months[$month->format('Y-m')] = true;
            }
        }

        ksort($months);

        return array_keys($months);
    }

    /**
     * @param  list<string>  $months  sorted 'Y-m' keys
     */
    private function countBefore(array $months, string $ym): int
    {
        $count = 0;

        foreach ($months as $month) {
            if ($month >= $ym) {
                break;
            }

            $count++;
        }

        return $count;
    }

    /**
     * The first day of each month the period touches.
     *
     * @return iterable<CarbonImmutable>
     */
    private function monthsOf(ServicePeriod $period): iterable
    {
        if ($period->isEmpty()) {
            return;
        }

        $last = $period->accrualEnd->startOfMonth();

        for ($month = $period->start->startOfMonth(); $month->lte($last); $month = $month->addMonthNoOverflow()) {
            yield $month;
        }
    }

    /**
     * Units to days, rounded once to the step with halves going up: for a
     * half-day step x.25 becomes x.5 and x.75 becomes x+1, as the
     * spreadsheet's ROUND(x*2,0)/2.
     */
    private function round(int $units): float
    {
        $steps = intdiv(2 * $this->stepsPerDay * $units + self::UNITS_PER_DAY, 2 * self::UNITS_PER_DAY);

        return $steps / $this->stepsPerDay;
    }

    private function assertPeriods(array $periods): void
    {
        foreach ($periods as $period) {
            if (! $period instanceof ServicePeriod) {
                throw new InvalidArgumentException('Expected '.ServicePeriod::class.', got '.get_debug_type($period).'.');
            }
        }
    }
}
