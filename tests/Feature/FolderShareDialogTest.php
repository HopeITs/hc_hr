<?php

namespace Tests\Feature;

use App\Livewire\Archives\ArchivedFilesModule;
use App\Models\City;
use App\Models\Folder;
use App\Models\MailList;
use App\Models\MailListMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * The share dialog in two parts, groups and people. The filters only narrow the
 * people still to add: who already has access stays listed whatever they show,
 * and the count says how many of everyone the list is showing.
 */
class FolderShareDialogTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private const ARCHIVES = ['archives.view', 'archives.create', 'archives.update', 'archives.share'];

    private City $aleppo;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->aleppo = $this->makeCity('ALP', '001');
    }

    public function test_a_filter_narrows_the_rest_but_never_hides_who_has_access(): void
    {
        $owner = $this->person();
        [$shared, $inList, $outside] = [$this->person(), $this->person(), $this->person()];
        $folder = Folder::query()->create(['name' => 'Team', 'user_id' => $owner->id]);
        $folder->users()->attach($shared->id, ['role' => 'viewer']);
        $list = $this->mailList([$inList]);

        $component = Livewire::actingAs($owner)->test(ArchivedFilesModule::class)
            ->call('editPermissions', $folder->id)
            ->call('setFilter', 'mail_list', (string) $list->id);

        $this->assertCount(1, $component->get('activeFilters'));

        $this->assertSame([$owner->id, $shared->id], $this->ids($component->viewData('hasAccessUsers')));
        $this->assertSame([$inList->id], $this->ids($component->viewData('noAccessUsers')));
        $this->assertNotContains($outside->id, $this->ids($component->viewData('noAccessUsers')));
    }

    public function test_the_count_says_how_many_of_everyone_are_shown(): void
    {
        $owner = $this->person();
        $inList = $this->person();
        $this->person();
        $this->person();
        $folder = Folder::query()->create(['name' => 'Team', 'user_id' => $owner->id]);
        $list = $this->mailList([$inList]);

        $component = Livewire::actingAs($owner)->test(ArchivedFilesModule::class)
            ->call('editPermissions', $folder->id)
            ->assertSee(__('folders.share.showing', ['shown' => 3, 'total' => 4]))
            ->call('setFilter', 'mail_list', (string) $list->id)
            ->assertSee(__('folders.share.showing', ['shown' => 1, 'total' => 4]));

        $component->call('clearFilters')
            ->assertSet('activeFilters', [])
            ->assertSee(__('folders.share.showing', ['shown' => 3, 'total' => 4]));
    }

    public function test_each_kind_holds_one_filter_and_all_removes_it(): void
    {
        $owner = $this->person();
        $folder = Folder::query()->create(['name' => 'Team', 'user_id' => $owner->id]);
        [$first, $second] = [$this->mailList([]), $this->mailList([], 'second')];

        $component = Livewire::actingAs($owner)->test(ArchivedFilesModule::class)
            ->call('editPermissions', $folder->id)
            ->call('setFilter', 'mail_list', (string) $first->id)
            ->call('setFilter', 'mail_list', (string) $second->id);

        $this->assertSame([(string) $second->id], array_column($component->get('activeFilters'), 'value'));

        $component->call('setFilter', 'mail_list', '')->assertSet('activeFilters', []);
    }

    public function test_a_filter_that_is_no_group_is_ignored(): void
    {
        $owner = $this->person();
        $folder = Folder::query()->create(['name' => 'Team', 'user_id' => $owner->id]);

        Livewire::actingAs($owner)->test(ArchivedFilesModule::class)
            ->call('editPermissions', $folder->id)
            ->call('setFilter', 'mail_list', '999999')
            ->call('setFilter', 'salary', '1')
            ->assertSet('activeFilters', []);
    }

    public function test_people_join_with_the_role_chosen_for_them(): void
    {
        $owner = $this->person();
        [$one, $two] = [$this->person(), $this->person()];
        $folder = Folder::query()->create(['name' => 'Team', 'user_id' => $owner->id]);

        Livewire::actingAs($owner)->test(ArchivedFilesModule::class)
            ->call('editPermissions', $folder->id)
            ->set('personRole', 'editor')
            ->call('toggleUser', $one->id)
            ->set('personRole', 'owner-of-everything')
            ->call('toggleUser', $two->id)
            ->call('savePermissions');

        $roles = $folder->users()->get()->mapWithKeys(fn (User $u) => [$u->id => $u->pivot->role]);
        $this->assertSame('editor', $roles[$one->id]);
        $this->assertSame('viewer', $roles[$two->id]);
    }

    public function test_the_add_panel_switches_between_people_and_groups(): void
    {
        $owner = $this->person();
        $folder = Folder::query()->create(['name' => 'Team', 'user_id' => $owner->id]);

        Livewire::actingAs($owner)->test(ArchivedFilesModule::class)
            ->call('editPermissions', $folder->id)
            ->assertSeeHtml('data-testid="share-people"')
            ->assertDontSeeHtml('data-testid="share-groups"')
            ->set('shareTab', 'groups')
            ->assertSeeHtml('data-testid="share-groups"')
            ->assertDontSeeHtml('data-testid="share-people"')
            ->call('closePermissionsModal')
            ->assertSet('shareTab', 'people');
    }

    public function test_the_dialog_speaks_arabic(): void
    {
        app()->setLocale('ar');
        $owner = $this->person();
        $folder = Folder::query()->create(['name' => 'Team', 'user_id' => $owner->id]);

        Livewire::actingAs($owner)->test(ArchivedFilesModule::class)
            ->call('editPermissions', $folder->id)
            ->assertSee('من لديه وصول')
            ->assertSee('إضافة وصول')
            ->assertSee('تصفية')
            ->assertDontSee('Who has access')
            ->assertDontSee('Add access');
    }

    public function test_every_share_string_exists_in_both_languages(): void
    {
        $this->assertSame(
            array_keys(Arr::dot(trans('folders.share', [], 'en'))),
            array_keys(Arr::dot(trans('folders.share', [], 'ar'))),
        );
    }

    private function person(): User
    {
        return $this->makeUser($this->aleppo, 'employee', self::ARCHIVES);
    }

    /** @param  list<User>  $members */
    private function mailList(array $members, string $name = 'team-list'): MailList
    {
        $list = MailList::query()->create([
            'name' => $name,
            'address' => $name.'@'.MailList::DOMAIN,
            'position' => 1,
            'rule_type' => MailList::RULE_CUSTOM,
        ]);

        foreach ($members as $member) {
            MailListMember::query()->create(['mail_list_id' => $list->id, 'email' => $member->email, 'status' => MailListMember::ACTIVE]);
        }

        return $list;
    }

    /** @return list<int> */
    private function ids($users): array
    {
        return $users->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
