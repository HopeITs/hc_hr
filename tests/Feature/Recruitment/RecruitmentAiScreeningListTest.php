<?php

namespace Tests\Feature\Recruitment;

use App\Enums\RecruitmentApplicationStatus as Status;
use App\Jobs\AnalyzeRecruitmentCv;
use App\Jobs\ScanRecruitmentApplicantFile;
use App\Livewire\Recruitment\Applicants\ApplicationTable;
use App\Livewire\Recruitment\Applicants\BulkAiSuggestions;
use App\Livewire\Recruitment\Applicants\Show;
use App\Models\City;
use App\Models\RecruitmentAiScreening;
use App\Models\RecruitmentApplication;
use App\Models\Role;
use App\Models\User;
use App\Services\RecruitmentApplicantFileService;
use App\Services\RecruitmentApplicationFilters;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\BuildsRecruitmentApplications;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * The AI screening on the applicants list and profile: a score to rank by,
 * a suggestion to filter by, and never a decision of its own.
 */
class RecruitmentAiScreeningListTest extends TestCase
{
    use BuildsRecruitmentApplications, CreatesHrFixtures, RefreshDatabase;

    private City $homs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);

        Storage::fake('recruitment-quarantine');
        Storage::fake('recruitment-files');
        Storage::fake('public');

        $this->homs = $this->makeCity('HMS', '002');
    }

    public function test_the_list_shows_the_score_and_the_suggestion(): void
    {
        $campaign = $this->makeCampaignIn($this->homs);
        $this->screen($this->applyTo($campaign, $this->makeApplicant('Strong Salma')), 88, RecruitmentAiScreening::SUGGEST_SHORTLIST, 'Five years in a matching role.');
        $this->applyTo($campaign, $this->makeApplicant('Unread Umar'));
        $failed = $this->applyTo($campaign, $this->makeApplicant('Failed Fadi'));
        RecruitmentAiScreening::query()->create(['application_id' => $failed->id, 'status' => RecruitmentAiScreening::FAILED]);

        $this->actingAs($this->hr());

        Livewire::test(ApplicationTable::class)
            ->assertSee(__('recruitment-applicant.ai_screening.column'))
            ->assertSee(__('recruitment-applicant.ai_screening.score', ['score' => 88]))
            ->assertSee(__('recruitment-applicant.ai_screening.suggestions.shortlist'))
            ->assertSee('Five years in a matching role.')
            ->assertSee(__('recruitment-applicant.ai_screening.not_screened'));
    }

    public function test_sorting_by_score_puts_the_strongest_first_and_the_unscreened_last(): void
    {
        $campaign = $this->makeCampaignIn($this->homs);
        $this->screen($this->applyTo($campaign, $this->makeApplicant('Middle Maya')), 55, RecruitmentAiScreening::SUGGEST_REVIEW);
        $this->applyTo($campaign, $this->makeApplicant('Unread Umar'));
        $this->screen($this->applyTo($campaign, $this->makeApplicant('Strong Salma')), 91, RecruitmentAiScreening::SUGGEST_SHORTLIST);
        $this->screen($this->applyTo($campaign, $this->makeApplicant('Weak Walid')), 20, RecruitmentAiScreening::SUGGEST_REJECT);

        $this->actingAs($this->hr());

        Livewire::test(ApplicationTable::class)
            ->set('sortColumn', ApplicationTable::SORT_AI)
            ->set('sortDirection', 'desc')
            ->assertSeeInOrder(['Strong Salma', 'Middle Maya', 'Weak Walid', 'Unread Umar']);

        // "No score" is not a low score: it stays last when the order turns.
        Livewire::test(ApplicationTable::class)
            ->set('sortColumn', ApplicationTable::SORT_AI)
            ->set('sortDirection', 'asc')
            ->assertSeeInOrder(['Weak Walid', 'Middle Maya', 'Strong Salma', 'Unread Umar']);

        Livewire::test(ApplicationTable::class)
            ->call('sort', ApplicationTable::SORT_AI)
            ->assertSet('sortColumn', ApplicationTable::SORT_AI)
            ->assertSeeInOrder(['Weak Walid', 'Middle Maya', 'Strong Salma', 'Unread Umar']);
    }

    public function test_the_suggestion_filter_narrows_and_never_widens(): void
    {
        $campaign = $this->makeCampaignIn($this->homs);
        $shortlist = $this->screen($this->applyTo($campaign, $this->makeApplicant('Strong Salma')), 91, RecruitmentAiScreening::SUGGEST_SHORTLIST);
        $reject = $this->screen($this->applyTo($campaign, $this->makeApplicant('Weak Walid')), 20, RecruitmentAiScreening::SUGGEST_REJECT);
        $unread = $this->applyTo($campaign, $this->makeApplicant('Unread Umar'));
        $failed = $this->applyTo($campaign, $this->makeApplicant('Failed Fadi'));
        RecruitmentAiScreening::query()->create([
            'application_id' => $failed->id,
            'status' => RecruitmentAiScreening::FAILED,
            'suggestion' => RecruitmentAiScreening::SUGGEST_SHORTLIST,
        ]);

        $hr = $this->hr();
        $filters = app(RecruitmentApplicationFilters::class);
        $ids = fn (mixed $value): array => $filters->query($hr, ['ai_suggestion' => $value])->orderBy('id')->pluck('id')->all();

        $this->assertSame([$shortlist->id], $ids('shortlist'));
        $this->assertSame([$reject->id], $ids('reject'));
        $this->assertSame([], $ids('review'));
        // A failed screening is no screening.
        $this->assertSame([$unread->id, $failed->id], $ids('none'));

        foreach (['everything', '', null, ['shortlist'], 1, "shortlist' or 1=1"] as $garbage) {
            $this->assertCount(4, $ids($garbage));
        }

        // Another city's HR sees nothing, whatever the filter says.
        $other = $this->makeUser($this->makeCity('DMS', '003'), 'HR-DMS', $this->permissions());
        $this->assertSame([], $filters->query($other, ['ai_suggestion' => 'shortlist'])->pluck('id')->all());

        $this->assertSame(['shortlist', 'review', 'reject', 'none'], array_keys($filters->aiSuggestionOptions()));

        $this->actingAs($hr);
        Livewire::test(ApplicationTable::class)
            ->set('filters.ai_suggestion', 'reject')
            ->assertSee('Weak Walid')
            ->assertDontSee('Strong Salma')
            ->assertDontSee('Unread Umar');

        Livewire::test(ApplicationTable::class)
            ->set('filters.ai_suggestion', 'none')
            ->assertSee('Unread Umar')
            ->assertSee('Failed Fadi')
            ->assertDontSee('Strong Salma');

        Livewire::test(ApplicationTable::class)
            ->set('filters.ai_suggestion', 'everything')
            ->assertSee('Strong Salma')
            ->assertSee('Weak Walid')
            ->assertSee('Unread Umar');
    }

    public function test_the_profile_shows_the_screening_only_to_those_who_may_open_the_cv(): void
    {
        $application = $this->applyTo($this->makeCampaignIn($this->homs), $this->makeApplicant('Weak Walid'));
        $this->cleanCv($application);
        $hr = $this->hr();
        RecruitmentAiScreening::query()->create([
            'application_id' => $application->id,
            'status' => RecruitmentAiScreening::COMPLETED,
            'score' => 31,
            'suggestion' => RecruitmentAiScreening::SUGGEST_REJECT,
            'reason_code' => 'insufficient_experience',
            'summary' => 'One year of unrelated work.',
            'strengths_json' => ['Good English <b>'],
            'gaps_json' => ['No accounting experience'],
            'screened_at' => now(),
            'applied_at' => now(),
            'applied_by_user_id' => $hr->id,
        ]);

        $this->actingAs($hr);
        Livewire::test(Show::class, ['applicantId' => $application->applicant_id])
            ->assertSee(__('recruitment-applicant.ai_screening.title'))
            ->assertSee(__('recruitment-applicant.ai_screening.disclaimer'))
            ->assertSee(__('recruitment-applicant.ai_screening.score', ['score' => 31]))
            ->assertSee('One year of unrelated work.')
            ->assertSee('Good English <b>')
            ->assertDontSee('Good English <b>', false)
            ->assertSee('No accounting experience')
            ->assertSee(__('recruitment-applicant.decisions.rejection_reasons.insufficient_experience'))
            ->assertSee(__('recruitment-applicant.ai_screening.suggested_reason'));

        // Showing it decided nothing.
        $this->assertSame(Status::Submitted, $application->fresh()->status);

        Role::findByName($hr->myRole(), 'web')->revokePermissionTo('recruitment-applicants.download-cv');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($hr->fresh());

        Livewire::test(Show::class, ['applicantId' => $application->applicant_id])
            ->assertDontSee(__('recruitment-applicant.ai_screening.title'))
            ->assertDontSee('One year of unrelated work.');
    }

    public function test_a_failed_screening_says_so_and_a_skipped_one_shows_nothing(): void
    {
        $application = $this->applyTo($this->makeCampaignIn($this->homs), $this->makeApplicant());
        $this->cleanCv($application);
        $screening = RecruitmentAiScreening::query()->create(['application_id' => $application->id, 'status' => RecruitmentAiScreening::FAILED]);

        $this->actingAs($this->hr());
        Livewire::test(Show::class, ['applicantId' => $application->applicant_id])
            ->assertSee(__('recruitment-applicant.ai_screening.failed'));

        $screening->update(['status' => RecruitmentAiScreening::SKIPPED]);

        Livewire::test(Show::class, ['applicantId' => $application->applicant_id])
            ->assertDontSee(__('recruitment-applicant.ai_screening.title'));
    }

    public function test_accepting_suggestions_in_bulk_needs_the_bulk_reject_permission(): void
    {
        $application = $this->applyTo($this->makeCampaignIn($this->homs), $this->makeApplicant());
        $hr = $this->hr();

        Role::findByName($hr->myRole(), 'web')->revokePermissionTo('recruitment-applicants.bulk-reject');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($hr->fresh());

        Livewire::test(ApplicationTable::class)
            ->assertDontSee(__('recruitment-applicant.ai_screening.bulk_action'))
            ->set('selected', [(string) $application->id])
            ->call('executeAction', ApplicationTable::BULK_AI)
            ->assertForbidden();

        Role::findByName($hr->myRole(), 'web')->givePermissionTo('recruitment-applicants.bulk-reject');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($hr->fresh());

        // M4: even with the grant the button is gone (first screening is automatic);
        // the panel still opens for a direct call, and moves nothing.
        Livewire::test(ApplicationTable::class)
            ->assertDontSee(__('recruitment-applicant.ai_screening.bulk_action'))
            ->set('selected', [(string) $application->id])
            ->call('executeAction', ApplicationTable::BULK_AI)
            ->assertDispatchedTo(BulkAiSuggestions::class, 'recruitment-bulk-ai-suggestions');

        $this->assertSame(Status::Submitted, $application->fresh()->status);
    }

    // ------------------------------------------------------------------

    private function screen(RecruitmentApplication $application, int $score, string $suggestion, string $summary = 'Summary.'): RecruitmentApplication
    {
        RecruitmentAiScreening::query()->create([
            'application_id' => $application->id,
            'status' => RecruitmentAiScreening::COMPLETED,
            'score' => $score,
            'suggestion' => $suggestion,
            'summary' => $summary,
            'screened_at' => now(),
        ]);

        return $application;
    }

    private function cleanCv(RecruitmentApplication $application): void
    {
        Bus::fake([ScanRecruitmentApplicantFile::class, AnalyzeRecruitmentCv::class]);

        $files = app(RecruitmentApplicantFileService::class);
        $files->markClean(
            $files->store($application, UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<<>>\n%%EOF\n"), 'cv'),
            ['engine' => 'test'],
        );
    }

    private function hr(): User
    {
        return $this->makeUser($this->homs, 'HR-HMS', $this->permissions());
    }

    /** @return array<int, string> */
    private function permissions(): array
    {
        return [
            'recruitment-campaigns.view',
            ...array_map(
                fn (string $action): string => "recruitment-applicants.{$action}",
                config('access-control.groups.recruitment-applicants'),
            ),
        ];
    }
}
