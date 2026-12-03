<?php

namespace Tests\Feature;

use App\Livewire\Archives\ArchivedFilesModule;
use App\Models\Folder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * A batch upload: every file is checked before any is saved, a refused file is
 * named with its reason while the sound ones are saved, and the batch is always
 * cleared, because Livewire appends the next selection to whatever is left.
 */
class FolderBatchUploadTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private Folder $folder;

    private $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->owner = $this->makeUser($this->makeCity('ALP', '001'), 'employee', ['archives.view', 'archives.create']);
        $this->folder = Folder::query()->create(['name' => 'Mine', 'user_id' => $this->owner->id, 'is_shared' => false]);
    }

    public function test_a_refused_file_is_named_and_the_sound_ones_are_saved(): void
    {
        $component = $this->module()
            ->set('filesToUpload', [
                $this->text('first.txt'),
                UploadedFile::fake()->createWithContent('bad.txt', '<?php system($_GET[1]);'),
                $this->text('last.txt'),
            ])
            ->assertHasErrors('filesToUpload')
            ->assertSet('filesToUpload', []);

        $this->assertSame(['first.txt', 'last.txt'], $this->savedNames());

        $messages = $component->errors()->get('filesToUpload');
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('bad.txt', $messages[0]);
        $this->assertStringContainsString('executable PHP code', $messages[0]);
    }

    public function test_every_refused_file_gets_its_own_message(): void
    {
        $component = $this->module()
            ->set('filesToUpload', [
                UploadedFile::fake()->createWithContent('one.txt', '<?php 1;'),
                UploadedFile::fake()->createWithContent('two.exe', 'MZ'),
            ]);

        $messages = $component->errors()->get('filesToUpload');
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('one.txt', $messages[0]);
        $this->assertStringContainsString('two.exe', $messages[1]);
        $this->assertSame([], $this->savedNames());
    }

    /** The next selection is appended to what is left, as Livewire's _finishUpload does. */
    public function test_the_next_upload_does_not_save_the_earlier_files_again(): void
    {
        $component = $this->module()
            ->set('filesToUpload', [
                $this->text('first.txt'),
                UploadedFile::fake()->createWithContent('bad.txt', '<?php 1;'),
            ]);

        $component->set('filesToUpload', [...$component->get('filesToUpload'), $this->text('next.txt')])
            ->assertHasNoErrors();

        $this->assertSame(['first.txt', 'next.txt'], $this->savedNames());
    }

    public function test_a_batch_refused_as_a_whole_is_cleared_too(): void
    {
        $files = array_map(fn (int $i) => $this->text("file-{$i}.txt"), range(1, 21));

        $this->module()
            ->set('filesToUpload', $files)
            ->assertHasErrors('filesToUpload')
            ->assertSet('filesToUpload', []);

        $this->assertSame([], $this->savedNames());
    }

    public function test_the_reason_is_given_in_the_page_language(): void
    {
        app()->setLocale('ar');

        $component = $this->module()
            ->set('filesToUpload', [UploadedFile::fake()->createWithContent('bad.txt', '<?php 1;')]);

        $this->assertSame(
            ['bad.txt: '.trans('folders.upload-rejected.php_code', [], 'ar')],
            $component->errors()->get('filesToUpload'),
        );
        $this->assertStringContainsString('كود PHP', $component->errors()->first('filesToUpload'));
    }

    /** A reason missing from a language file would print its key instead of a sentence. */
    public function test_every_reason_exists_in_both_languages(): void
    {
        $source = file_get_contents(app_path('Livewire/Concerns/ValidatesArchiveUploads.php'));
        preg_match_all("/rejectUpload\\(\\\$originalName, '([a-z_]+)'\\)/", $source, $matches);
        $reasons = array_unique($matches[1]);

        $this->assertNotEmpty($reasons);

        foreach (['en', 'ar'] as $locale) {
            foreach ($reasons as $reason) {
                $this->assertTrue(
                    trans()->hasForLocale("folders.upload-rejected.{$reason}", $locale),
                    "folders.upload-rejected.{$reason} is missing in {$locale}.",
                );
            }
        }
    }

    private function module()
    {
        return Livewire::actingAs($this->owner)->test(ArchivedFilesModule::class, ['folderId' => $this->folder->id]);
    }

    private function text(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, 'hello');
    }

    /** @return list<string> */
    private function savedNames(): array
    {
        return $this->folder->fresh()->getMedia('archived_files')->pluck('name')->sort()->values()->all();
    }
}
