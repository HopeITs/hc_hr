<?php

namespace App\Services\Folders;

use App\Models\Folder;
use App\Models\User;
use App\Services\ActivityLogger;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * What happens to a folder's sharing and files, in the activity log (log "folder"),
 * next to what Folder's own LogsActivity records (name, parent, owner, deletion).
 * Sharing goes through a pivot and files are Media rows, so neither fires the
 * folder's model events: they are written here.
 */
final class FolderActivity
{
    public const LOG = 'folder';

    public function __construct(private readonly ActivityLogger $logger) {}

    /**
     * @param  array<int, string>  $peopleBefore  user id => role
     * @param  array<int, string>  $peopleAfter  user id => role
     * @param  array<string, string>  $groupsBefore  "type:id" => role
     * @param  array<string, string>  $groupsAfter  "type:id" => role
     */
    public function shared(Folder $folder, array $peopleBefore, array $peopleAfter, array $groupsBefore, array $groupsAfter): void
    {
        $people = $this->diff($peopleBefore, $peopleAfter);
        $groups = $this->diff($groupsBefore, $groupsAfter);

        if ($people === [] && $groups === []) {
            return;
        }

        $names = User::query()->with('profile')
            ->whereIn('id', array_keys($peopleBefore + $peopleAfter))->get()
            ->mapWithKeys(fn (User $user) => [$user->id => $user->profile?->name ?? $user->email]);

        foreach ($people as $change => $rows) {
            foreach ($rows as $id => $role) {
                $people[$change][$id] = ['name' => $names[$id] ?? null, 'role' => $role];
            }
        }

        $this->logger->log('sharing changed', $folder, null, array_filter([
            'people' => $people,
            'groups' => $groups,
        ]), self::LOG);
    }

    public function uploaded(Folder $folder, Media $media): void
    {
        $this->file('file uploaded', $folder, $media);
    }

    public function deleted(Folder $folder, Media $media): void
    {
        $this->file('file deleted', $folder, $media);
    }

    public function downloaded(Folder $folder, Media $media): void
    {
        $this->file('file downloaded', $folder, $media);
    }

    public function replaced(Folder $folder, Media $old, Media $new): void
    {
        $this->logger->log('file replaced', $folder, null, [
            'file' => $this->describe($new),
            'replaces' => $this->describe($old),
        ], self::LOG);
    }

    private function file(string $description, Folder $folder, Media $media): void
    {
        $this->logger->log($description, $folder, null, ['file' => $this->describe($media)], self::LOG);
    }

    /** @return array{media_id: int, name: string, file_name: string, size: int} */
    private function describe(Media $media): array
    {
        return [
            'media_id' => (int) $media->id,
            'name' => (string) $media->name,
            'file_name' => (string) $media->file_name,
            'size' => (int) $media->size,
        ];
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $before
     * @param  array<TKey, string>  $after
     * @return array{added?: array<TKey, string>, removed?: array<TKey, string>, changed?: array<TKey, array{from: string, to: string}>}
     */
    private function diff(array $before, array $after): array
    {
        $changed = [];

        foreach (array_intersect_key($after, $before) as $key => $role) {
            if ($before[$key] !== $role) {
                $changed[$key] = ['from' => $before[$key], 'to' => $role];
            }
        }

        return array_filter([
            'added' => array_diff_key($after, $before),
            'removed' => array_diff_key($before, $after),
            'changed' => $changed,
        ]);
    }
}
