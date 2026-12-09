<?php

namespace App\Support\Leave;

use App\Services\Leave\EntitlementResult;
use Carbon\CarbonImmutable;

/**
 * The line under the annual-leave preview that says where a 2027 figure comes
 * from: "18 months of service, tier 14 days until March, then 18". Worded
 * from the calculator's own EntitlementResult (service before the contract,
 * the tier of each priced month); nothing is worked out here but grouping
 * consecutive months of the same tier.
 */
final class EntitlementNote
{
    public static function for(EntitlementResult $result, float $carriedDays = 0.0): string
    {
        $service = $result->serviceMonthsBefore > 0
            ? trans_choice('leaves.entitlement-note.service', $result->serviceMonthsBefore, ['count' => $result->serviceMonthsBefore])
            : __('leaves.entitlement-note.no-service');

        $note = __('leaves.entitlement-note.line', [
            'service' => $service,
            'tiers' => self::tiers($result->months),
        ]);

        if ($carriedDays > 0) {
            $note .= __('leaves.entitlement-note.carried', ['days' => DayFigure::format($carriedDays)]);
        }

        return $note;
    }

    /**
     * "tier 14 days", or "tier 14 days until March, then 18", one "until" for
     * every change of tier.
     *
     * @param  list<array{month: string, tierDays: int}>  $months
     */
    private static function tiers(array $months): string
    {
        $runs = [];

        foreach ($months as $month) {
            $last = array_key_last($runs);

            if ($last !== null && $runs[$last]['tier'] === (int) $month['tierDays']) {
                $runs[$last]['until'] = $month['month'];
            } else {
                $runs[] = ['tier' => (int) $month['tierDays'], 'until' => $month['month']];
            }
        }

        if ($runs === []) {
            return '';
        }

        // A contract across two years (A1) names the year with each month.
        $withYear = substr($months[0]['month'], 0, 4) !== substr(end($months)['month'], 0, 4);

        $text = trans_choice('leaves.entitlement-note.tier', $runs[0]['tier'], ['count' => $runs[0]['tier']]);

        if (count($runs) === 1) {
            return $text;
        }

        foreach ($runs as $i => $run) {
            if ($i === array_key_last($runs)) {
                break;
            }

            if ($i > 0) {
                $text .= __('leaves.entitlement-note.then', ['days' => $run['tier']]);
            }

            $text .= __('leaves.entitlement-note.until', ['month' => self::monthName($run['until'], $withYear)]);
        }

        return $text.__('leaves.entitlement-note.then', ['days' => end($runs)['tier']]);
    }

    /** "March" (آذار), or "March 2028" when the priced months run across two years. */
    private static function monthName(string $month, bool $withYear): string
    {
        $date = CarbonImmutable::createFromFormat('!Y-m', $month);
        $name = __('leaves.entitlement-note.months.'.$date->month);

        return $withYear ? $name.' '.$date->year : $name;
    }
}
