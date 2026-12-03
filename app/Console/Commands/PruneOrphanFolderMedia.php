<?php

namespace App\Console\Commands;

use App\Models\Folder;
use App\Models\PolicyDocument;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Removes the files of folders that no longer exist: deleting a folder used to
 * remove its subfolders through the database cascade only, which left their
 * media rows and files on disk (Folder::booted now deletes them one by one).
 *
 * PERMANENT: the files are deleted from storage. Run --dry-run first. A file a
 * policy still points to (policy_documents.media_id) is kept.
 */
class PruneOrphanFolderMedia extends Command
{
    protected $signature = 'archives:prune-orphan-media {--dry-run : Only list, delete nothing} {--force : Do not ask}';

    protected $description = 'Delete the files of folders that no longer exist (permanent)';

    public function handle(): int
    {
        $orphans = $this->orphans();
        $count = $orphans->count();

        $this->line(sprintf('Files of deleted folders: %d (%s)', $count, $this->size((int) $orphans->sum('size'))));

        foreach ($orphans->clone()->orderBy('id')->limit(20)->get(['id', 'model_id', 'file_name']) as $media) {
            $this->line(sprintf('  #%d  folder %d  %s', $media->id, $media->model_id, $media->file_name));
        }

        if ($count > 20) {
            $this->line(sprintf('  … and %d more', $count - 20));
        }

        if ($count === 0 || $this->option('dry-run')) {
            $this->info($count === 0 ? 'Nothing to delete.' : 'Dry run: nothing deleted.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Delete these files permanently?')) {
            $this->warn('Cancelled.');

            return self::FAILURE;
        }

        $deleted = 0;

        // One by one, so the media library removes each file from its disk.
        $orphans->lazyById()->each(function (Media $media) use (&$deleted): void {
            $media->delete();
            $deleted++;
        });

        $this->info(sprintf('Deleted %d files.', $deleted));

        return self::SUCCESS;
    }

    private function orphans(): Builder
    {
        return Media::query()
            ->where('model_type', Folder::class)
            ->whereNotIn('model_id', Folder::query()->select('id'))
            ->whereNotIn('id', PolicyDocument::query()->whereNotNull('media_id')->select('media_id'));
    }

    private function size(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : round($bytes / 1024, 1).' KB';
    }
}
