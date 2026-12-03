<?php

namespace Tests\Feature\Security;

use App\Livewire\Archives\ArchivedFilesModule;
use App\Models\Folder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use ReflectionMethod;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * The embedded-PHP check: "<?php" in every file, "<?=" only where the bytes are
 * text (SVG, TXT, the XML inside an Office file). Three bytes turn up by chance
 * in compressed data, so searching images and PDFs for "<?=" refused sound files.
 */
class EmbeddedPhpScanTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_a_short_tag_in_binary_data_is_chance_and_passes(): void
    {
        $this->scan($this->file(random_bytes(4096).'<?='.random_bytes(4096)), isText: false);

        $this->addToAssertionCount(1);
    }

    public function test_a_full_php_tag_is_refused_in_any_file(): void
    {
        $this->expectExceptionMessage('executable PHP code');

        $this->scan($this->file(random_bytes(4096).'<?PHP system($_GET[1]); ?>'), isText: false);
    }

    public function test_a_short_tag_in_a_text_file_is_refused(): void
    {
        $this->expectExceptionMessage('executable PHP code');

        $this->scan($this->file('<svg xmlns="http://www.w3.org/2000/svg"><?= `id` ?></svg>'), isText: true);
    }

    public function test_a_tag_split_across_two_chunks_is_found(): void
    {
        $this->expectExceptionMessage('executable PHP code');

        $this->scan($this->file(str_repeat('A', 1024 * 1024 - 2).'<?php'), isText: false);
    }

    public function test_php_inside_the_xml_of_an_office_file_is_refused(): void
    {
        foreach (['<?php echo 1; ?>', '<?= 1 ?>'] as $code) {
            try {
                $this->office(['word/document.xml' => '<w:document>'.$code.'</w:document>']);
                $this->fail("Office XML with {$code} passed.");
            } catch (ValidationException $e) {
                $this->assertStringContainsString('executable PHP code', $e->getMessage());
            }
        }
    }

    public function test_a_picture_inside_an_office_file_may_hold_a_short_tag_by_chance(): void
    {
        $this->office([
            'word/document.xml' => '<w:document><w:body/></w:document>',
            'word/media/image1.png' => random_bytes(2048).'<?='.random_bytes(2048),
        ]);

        $this->addToAssertionCount(1);
    }

    public function test_a_pdf_holding_a_short_tag_by_chance_uploads(): void
    {
        Storage::fake('local');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $owner = $this->makeUser($this->makeCity('ALP', '001'), 'employee', ['archives.view', 'archives.create']);
        $folder = Folder::query()->create(['name' => 'Mine', 'user_id' => $owner->id, 'is_shared' => false]);
        $pdf = "%PDF-1.4\n1 0 obj << /Length 8 >> stream\n".random_bytes(512).'<?='.random_bytes(512)."\nendstream endobj\n%%EOF\n";

        Livewire::actingAs($owner)->test(ArchivedFilesModule::class, ['folderId' => $folder->id])
            ->set('filesToUpload', [UploadedFile::fake()->createWithContent('scan.pdf', $pdf)->mimeType('application/pdf')])
            ->assertHasNoErrors();

        $this->assertSame(1, $folder->fresh()->getMedia('archived_files')->count());
    }

    private function scan(string $path, bool $isText): void
    {
        (new ReflectionMethod(ArchivedFilesModule::class, 'rejectEmbeddedPhp'))
            ->invoke(new ArchivedFilesModule, $path, 'test-file', $isText);
    }

    /** @param  array<string, string>  $entries */
    private function office(array $entries): void
    {
        $path = $this->tempPath();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('[Content_Types].xml', '<Types/>');

        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        (new ReflectionMethod(ArchivedFilesModule::class, 'validateOfficeOpenXml'))
            ->invoke(new ArchivedFilesModule, $path, 'docx', 'test.docx');
    }

    private function file(string $contents): string
    {
        $path = $this->tempPath();
        file_put_contents($path, $contents);

        return $path;
    }

    private function tempPath(): string
    {
        return $this->temporaryFiles[] = tempnam(sys_get_temp_dir(), 'php-scan-');
    }
}
