<?php

namespace Tests\Feature\Recruitment;

use App\Livewire\Recruitment\Applicants\ApplicationTable;
use App\Models\City;
use App\Models\User;
use App\Services\RecruitmentApplicationFilters;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsRecruitmentApplications;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/** M4: the stored match score shows in the applicants list, sorts and filters. */
class RecruitmentMatchScoreListTest extends TestCase
{
    use BuildsRecruitmentApplications, CreatesHrFixtures, RefreshDatabase;

    private City $homs;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');

        $this->homs = $this->makeCity('HMS', '002');
        $campaign = $this->makeCampaignIn($this->homs);

        foreach (['Low Lina' => 20, 'High Hadi' => 90, 'Mid Maya' => 60, 'None Nour' => null] as $name => $score) {
            $application = $this->applyTo($campaign, $this->makeApplicant($name));
            $application->forceFill(['match_score' => $score])->save();
        }

        $this->actingAs($this->hr($this->homs));
    }

    public function test_the_list_shows_the_score_and_sorts_by_it(): void
    {
        Livewire::test(ApplicationTable::class)
            ->assertSee(__('recruitment-applicant.match.column'))
            ->set('sortColumn', 'match_score')
            ->set('sortDirection', 'desc')
            ->assertSeeInOrder(['High Hadi', 'Mid Maya', 'Low Lina'])
            ->set('sortDirection', 'asc')
            ->assertSeeInOrder(['Low Lina', 'Mid Maya', 'High Hadi']);
    }

    public function test_the_list_filters_by_score_band(): void
    {
        Livewire::test(ApplicationTable::class)
            ->set('filters.match', RecruitmentApplicationFilters::MATCH_HIGH)
            ->assertSee('High Hadi')
            ->assertDontSee('Mid Maya')
            ->assertDontSee('Low Lina')
            ->set('filters.match', RecruitmentApplicationFilters::MATCH_UNSCORED)
            ->assertSee('None Nour')
            ->assertDontSee('High Hadi');
    }

    private function hr(City $city): User
    {
        return $this->makeUser($city, 'HR-'.$city->slug, [
            'recruitment-campaigns.view',
            ...array_map(
                fn (string $action): string => "recruitment-applicants.{$action}",
                config('access-control.groups.recruitment-applicants'),
            ),
        ]);
    }
}
