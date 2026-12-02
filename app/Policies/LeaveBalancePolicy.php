<?php

namespace App\Policies;

use App\Models\LeaveBalance;
use App\Models\User;

class LeaveBalancePolicy
{
    /**
     * Adjust a leave balance (add or subtract hours/days).
     *
     * HR permission is required, and the balance must belong to an employee
     * in a city the user's active role may access — the same city scope that
     * gates every other HR action on employee records.
     */
    public function update(User $user, LeaveBalance $balance): bool
    {
        if (! $user->hasActivePermission('leaves.manage-balances')) {
            return false;
        }

        $cityId = $balance->contract?->employee?->city_id;

        return $cityId !== null && $user->canAccessCity($cityId);
    }
}
