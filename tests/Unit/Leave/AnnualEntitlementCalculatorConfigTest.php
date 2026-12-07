<?php

namespace Tests\Unit\Leave;

use App\Services\Leave\AnnualEntitlementCalculator;
use App\Services\Leave\ServicePeriod;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class AnnualEntitlementCalculatorConfigTest extends TestCase
{
    public function test_the_rounding_step_comes_from_config(): void
    {
        // E4's 17.33 days: 17.5 by half days, 17.25 by quarters.
        $periods = [
            new ServicePeriod(CarbonImmutable::parse('2024-03-20'), CarbonImmutable::parse('2026-12-31')),
            $contract = new ServicePeriod(CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-12-31')),
        ];
        $tiers = [0 => 12, 2 => 14, 3 => 18];

        config()->set('leave.annual.rounding_step', null);
        $this->assertSame(17.5, AnnualEntitlementCalculator::fromConfig()->price($periods, $contract, 2027, $tiers)->days);

        config()->set('leave.annual.rounding_step', 0.25);
        $this->assertSame(17.25, AnnualEntitlementCalculator::fromConfig()->price($periods, $contract, 2027, $tiers)->days);
    }
}
