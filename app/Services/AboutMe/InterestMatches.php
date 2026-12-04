<?php

namespace App\Services\AboutMe;

use App\Models\Employee;
use App\Models\Interest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who shares an interest with whom. Only people who chose to share their
 * space (employees.about_shared) and are still active are ever listed:
 * everyone signed in may see an active colleague (DirectoryAccess), and the
 * space is theirs to open.
 */
final class InterestMatches
{
    /** Active people who share their space, in the order a list should show them. */
    public function sharing(): Builder
    {
        return Employee::query()->where('is_active', true)->where('about_shared', true);
    }

    /**
     * Colleagues who share any of $interestIds, each with the interests in common.
     *
     * @param  Collection<int, int>|array<int, int>  $interestIds
     * @return Collection<int, array{employee: Employee, shared: Collection<int, Interest>}>
     */
    public function colleaguesFor(Employee $viewer, Collection|array $interestIds, int $limit = 12): Collection
    {
        $ids = collect($interestIds)->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        $people = $this->sharing()
            ->whereKeyNot($viewer->getKey())
            ->whereHas('interestTags', fn (Builder $q) => $q->whereIn('interests.id', $ids))
            ->with(['interestTags' => fn ($q) => $q->whereIn('interests.id', $ids), 'city'])
            ->withCount(['interestTags as shared_count' => fn (Builder $q) => $q->whereIn('interests.id', $ids)])
            ->orderByDesc('shared_count')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        return $people->map(fn (Employee $person): array => [
            'employee' => $person,
            'shared' => $person->interestTags,
        ]);
    }

    /** What the viewer and this person both have. */
    public function inCommon(Employee $viewer, Employee $person): Collection
    {
        return $viewer->interestTags()
            ->whereIn('interests.id', $person->interestTags()->pluck('interests.id'))
            ->get();
    }

    /**
     * Interests ranked by how many sharing colleagues have them.
     *
     * @return Collection<int, Interest>
     */
    public function popular(int $limit = 40): Collection
    {
        $sharing = fn (Builder $q) => $q->where('employees.is_active', true)->where('employees.about_shared', true);

        return Interest::query()
            ->whereHas('employees', $sharing)
            ->withCount(['employees as people_count' => $sharing])
            ->orderByDesc('people_count')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }
}
