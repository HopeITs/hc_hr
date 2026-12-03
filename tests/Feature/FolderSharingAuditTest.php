<?php

namespace Tests\Feature;

use App\Livewire\Archives\ArchivedFilesModule;
use App\Models\City;
use App\Models\Folder;
use App\Models\User;
use App\Services\Folders\FolderAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * The share dialog takes only real, working people; sharing and every file
 * action is in the activity log; a folder list reads a person's own shares once.
 */
class FolderSharingAuditTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private const ARCHIVES = ['archives.view', 'archives.create', 'archives.update', 'archives.delete', 'archives.share', 'archives.download'];

    private City $aleppo;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->aleppo = $this->makeCity('ALP', '001');
    }

    public function test_a_number_that_is_no_one_or_someone_who_left_is_not_shared_with(): void
    {
        $owner = $this->person();
        $colleague = $this->person();
        $left = $this->person();
        $left->profile->update(['is_active' => false]);
        $folder = Folder::query()->create(['name' => 'Team', 'user_id' => $owner->id]);

        Livewire::actingAs($owner)->test(ArchivedFilesModule::class)
            ->call('editPermissions', $folder->id)
            ->call('toggleUser', $colleague->id)
            ->call('toggleUser', $left->id)
            ->call('toggleUser', 999999)
            ->call('savePermissions')
            ->assertHasNoErrors();

        $this->assertSame([$colleague->id], $folder->users()->pluck('users.id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_someone_shared_with_before_they_left_keeps_the_share_on_save(): void
    {
        $owner = $this->person();
        $left = $this->person();
        $folder = Folder::query()->create(['name' => 'Team', 'user_id' => $owner->id]);
        $folder->users()->attach($left->id, ['role' => FolderAccess::EDITOR]);
        $left->profile->update(['is_active' => false]);

        Livewire::actingAs($owner)->test(ArchivedFilesModule::class)
            ->call('editPermissions', $folder->id)
            ->call('savePermissions')
            ->assertHasNoErrors();

        $this->assertSame(FolderAccess::EDITOR, $folder->users()->whereKey($left->id)->first()?->pivot->role);
    }

    public function test_a_change_to_sharing_is_logged_with_who_and_what(): void
    {
        $owner = $this->person();
        [$kept, $added, $removed] = [$this->person(), $this->person(), $this->person()];
        $folder = Folder::query()->create(['name' => 'Team', 'user_id' => $owner->id]);
        $folder->users()->attach([$kept->id => ['role' => 'viewer'], $removed->id => ['role' => 'viewer']]);

        Livewire::actingAs($owner)->test(ArchivedFilesModule::class)
            ->call('editPermissions', $folder->id)
            ->call('setUserRole', $kept->id, 'editor')
            ->call('toggleUser', $removed->id)
            ->call('toggleUser', $added->id)
            ->call('savePermissions');

        $log = $this->lastLog('sharing changed');
        $this->assertSame($owner->id, (int) $log->causer_id);
        $this->assertSame($folder->id, (int) $log->subject_id);

        $people = $log->properties['people'];
        $this->assertSame('viewer', $people['added'][$added->id]['role']);
        $this->assertSame('viewer', $people['removed'][$removed->id]['role']);
        $this->assertSame(['from' => 'viewer', 'to' => 'editor'], $people['changed'][$kept->id]['role']);
        $this->assertSame($added->profile->name, $people['added'][$added->id]['name']);
    }

    public function test_saving_without_a_change_logs_nothing(): void
    {
        $owner = $this->person();
        $folder = Folder::query()->create(['name' => 'Team', 'user_id' => $owner->id]);

        Livewire::actingAs($owner)->test(ArchivedFilesModule::class)
            ->call('editPermissions', $folder->id)
            ->call('savePermissions');

        $this->assertNull(Activity::query()->where('description', 'sharing changed')->first());
    }

    public function test_upload_download_and_delete_are_logged(): void
    {
        $owner = $this->person();
        $folder = Folder::query()->create(['name' => 'Team', 'user_id' => $owner->id]);

        $component = Livewire::actingAs($owner)->test(ArchivedFilesModule::class, ['folderId' => $folder->id])
            ->set('filesToUpload', [UploadedFile::fake()->createWithContent('notes.txt', 'hello')]);
        $media = $folder->fresh()->getFirstMedia('archived_files');

        $this->assertSame((int) $media->id, $this->lastLog('file uploaded')->properties['file']['media_id']);

        $this->actingAs($owner)->get(route('folder-files.download', ['media' => $media->id]))->assertOk();
        $this->assertSame('notes.txt', $this->lastLog('file downloaded')->properties['file']['name']);

        $component->call('deleteItem', ['type' => 'file', 'id' => $media->id]);
        $deleted = $this->lastLog('file deleted');
        $this->assertSame((int) $media->id, $deleted->properties['file']['media_id']);
        $this->assertSame($owner->id, (int) $deleted->causer_id);
    }

    /** One query for the person's own shares, however many folders are listed. */
    public function test_a_folder_list_reads_the_persons_shares_once(): void
    {
        $owner = $this->person();
        $guest = $this->person();
        $parent = Folder::query()->create(['name' => 'Parent', 'user_id' => $owner->id]);
        $parent->users()->attach($guest->id, ['role' => 'viewer']);

        $count = function (int $subfolders) use ($owner, $guest, $parent): int {
            Folder::query()->where('parent_id', $parent->id)->get()->each->delete();

            foreach (range(1, $subfolders) as $i) {
                Folder::query()->create(['name' => "Sub {$i}", 'user_id' => $owner->id, 'parent_id' => $parent->id]);
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::actingAs($guest)->test(ArchivedFilesModule::class, ['folderId' => $parent->id])->assertSee("Sub {$subfolders}");
            $queries = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'folder_user'))->count();
            DB::disableQueryLog();

            return $queries;
        };

        $this->assertSame($count(2), $count(12));
    }

    public function test_the_drop_area_speaks_the_page_language(): void
    {
        app()->setLocale('ar');
        $owner = $this->person();
        $folder = Folder::query()->create(['name' => 'Team', 'user_id' => $owner->id]);

        Livewire::actingAs($owner)->test(ArchivedFilesModule::class, ['folderId' => $folder->id])
            ->assertSee(__('folders.drop.title'))
            ->assertDontSee('Drop files here to upload');
    }

    private function person(): User
    {
        return $this->makeUser($this->aleppo, 'employee', self::ARCHIVES);
    }

    private function lastLog(string $description): Activity
    {
        $log = Activity::query()->where('log_name', 'folder')->where('description', $description)->latest('id')->first();
        $this->assertNotNull($log, "No \"{$description}\" in the activity log.");

        return $log;
    }
}
