<?php

namespace App\Livewire\Employee;

use App\Models\Interest;
use App\Services\AboutMe\InterestMatches;
use Livewire\Component;

/**
 * Who shares an interest: the popular ones as chips, and for one of them the
 * active colleagues who chose to share their "About me". Any signed-in user
 * may open it (every active colleague is in the directory); a colleague who
 * does not share their space is simply not listed.
 */
class InterestPeople extends Component
{
    public ?Interest $interest = null;

    public function mount(?Interest $interest = null): void
    {
        $this->interest = $interest?->exists ? $interest : null;
    }

    public function render()
    {
        $matches = app(InterestMatches::class);

        $people = $this->interest
            ? $matches->sharing()
                ->whereHas('interestTags', fn ($q) => $q->where('interests.id', $this->interest->id))
                ->with('city')
                ->orderBy('first_name_'.app()->getLocale())
                ->limit(200)
                ->get()
            : collect();

        return view('livewire.employee.interest-people', [
            'popular' => $matches->popular(),
            'people' => $people,
        ])->title(__('about-me.browse.title'));
    }
}
