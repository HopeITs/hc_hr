<?php

/*
 * Annual leave rules from 2027 (docs/annual-leave-2027-tasks-ar.md).
 */
return [

    'annual' => [
        // Contracts starting on or after this date are priced by the new
        // calculator (R15); older ones keep their balances as they are.
        'new_rules_from' => env('LEAVE_ANNUAL_NEW_RULES_FROM', '2027-01-01'),

        // A gap of more than this many days between two contracts is an
        // interruption, where HR chooses carry or reset (R9, R10).
        'interruption_gap_days' => 30,

        // The yearly entitlement is rounded once to this step in days, a
        // quarter rounding up (R7: ROUND(x*2,0)/2 in HR's spreadsheet).
        'rounding_step' => 0.5,
    ],

];
