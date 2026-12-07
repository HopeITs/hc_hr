<?php

namespace Tests\Unit\Leave;

use App\Services\Leave\AnnualEntitlementCalculator;
use App\Services\Leave\ServicePeriod;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Rules R4–R7 and R9 and examples E1–E8, E10 and E13 of
 * docs/annual-leave-2027-tasks-ar.md. Every date is explicit: nothing here
 * reads the clock.
 */
class AnnualEntitlementCalculatorTest extends TestCase
{
    /** Table R1: years of service => days a year. */
    private const TIERS = [0 => 12, 2 => 14, 3 => 18, 5 => 20, 6 => 22, 7 => 24, 8 => 26, 9 => 28, 10 => 30];

    private AnnualEntitlementCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calculator = new AnnualEntitlementCalculator;
    }

    /**
     * E1–E4: continuous service up to a 2027 annual contract, which the
     * spreadsheet prices month by month.
     */
    #[DataProvider('continuousService')]
    public function test_continuous_service_prices_2027_like_the_spreadsheet(string $joined, float $expected, float $raw): void
    {
        $contract = $this->period('2027-01-01', '2027-12-31');

        $result = $this->calculator->price([$this->period($joined, '2026-12-31'), $contract], $contract, 2027, self::TIERS);

        $this->assertSame($expected, $result->days);
        $this->assertEqualsWithDelta($raw, $result->rawDays, 1e-9);
        $this->assertCount(12, $result->months);
    }

    public static function continuousService(): array
    {
        return [
            'E1 joined 2025-01-01' => ['2025-01-01', 14.0, 14.0],
            'E2 joined 2022-08-01: 7 × 18 + 5 × 20' => ['2022-08-01', 19.0, 226 / 12],
            'E3 joined 2020-07-14: 6 × 22 + 6 × 24' => ['2020-07-14', 23.0, 23.0],
            'E4 joined 2024-03-20: 2 × 14 + 10 × 18' => ['2024-03-20', 17.5, 208 / 12],
        ];
    }

    public function test_e2_the_higher_tier_starts_in_the_anniversary_month(): void
    {
        $contract = $this->period('2027-01-01', '2027-12-31');

        $result = $this->calculator->price([$this->period('2022-08-01', '2026-12-31')], $contract, 2027, self::TIERS);

        $tiers = array_column($result->months, 'tierDays', 'month');
        $this->assertSame(18, $tiers['2027-07']);
        $this->assertSame(20, $tiers['2027-08']);
        $this->assertSame(53, $result->serviceMonthsBefore);
    }

    public function test_the_month_someone_starts_in_counts_whatever_the_day(): void
    {
        // Joined 2025-06-30: June 2025 is a service month, so June 2027 is the
        // 25th and the 2-year tier (14) starts there, not in July.
        $result = $this->calculator->price(
            [$this->period('2025-06-30', '2026-12-31')],
            $this->period('2027-01-01', '2027-12-31'),
            2027,
            self::TIERS,
        );

        $tiers = array_column($result->months, 'tierDays', 'month');
        $this->assertSame(12, $tiers['2027-05']);
        $this->assertSame(14, $tiers['2027-06']);
        // (5 × 12 + 7 × 14) ÷ 12 = 13.17 → 13
        $this->assertSame(13.0, $result->days);
    }

    public function test_a_contract_starting_mid_month_earns_that_month_in_full(): void
    {
        $result = $this->calculator->price([], $this->period('2027-03-16', '2027-12-31'), 2027, self::TIERS);

        $this->assertSame(['month' => '2027-03', 'tierDays' => 12, 'servedDays' => 31, 'monthDays' => 31, 'share' => 1.0], $result->months[0]);
        $this->assertSame(10.0, $result->days);
    }

    /**
     * E5, E6, E13: accrual stops at the notice date; the month it falls in is
     * shared by its real number of days.
     */
    #[DataProvider('notice')]
    public function test_accrual_stops_at_the_notice_date(string $noticeAt, float $expected, int $servedDays, int $monthDays): void
    {
        $contract = ServicePeriod::until('2027-01-01', $noticeAt, null, '2027-12-31');

        $result = $this->calculator->price([$this->period('2020-01-01', '2026-12-31'), $contract], $contract, 2027, self::TIERS);

        $this->assertSame($expected, $result->days);
        $last = $result->months[array_key_last($result->months)];
        $this->assertSame(24, $last['tierDays']);
        $this->assertSame($servedDays, $last['servedDays']);
        $this->assertSame($monthDays, $last['monthDays']);
    }

    public static function notice(): array
    {
        return [
            'E5 notice 2027-09-15: 8 × 2 + 2 × 15 ÷ 30' => ['2027-09-15', 17.0, 15, 30],
            'E6 notice 2027-07-15: 6 × 2 + 2 × 15 ÷ 31 = 12.97' => ['2027-07-15', 13.0, 15, 31],
            'E13 notice 2027-06-15: 5 × 2 + 2 × 15 ÷ 30' => ['2027-06-15', 11.0, 15, 30],
        ];
    }

    public function test_e7_a_return_after_years_away_keeps_the_service_before(): void
    {
        $old = $this->period('2021-01-01', '2023-12-31');
        $new = $this->period('2027-01-01', '2027-12-31');

        $result = $this->calculator->price([$old, $new], $new, 2027, self::TIERS);

        $this->assertSame(36, $result->serviceMonthsBefore);
        $this->assertSame([18], array_values(array_unique(array_column($result->months, 'tierDays'))));
        $this->assertSame(18.0, $result->days);
    }

    public function test_e8_the_months_of_a_gap_are_not_service(): void
    {
        $periods = [
            $this->period('2022-01-01', '2023-06-30'),
            $this->period('2025-07-01', '2026-12-31'),
            $contract = $this->period('2027-01-01', '2027-12-31'),
        ];

        $this->assertSame(36, $this->calculator->serviceMonthsBefore($periods, CarbonImmutable::parse('2027-01-01')));

        $result = $this->calculator->price($periods, $contract, 2027, self::TIERS);

        // Counting the 24 months away would reach the 5-year tier (20).
        $this->assertSame(18, $this->calculator->tierFor(47, self::TIERS));
        $this->assertSame(18.0, $result->days);
    }

    public function test_overlapping_contracts_count_a_month_once(): void
    {
        // Two positions held together from March to June 2026.
        $periods = [
            $this->period('2026-01-01', '2026-06-30'),
            $this->period('2026-03-01', '2026-12-31'),
        ];

        $this->assertSame(12, $this->calculator->serviceMonthsBefore($periods, CarbonImmutable::parse('2027-01-01')));
        $this->assertSame(6, $this->calculator->serviceMonthsBefore($periods, CarbonImmutable::parse('2026-07-20')));

        $chain = $this->calculator->priceChain([], $periods, 2026, self::TIERS);

        $this->assertCount(12, $chain->months);
        $this->assertSame(12.0, $chain->days);
    }

    public function test_e10_a_trial_ended_early_then_annual_prices_march_once(): void
    {
        $trial = ServicePeriod::until('2027-01-01', null, '2027-03-15', '2027-03-31');
        $annual = $this->period('2027-03-16', '2027-12-31');

        $previous = $this->calculator->price([$trial, $annual], $trial, 2027, self::TIERS);
        $chain = $this->calculator->priceChain([$trial, $annual], [$trial, $annual], 2027, self::TIERS);

        // 1 + 1 + 15 ÷ 31 = 2.48 → 2.5
        $this->assertSame(2.5, $previous->days);
        $this->assertSame(12.0, $chain->days);
        $this->assertCount(12, $chain->months);
        $this->assertSame(31, array_column($chain->months, 'servedDays', 'month')['2027-03']);
    }

    public function test_e9_a_full_trial_then_annual_chains_without_a_double_month(): void
    {
        $trial = $this->period('2027-01-01', '2027-03-31');
        $annual = $this->period('2027-04-01', '2027-12-31');

        $previous = $this->calculator->price([$trial], $trial, 2027, self::TIERS)->days;
        $chain = $this->calculator->priceChain([], [$trial, $annual], 2027, self::TIERS)->days;

        $this->assertSame(3.0, $previous);
        $this->assertSame(12.0, $chain);
        // R9 with one day used on the trial: carried 2 + (12 − 3)
        $this->assertSame(11.0, ($previous - 1) + ($chain - $previous));
    }

    public function test_a_month_left_and_rejoined_within_the_chain_is_not_doubled(): void
    {
        // Left on 10 May, back on 20 May: May is one service month, priced in full once.
        $chain = [$this->period('2027-01-01', '2027-05-10'), $this->period('2027-05-20', '2027-12-31')];

        $result = $this->calculator->priceChain([], $chain, 2027, self::TIERS);

        $this->assertSame(12.0, $result->days);
        $this->assertSame(5, $this->calculator->serviceMonthsBefore($chain, CarbonImmutable::parse('2027-06-01')));
    }

    /**
     * R7: one rounding, to the nearest half day, quarters going up.
     * February 2027 has 28 days, so 7 days of it are exactly a quarter of a
     * 12-day tier's month.
     */
    #[DataProvider('quarters')]
    public function test_quarters_round_up_to_the_half_day(string $accrualEnd, float $raw, float $expected): void
    {
        $result = $this->calculator->price([], $this->period('2027-01-01', $accrualEnd), 2027, self::TIERS);

        $this->assertEqualsWithDelta($raw, $result->rawDays, 1e-12);
        $this->assertSame($expected, $result->days);
    }

    public static function quarters(): array
    {
        return [
            'x.25 → x.5' => ['2027-02-07', 1.25, 1.5],
            'x.75 → x+1' => ['2027-02-21', 1.75, 2.0],
            'just under a quarter → x' => ['2027-02-06', 1 + 6 / 28, 1.0],
            'a half stays' => ['2027-02-14', 1.5, 1.5],
        ];
    }

    public function test_the_sum_is_rounded_once_not_month_by_month(): void
    {
        // Two part months in one chain: February (7 of 28 days = 0.25) and
        // April (10 of 30 = 0.33). Rounded month by month they would make
        // 0.5 + 0.5 and a total of 3; rounded once, 2.58 is 2.5.
        $chain = [$this->period('2027-01-01', '2027-02-07'), $this->period('2027-03-01', '2027-04-10')];

        $result = $this->calculator->priceChain([], $chain, 2027, self::TIERS);

        $this->assertEqualsWithDelta(2 + 7 / 28 + 10 / 30, $result->rawDays, 1e-12);
        $this->assertSame(2.5, $result->days);
    }

    public function test_a_coarser_step_rounds_to_whole_days(): void
    {
        $calculator = new AnnualEntitlementCalculator(1);
        $contract = $this->period('2027-01-01', '2027-12-31');

        $this->assertSame(17.0, $calculator->price([$this->period('2024-03-20', '2026-12-31')], $contract, 2027, self::TIERS)->days);
    }

    public function test_a_step_that_does_not_divide_a_day_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AnnualEntitlementCalculator(0.3);
    }

    public function test_only_the_months_of_the_priced_year_are_priced(): void
    {
        $contract = $this->period('2027-07-01', '2028-06-30');

        $in2027 = $this->calculator->price([], $contract, 2027, self::TIERS);
        $whole = $this->calculator->price([], $contract, null, self::TIERS);

        $this->assertSame(6.0, $in2027->days);
        $this->assertSame('2027-12', $in2027->months[array_key_last($in2027->months)]['month']);
        $this->assertCount(12, $whole->months);
        $this->assertSame(12.0, $whole->days);
    }

    public function test_seniority_counts_the_priced_contract_s_own_earlier_months(): void
    {
        // Joined 2026-01-01 on a contract running into 2027: by January 2027
        // there are 12 months behind, still the first tier; 2028 would differ.
        $contract = $this->period('2026-01-01', '2027-12-31');

        $result = $this->calculator->price([], $contract, 2027, self::TIERS);

        $this->assertSame(12, $result->serviceMonthsBefore);
        $this->assertSame(12.0, $result->days);
    }

    public function test_a_notice_before_the_start_earns_nothing(): void
    {
        $contract = ServicePeriod::until('2027-03-01', '2027-02-20', null, '2027-12-31');

        $result = $this->calculator->price([$this->period('2024-01-01', '2026-12-31')], $contract, 2027, self::TIERS);

        $this->assertTrue($contract->isEmpty());
        $this->assertSame(0.0, $result->days);
        $this->assertSame([], $result->months);
        $this->assertSame(36, $result->serviceMonthsBefore);
    }

    #[DataProvider('tierLookup')]
    public function test_the_tier_is_the_last_row_not_above_the_years_served(int $serviceMonths, int $expected): void
    {
        $this->assertSame($expected, $this->calculator->tierFor($serviceMonths, self::TIERS));
    }

    public static function tierLookup(): array
    {
        return [
            'first year' => [0, 12],
            'eleven months' => [11, 12],
            'one year still the first row' => [23, 12],
            'two years' => [24, 14],
            'three years' => [36, 18],
            'the fourth year stays at 18' => [59, 18],
            'five years' => [60, 20],
            'ten years' => [120, 30],
            'past the table' => [300, 30],
        ];
    }

    public function test_the_tiers_may_come_in_any_order(): void
    {
        $this->assertSame(18, $this->calculator->tierFor(40, array_reverse(self::TIERS, true)));
        $this->assertSame(10, $this->calculator->tierFor(0, [1 => 15, 3 => 20, 0 => 10]));
    }

    public function test_no_tiers_is_an_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->calculator->tierFor(12, []);
    }

    public function test_the_end_of_a_period_is_the_earliest_given(): void
    {
        $period = ServicePeriod::until('2027-01-01', null, '2027-08-31', '2027-12-31');

        $this->assertSame('2027-08-31', $period->accrualEnd->toDateString());
        $this->assertSame('2027-05-15', ServicePeriod::until('2027-01-01', '2027-05-15', '2027-08-31', '2027-12-31')->accrualEnd->toDateString());
    }

    public function test_a_period_needs_an_end(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ServicePeriod::until('2027-01-01', null, null);
    }

    public function test_anything_but_periods_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->calculator->price(['2027-01-01'], $this->period('2027-01-01', '2027-12-31'), 2027, self::TIERS);
    }

    public function test_pricing_twice_gives_the_same_numbers(): void
    {
        $periods = [$this->period('2022-08-01', '2026-12-31'), $contract = $this->period('2027-01-01', '2027-12-31')];

        $this->assertEquals(
            $this->calculator->price($periods, $contract, 2027, self::TIERS),
            $this->calculator->price($periods, $contract, 2027, self::TIERS),
        );
    }

    private function period(string $start, string $end): ServicePeriod
    {
        return new ServicePeriod(CarbonImmutable::parse($start), CarbonImmutable::parse($end));
    }
}
