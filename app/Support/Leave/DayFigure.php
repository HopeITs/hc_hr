<?php

namespace App\Support\Leave;

/**
 * A number of leave days as it is, for the 2027 balances (R7 rounds them to
 * the half day): "17", "17½", and any other fraction to two decimals
 * ("16.57") rather than cut to a whole day.
 */
final class DayFigure
{
    public static function format(float $days): string
    {
        $days = round($days, 2);
        $whole = floor($days + 0.005);
        $fraction = round($days - $whole, 2);

        if ($fraction == 0.0) {
            return (string) (int) $whole;
        }

        if ($fraction == 0.5) {
            return ($whole > 0 ? (int) $whole : '').'½';
        }

        return rtrim(rtrim(number_format($days, 2, '.', ''), '0'), '.');
    }
}
