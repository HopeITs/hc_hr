<?php

namespace App\Services\AboutMe;

use App\Models\Employee;
use App\Models\Interest;
use App\Models\User;
use App\Notifications\InterestMatched;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Tells the people who asked to know ("notify me about matches") that a
 * colleague shares an interest with them. Calm by design:
 *  - only when the colleague shares their space, and only for an interest
 *    they have just added, never for ones already there;
 *  - one notification per colleague per save, naming what they have in common;
 *  - at most one per recipient a day, whoever it is about.
 */
final class AboutMeMatchNotifier
{
    /**
     * @param  Collection<int, Interest>  $added  interests the person did not have before this save
     * @return int notifications sent
     */
    public function added(Employee $person, Collection $added): int
    {
        if ($added->isEmpty() || ! $person->is_active || ! $person->about_shared) {
            return 0;
        }

        $addedIds = $added->pluck('id');
        $sent = 0;

        $recipients = Employee::query()
            ->where('is_active', true)
            ->where('about_notify_matches', true)
            ->whereKeyNot($person->getKey())
            ->whereHas('interestTags', fn (Builder $q) => $q->whereIn('interests.id', $addedIds))
            ->with(['account', 'interestTags' => fn ($q) => $q->whereIn('interests.id', $addedIds)])
            ->get();

        foreach ($recipients as $recipient) {
            $user = $recipient->account;

            if (! $user instanceof User || $this->alreadyToldToday($user)) {
                continue;
            }

            $common = $recipient->interestTags;
            $user->notify(new InterestMatched($person, $common->pluck('id')->all(), [
                'en' => $common->map->labelFor('en')->implode(', '),
                'ar' => $common->map->labelFor('ar')->implode('، '),
            ]));
            $sent++;
        }

        return $sent;
    }

    private function alreadyToldToday(User $user): bool
    {
        return $user->notifications()
            ->where('type', InterestMatched::class)
            ->where('created_at', '>=', now()->subDay())
            ->exists();
    }
}
