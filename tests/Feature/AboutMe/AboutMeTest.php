<?php

namespace Tests\Feature\AboutMe;

use App\Livewire\Employee\AboutMe;
use App\Livewire\Employee\InterestPeople;
use App\Models\City;
use App\Models\Employee;
use App\Models\Interest;
use App\Models\User;
use App\Notifications\InterestMatched;
use App\Services\AboutMe\AboutMeMatchNotifier;
use App\Services\AboutMe\InterestMatches;
use App\Services\AboutMe\InterestSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

class AboutMeTest extends TestCase
{
    use CreatesHrFixtures, RefreshDatabase;

    private City $city;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->city = $this->makeCity('ALP', '001');
    }

    public function test_matching_ignores_arabic_spelling_variants_and_the_article(): void
    {
        $this->assertSame(Interest::normalize('القراءة'), Interest::normalize('قراءه'));
        $this->assertSame(Interest::normalize('الأفلام'), Interest::normalize('افلام'));
        $this->assertSame(Interest::normalize('Board  Games '), Interest::normalize('board games'));
    }

    public function test_a_suggested_interest_is_one_row_in_both_languages(): void
    {
        $sync = app(InterestSync::class);

        $english = $sync->resolve('Reading');
        $arabic = $sync->resolve('القراءة');

        $this->assertTrue($english->is($arabic));
        $this->assertTrue($english->is_suggested);
    }

    public function test_a_custom_interest_is_created_once_in_the_language_it_was_typed(): void
    {
        $sync = app(InterestSync::class);

        $first = $sync->resolve('تربية النحل');
        $again = $sync->resolve('  تربية   النحل ');

        $this->assertTrue($first->is($again));
        $this->assertSame('تربية النحل', $first->label_ar);
        $this->assertNull($first->label_en);
        $this->assertFalse($first->is_suggested);
        $this->assertNull($sync->resolve('   '));
    }

    public function test_setting_interests_writes_the_tags_and_the_older_column(): void
    {
        [$employee] = $this->person('rana');
        $sync = app(InterestSync::class);

        $added = $sync->set($employee, ['Chess', 'Beekeeping']);

        $this->assertCount(2, $added);
        $this->assertCount(2, $employee->fresh()->interestTags);
        $this->assertSame(['Chess', 'Beekeeping'], json_decode($employee->fresh()->interests, true));

        $addedAgain = $sync->set($employee, ['Chess', 'Beekeeping', 'Running']);
        $this->assertSame(['Running'], $addedAgain->map->label->all());
    }

    public function test_editing_the_older_column_carries_to_the_tags(): void
    {
        [$employee] = $this->person('omar');

        $employee->update(['interests' => json_encode(['Chess', 'الشعر'])]);

        $this->assertEqualsCanonicalizing(['Chess', 'Poetry'], $employee->fresh()->interestTags->map->label_en->filter()->all());

        $employee->update(['interests' => 'Chess']);
        $this->assertCount(1, $employee->fresh()->interestTags);
    }

    public function test_the_owner_saves_their_space(): void
    {
        [$employee, $user] = $this->person('lina');

        Livewire::actingAs($user)->test(AboutMe::class, ['employee' => $employee])
            ->call('edit')
            ->set('aboutMe', 'I love long walks')
            ->set('askMeAbout', 'Hiking trails')
            ->set('shared', true)
            ->set('newTag', 'Chess')
            ->call('addTag')
            ->call('addTag')
            ->assertSet('tags', ['Chess'])
            ->call('save')
            ->assertSet('editing', false)
            ->assertHasNoErrors();

        $employee->refresh();
        $this->assertSame('I love long walks', $employee->about_me);
        $this->assertTrue($employee->about_shared);
        $this->assertSame(['Chess'], $employee->interestTags->map->label->all());
    }

    public function test_a_suggestion_chip_toggles_and_does_not_double_up(): void
    {
        [$employee, $user] = $this->person('nour');
        $reading = Interest::query()->where('key_en', 'reading')->firstOrFail();

        Livewire::actingAs($user)->test(AboutMe::class, ['employee' => $employee])
            ->call('edit')
            ->call('toggleSuggestion', $reading->id)
            ->assertSet('tags', ['Reading'])
            ->set('newTag', 'reading')
            ->call('addTag')
            ->assertSet('tags', ['Reading'])
            ->call('toggleSuggestion', $reading->id)
            ->assertSet('tags', []);
    }

    public function test_only_the_owner_may_edit(): void
    {
        [$employee] = $this->person('sami');
        [, $other] = $this->person('hala');

        Livewire::actingAs($other)->test(AboutMe::class, ['employee' => $employee])
            ->call('edit')
            ->assertForbidden();
    }

    public function test_a_colleague_sees_the_space_only_when_it_is_shared(): void
    {
        [$employee] = $this->person('maya', ['about_me' => 'Secret bio line', 'about_shared' => false]);
        [, $viewer] = $this->person('tarek');

        Livewire::actingAs($viewer)->test(AboutMe::class, ['employee' => $employee])
            ->assertDontSee('Secret bio line');

        $employee->update(['about_shared' => true]);

        Livewire::actingAs($viewer)->test(AboutMe::class, ['employee' => $employee])
            ->assertSee('Secret bio line');
    }

    public function test_the_owner_always_sees_their_own_unshared_space(): void
    {
        [$employee, $user] = $this->person('dana', ['about_me' => 'My own words', 'about_shared' => false]);

        Livewire::actingAs($user)->test(AboutMe::class, ['employee' => $employee])
            ->assertSee('My own words');
    }

    public function test_a_colleague_sees_what_they_have_in_common(): void
    {
        [$employee] = $this->person('amal', ['about_shared' => true]);
        [$viewer, $viewerUser] = $this->person('bassel');
        app(InterestSync::class)->set($employee, ['Chess', 'Running']);
        app(InterestSync::class)->set($viewer, ['Chess', 'Cooking']);

        Livewire::actingAs($viewerUser)->test(AboutMe::class, ['employee' => $employee])
            ->assertSeeHtml('data-testid="about-me-in-common"');
    }

    public function test_colleagues_are_listed_only_when_active_and_sharing(): void
    {
        [$me] = $this->person('me');
        $sync = app(InterestSync::class);
        $sync->set($me, ['Chess']);

        [$sharing] = $this->person('sharing', ['about_shared' => true]);
        [$private] = $this->person('private', ['about_shared' => false]);
        [$gone] = $this->person('gone', ['about_shared' => true, 'is_active' => false]);
        foreach ([$sharing, $private, $gone] as $person) {
            $sync->set($person, ['Chess']);
        }

        $found = app(InterestMatches::class)->colleaguesFor($me, $me->interestTags->pluck('id'));

        $this->assertSame([$sharing->id], $found->map(fn ($row) => $row['employee']->id)->all());
    }

    public function test_a_match_notifies_only_those_who_asked_and_once_a_day(): void
    {
        [$actor] = $this->person('actor', ['about_shared' => true]);
        [$asked, $askedUser] = $this->person('asked', ['about_notify_matches' => true]);
        [$silent, $silentUser] = $this->person('silent', ['about_notify_matches' => false]);
        $sync = app(InterestSync::class);
        $sync->set($asked, ['Chess']);
        $sync->set($silent, ['Chess']);

        $added = $sync->set($actor, ['Chess']);
        $this->assertSame(1, app(AboutMeMatchNotifier::class)->added($actor, $added));

        $this->assertCount(1, $askedUser->notifications()->where('type', InterestMatched::class)->get());
        $this->assertCount(0, $silentUser->notifications()->get());

        $added = $sync->set($actor, ['Chess', 'Running']);
        $sync->set($asked, ['Chess', 'Running']);
        $this->assertSame(0, app(AboutMeMatchNotifier::class)->added($actor, $added));
        $this->assertCount(1, $askedUser->fresh()->notifications()->get());
    }

    public function test_nothing_is_sent_when_the_person_does_not_share_their_space(): void
    {
        [$actor] = $this->person('quiet', ['about_shared' => false]);
        [$asked, $askedUser] = $this->person('keen', ['about_notify_matches' => true]);
        $sync = app(InterestSync::class);
        $sync->set($asked, ['Chess']);

        $added = $sync->set($actor, ['Chess']);

        $this->assertSame(0, app(AboutMeMatchNotifier::class)->added($actor, $added));
        $this->assertCount(0, $askedUser->notifications()->get());
    }

    public function test_saving_through_the_component_sends_the_match(): void
    {
        [$asked, $askedUser] = $this->person('watcher', ['about_notify_matches' => true]);
        app(InterestSync::class)->set($asked, ['Chess']);
        [$actor, $actorUser] = $this->person('mover');

        Livewire::actingAs($actorUser)->test(AboutMe::class, ['employee' => $actor])
            ->call('edit')
            ->set('shared', true)
            ->set('newTag', 'chess')
            ->call('addTag')
            ->call('save');

        $notification = $askedUser->notifications()->firstOrFail();
        $this->assertSame(InterestMatched::class, $notification->type);
        $this->assertStringContainsString('Chess', $notification->data['body']['en']);
    }

    public function test_city_hr_is_told_when_the_owner_edits_their_space(): void
    {
        $hr = $this->makeUser($this->city, 'HR-ALP', ['employees.update']);
        [$employee, $user] = $this->person('edited');

        Livewire::actingAs($user)->test(AboutMe::class, ['employee' => $employee])
            ->call('edit')
            ->set('aboutMe', 'New words')
            ->set('newTag', 'Chess')
            ->call('addTag')
            ->call('save');

        $notification = $hr->notifications()->firstOrFail();
        $this->assertStringContainsString('Chess', $notification->data['body']['en']);
        $this->assertStringContainsString('A few lines about me', $notification->data['body']['en']);

        // Saving again with nothing changed tells nobody.
        Livewire::actingAs($user)->test(AboutMe::class, ['employee' => $employee->fresh()])
            ->call('edit')->call('save');
        $this->assertCount(1, $hr->fresh()->notifications()->get());
    }

    public function test_the_interest_page_lists_who_shares_it(): void
    {
        [, $viewer] = $this->person('viewer');
        [$sharing] = $this->person('listed', ['about_shared' => true, 'first_name_en' => 'Listed']);
        [$private] = $this->person('hidden', ['about_shared' => false, 'first_name_en' => 'Hidden']);
        $sync = app(InterestSync::class);
        $sync->set($sharing, ['Chess']);
        $sync->set($private, ['Chess']);
        $chess = Interest::query()->where('key_en', 'chess')->firstOrFail();

        Livewire::actingAs($viewer)->test(InterestPeople::class, ['interest' => $chess])
            ->assertSee('Listed')
            ->assertDontSee('Hidden');
    }

    public function test_the_routes_need_a_signed_in_user(): void
    {
        $this->get(route('employees.interests'))->assertRedirect();

        [, $user] = $this->person('walker');
        $this->actingAs($user)->get(route('employees.interests'))->assertOk();
    }

    /** @return array{0: Employee, 1: User} */
    private function person(string $username, array $attributes = []): array
    {
        $employee = $this->makeEmployee($this->city, $username, $attributes);
        $user = User::factory()->create(['employee_id' => $employee->id]);

        return [$employee, $user];
    }
}
