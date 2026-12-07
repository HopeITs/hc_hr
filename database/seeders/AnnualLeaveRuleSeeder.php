<?php

namespace Database\Seeders;

use App\Models\AnnualLeaveRule;
use Illuminate\Database\Seeder;

/**
 * The annual leave tiers (R1 in docs/annual-leave-2027-tasks-ar.md): years of
 * service → days a year. The lookup takes the largest row not above the
 * years served, so the fourth year stays on 18 without a row of its own.
 *
 * Idempotent: rows are matched on years_of_volunteering and written only when
 * they differ. A row outside the table is never deleted, only reported.
 */
class AnnualLeaveRuleSeeder extends Seeder
{
    /** @var array<int, int> years_of_volunteering => days */
    public const TIERS = [
        0 => 12,
        2 => 14,
        3 => 18,
        5 => 20,
        6 => 22,
        7 => 24,
        8 => 26,
        9 => 28,
        10 => 30,
    ];

    public function run(): void
    {
        foreach (self::TIERS as $years => $days) {
            $rule = AnnualLeaveRule::query()->firstOrNew(['years_of_volunteering' => $years]);
            $before = $rule->exists ? [$rule->days, (float) $rule->day_per_month] : null;

            $rule->fill(['days' => $days, 'day_per_month' => round($days / 12, 4)]);

            if (! $rule->exists) {
                $rule->save();
                $this->command?->info("Annual leave rule added: {$years} years → {$days} days.");
            } elseif ($rule->isDirty()) {
                $rule->save();
                $this->command?->info("Annual leave rule {$years} years: {$before[0]} days ({$before[1]}/month) → {$days} days.");
            }
        }

        AnnualLeaveRule::query()
            ->where(fn ($query) => $query
                ->whereNotIn('years_of_volunteering', array_keys(self::TIERS))
                ->orWhereNull('years_of_volunteering'))
            ->get()
            ->each(fn (AnnualLeaveRule $rule) => $this->command?->warn(
                "Annual leave rule #{$rule->id} ({$rule->years_of_volunteering} years → {$rule->days} days) is not in the table; left in place, review it.",
            ));
    }
}
