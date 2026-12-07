<?php

namespace App\Services\Leave;

/**
 * The annual leave earned by a contract (or a chain of contracts) in a year.
 */
final readonly class EntitlementResult
{
    /**
     * @param  float  $days  the entitlement, rounded once to the rounding step (R7)
     * @param  float  $rawDays  the exact sum of the monthly shares, before rounding
     * @param  list<array{month: string, tierDays: int, servedDays: int, monthDays: int, share: float}>  $months
     *                                                                                                            one row per priced month ('Y-m'), in order
     * @param  int  $serviceMonthsBefore  service months before the first priced month (R4)
     */
    public function __construct(
        public float $days,
        public float $rawDays,
        public array $months,
        public int $serviceMonthsBefore,
    ) {}
}
