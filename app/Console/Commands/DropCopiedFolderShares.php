<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Before folders inherited their parent's access (2026-11-30), a new subfolder
 * took a copy of its parent's people in folder_user. Those copies still stand
 * on their own: taking someone off the parent leaves them on every subfolder
 * made back then. This removes, on each subfolder that inherits, a person's
 * share that a folder above already gives them (the same role or a better one),
 * so the parent becomes the one place their access is decided.
 *
 * Nobody loses access the day it runs. Kept: a share better than what the
 * folders above give, a share on a subfolder that does not inherit (narrowed
 * on purpose), and anything in the Policies folder, whose sharing is not read.
 * Group shares are not counted: copies were only ever of people.
 */
class DropCopiedFolderShares extends Command
{
    private const RANK = ['viewer' => 1, 'editor' => 2, 'owner' => 3];

    protected $signature = 'archives:drop-copied-shares {--dry-run : Only list, change nothing} {--force : Do not ask}';

    protected $description = 'Remove subfolder shares that only repeat what a parent folder gives';

    public function handle(): int
    {
        $folders = DB::table('folders')->get(['id', 'name', 'parent_id', 'user_id', 'inherits_access', 'is_policy_library'])->keyBy('id');
        $shares = DB::table('folder_user')->get(['folder_id', 'user_id', 'role'])->groupBy('folder_id');

        $copies = $this->copies($folders, $shares);

        $this->line(sprintf('Shares that repeat a parent folder: %d', $copies->count()));

        foreach ($copies->take(30) as $copy) {
            $this->line(sprintf('  folder #%d "%s": user %d (%s)', $copy->folder_id, $folders[$copy->folder_id]->name, $copy->user_id, $copy->role));
        }

        if ($copies->count() > 30) {
            $this->line(sprintf('  … and %d more', $copies->count() - 30));
        }

        if ($copies->isEmpty() || $this->option('dry-run')) {
            $this->info($copies->isEmpty() ? 'Nothing to remove.' : 'Dry run: nothing changed.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Remove these shares?')) {
            $this->warn('Cancelled.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($copies): void {
            foreach ($copies as $copy) {
                DB::table('folder_user')->where('folder_id', $copy->folder_id)->where('user_id', $copy->user_id)->delete();
            }
        });

        $this->info(sprintf('Removed %d shares.', $copies->count()));

        return self::SUCCESS;
    }

    /**
     * Every share on an inheriting subfolder that the folders above it already
     * give, read from the data before anything is removed.
     */
    private function copies(Collection $folders, Collection $shares): Collection
    {
        $copies = collect();

        foreach ($folders as $folder) {
            if ($folder->parent_id === null || ! $folder->inherits_access || $this->inPolicyFolder($folder, $folders)) {
                continue;
            }

            foreach ($shares->get($folder->id, []) as $share) {
                $above = $this->inheritedRole((int) $share->user_id, $folders->get($folder->parent_id), $folders, $shares);

                if ($above !== null && (self::RANK[$above] ?? 0) >= (self::RANK[$share->role] ?? PHP_INT_MAX)) {
                    $copies->push($share);
                }
            }
        }

        return $copies;
    }

    /** The best role the user has on $folder and the folders it inherits from, by ownership and by name. */
    private function inheritedRole(int $userId, ?object $folder, Collection $folders, Collection $shares): ?string
    {
        $best = null;
        $seen = [];

        for ($current = $folder; $current !== null && ! isset($seen[$current->id]); $current = $current->inherits_access ? $folders->get($current->parent_id) : null) {
            $seen[$current->id] = true;

            if ((int) $current->user_id === $userId) {
                return 'owner';
            }

            $role = collect($shares->get($current->id, []))->firstWhere('user_id', $userId)?->role;

            if ($role !== null && ($best === null || (self::RANK[$role] ?? 0) > self::RANK[$best])) {
                $best = $role;
            }
        }

        return $best;
    }

    private function inPolicyFolder(object $folder, Collection $folders): bool
    {
        $seen = [];

        for ($current = $folder; $current !== null && ! isset($seen[$current->id]); $current = $folders->get($current->parent_id)) {
            $seen[$current->id] = true;

            if ($current->is_policy_library) {
                return true;
            }
        }

        return false;
    }
}
