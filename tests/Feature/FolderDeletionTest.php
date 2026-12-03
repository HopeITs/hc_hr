<?php

namespace Tests\Feature;

use App\Livewire\Archives\ArchivedFilesModule;
use App\Models\City;
use App\Models\Folder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * Deleting a folder deletes its whole tree through Eloquent: every subfolder's
 * files leave the disk and every subfolder is in the activity log. The
 * parent_id cascade alone used to leave them behind.
 */
class FolderDeletionTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private City $aleppo;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Storage::fake('local');

        $this->aleppo = $this->makeCity('ALP', '001');
        $this->owner = $this->makeUser($this->aleppo, 'employee', ['archives.view', 'archives.delete']);
    }

    public function test_deleting_a_folder_deletes_its_subfolders_files_from_disk(): void
    {
        $root = $this->folder('HR');
        $child = $this->folder('Contracts 2025', $root);
        $grandchild = $this->folder('Annexes', $child);

        foreach ([$root, $child, $grandchild] as $folder) {
            $this->addFile($folder, $folder->name.'.txt');
        }

        $this->assertCount(3, Storage::disk('local')->allFiles());

        Livewire::actingAs($this->owner)->test(ArchivedFilesModule::class)
            ->call('deleteItem', ['type' => 'folder', 'id' => $root->id]);

        // The page creates the Policies library on load; it is not part of the tree.
        $this->assertSame(0, Folder::query()->whereKey([$root->id, $child->id, $grandchild->id])->count());
        $this->assertSame(0, Media::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());

        $logged = Activity::query()->where('subject_type', Folder::class)->where('event', 'deleted')->pluck('subject_id')->sort()->values()->all();
        $this->assertSame([$root->id, $child->id, $grandchild->id], $logged);
    }

    public function test_the_confirmation_says_the_contents_go_too(): void
    {
        $root = $this->folder('HR');

        Livewire::actingAs($this->owner)->test(ArchivedFilesModule::class)
            ->call('confirmFolderDeletion', $root->id)
            ->assertDispatched('confirm-dialog', message: __('general.delete_folder_confirmation', ['item' => 'HR']));
    }

    public function test_the_prune_command_deletes_files_left_by_deleted_folders(): void
    {
        $kept = $this->folder('Kept');
        $this->addFile($kept, 'kept.txt');

        $gone = $this->folder('Gone');
        $orphan = $this->addFile($gone, 'orphan.txt');
        // What the cascade used to do: the row goes, its files stay.
        DB::table('folders')->where('id', $gone->id)->delete();

        $this->artisan('archives:prune-orphan-media', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(2, Media::query()->count());

        $this->artisan('archives:prune-orphan-media', ['--force' => true])->assertSuccessful();

        $this->assertNull(Media::query()->find($orphan->id));
        $this->assertSame(1, Media::query()->count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    private function folder(string $name, ?Folder $parent = null): Folder
    {
        $folder = Folder::query()->create(['name' => $name, 'user_id' => $this->owner->id, 'parent_id' => $parent?->id, 'is_shared' => false]);
        $folder->users()->attach($this->owner->id);

        return $folder;
    }

    private function addFile(Folder $folder, string $name): Media
    {
        return $folder->addMediaFromString('hello')->usingFileName($name)->toMediaCollection('archived_files', 'local');
    }
}
