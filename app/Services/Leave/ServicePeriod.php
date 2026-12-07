<?php

namespace App\Services\Leave;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * One stretch of service that earns annual leave: a contract from its start
 * to the end of its accrual (both days included).
 *
 * The end of accrual is the earliest of the notice date, the termination date
 * and the contract's end date (R3); {@see self::until()} picks it.
 */
final readonly class ServicePeriod
{
    public CarbonImmutable $start;

    public CarbonImmutable $accrualEnd;

    public function __construct(CarbonImmutable $start, CarbonImmutable $accrualEnd)
    {
        $this->start = $start->startOfDay();
        $this->accrualEnd = $accrualEnd->startOfDay();
    }

    /**
     * A period from $start to the earliest of the given ends; null ends are
     * skipped, so a contract's notice, termination and end dates can be
     * passed as they are.
     */
    public static function until(DateTimeInterface|string $start, DateTimeInterface|string|null ...$ends): self
    {
        $ends = array_map(
            fn (DateTimeInterface|string $end) => CarbonImmutable::parse($end),
            array_values(array_filter($ends, fn ($end) => $end !== null && $end !== '')),
        );

        if ($ends === []) {
            throw new InvalidArgumentException('A service period needs at least one end date.');
        }

        return new self(CarbonImmutable::parse($start), min($ends));
    }

    /** True when accrual ends before the period starts (no day served). */
    public function isEmpty(): bool
    {
        return $this->accrualEnd->lt($this->start);
    }
}
