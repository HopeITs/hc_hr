<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Folder;
use App\Models\User;
use App\Services\Folders\FolderAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * Subfolders made before inheritance carry a copy of their parent's people;
 * archives:drop-copied-shares removes the copies so taking someone off the
 * parent takes them off its subfolders too.
 */
class DropCopiedFolderSharesTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private City $aleppo;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->aleppo = $this->makeCity('ALP', '001');
        $this->owner = $this->makeUser($this->aleppo, 'employee');
    }

    public function test_copies_go_and_everything_given_on_purpose_stays(): void
    {
        [$ahmad, $basel, $dana, $eyad] = array_map(fn () => $this->makeUser($this->aleppo, 'employee'), range(1, 4));

        $parent = $this->folder('HR');
        $parent->users()->attach([$ahmad->id => ['role' => 'viewer'], $basel->id => ['role' => 'editor'], $eyad->id => ['role' => 'viewer']]);

        $child = $this->folder('Contracts 2025', $parent);
        $child->users()->attach([
            $ahmad->id => ['role' => 'viewer'], // a copy: goes
            $basel->id => ['role' => 'viewer'], // less than the parent gives: goes
            $eyad->id => ['role' => 'editor'],  // more than the parent gives: stays
            $dana->id => ['role' => 'viewer'],  // on the subfolder only: stays
        ]);

        $grandchild = $this->folder('Annexes', $child);
        $grandchild->users()->attach($ahmad->id, ['role' => 'viewer']); // given two levels up: goes

        $narrowed = $this->folder('Private', $parent, inherits: false);
        $narrowed->users()->attach($ahmad->id, ['role' => 'viewer']); // reads only its own list: stays

        $this->artisan('archives:drop-copied-shares', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(4, $child->users()->count());

        $this->artisan('archives:drop-copied-shares', ['--force' => true])->assertSuccessful();

        $this->assertEqualsCanonicalizing([$dana->id, $eyad->id], $child->users()->pluck('users.id')->all());
        $this->assertSame(0, $grandchild->users()->count());
        $this->assertSame(1, $narrowed->users()->count());
        $this->assertSame(3, $parent->users()->count());

        // Nobody's access changed by the cleanup itself.
        $access = app(FolderAccess::class);
        $this->assertSame('viewer', $access->role($ahmad, $child->fresh()));
        $this->assertSame('editor', $access->role($basel, $child->fresh()));
        $this->assertSame('viewer', $access->role($ahmad, $grandchild->fresh()));
    }

    public function test_after_the_cleanup_taking_someone_off_the_parent_takes_them_off_its_subfolders(): void
    {
        $ahmad = $this->makeUser($this->aleppo, 'employee');

        $parent = $this->folder('HR');
        $parent->users()->attach($ahmad->id, ['role' => 'viewer']);
        $child = $this->folder('Contracts 2025', $parent);
        $child->users()->attach($ahmad->id, ['role' => 'viewer']);

        $this->artisan('archives:drop-copied-shares', ['--force' => true])->assertSuccessful();

        $parent->users()->detach($ahmad->id);

        $this->assertNull(app(FolderAccess::class)->role($ahmad, $child->fresh()));
        $this->assertFalse(app(FolderAccess::class)->sharedWith($ahmad)->whereKey($child->id)->exists());
    }

    private function folder(string $name, ?Folder $parent = null, bool $inherits = true): Folder
    {
        return Folder::query()->create([
            'name' => $name,
            'user_id' => $this->owner->id,
            'parent_id' => $parent?->id,
            'is_shared' => false,
            'inherits_access' => $inherits,
        ]);
    }
}
