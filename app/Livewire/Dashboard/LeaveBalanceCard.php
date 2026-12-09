<?php

namespace App\Livewire\Dashboard;

use App\Enums\LeaveTypeCases;
use App\Livewire\Concerns\HandlesLoadFailure;
use App\Livewire\Concerns\IsDashboardTile;
use App\Models\LeaveBalance;
use Livewire\Component;

/**
 * The viewer's remaining annual leave as a ring. The figures are the annual
 * balance LeaveBalanceService keeps on the viewer's current contract, read
 * through the balance's own accessors (the ones "My leaves" shows): nothing is
 * worked out here but the share of the ring. "Request leave" follows the New
 * menu's rule (leaves.create and leaves.view-own).
 */
class LeaveBalanceCard extends Component
{
    use HandlesLoadFailure;
    use IsDashboardTile;

    public function render()
    {
        $user = auth()->user();

        return view('livewire.dashboard.leave-balance-card', [
            'balance' => $this->guardedLoad(fn () => $this->annualBalance()),
            'requestUrl' => $user && $user->hasActivePermission('leaves.create') && $user->hasActivePermission('leaves.view-own')
                ? route('leaves.index', ['new' => 1])
                : null,
        ]);
    }

    /**
     * The figures are strings: whole days before 2027, and from 2027 the
     * balance as it is ("17½", LeaveBalance::available_days_figure). $choice
     * picks the wording: a fraction reads as a plural ("17½ days left").
     *
     * @return array{remaining: string, total: string, choice: int, share: float}|null
     */
    protected function annualBalance(): ?array
    {
        $balance = auth()->user()?->profile?->latestActiveContract()
            ?->leaveBalances()
            ->where('type_id', LeaveTypeCases::Annual)
            ->with('contract')
            ->first();

        if (! $balance instanceof LeaveBalance) {
            return null;
        }

        $deserved = (float) ($balance->deserved ?? 0);

        return [
            'remaining' => $remaining = $balance->available_days_figure,
            'total' => $balance->total_days_figure,
            'choice' => ctype_digit($remaining) ? (int) $remaining : 11,
            'share' => $deserved > 0 ? max(0.0, min(1.0, $balance->availableHours() / $deserved)) : 0.0,
        ];
    }
}
