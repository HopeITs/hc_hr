<?php

namespace Tests\Feature\Recruitment;

use App\Enums\RecruitmentApplicationStatus as Status;
use App\Livewire\Recruitment\Applicants\BulkAiSuggestions;
use App\Models\City;
use App\Models\RecruitmentAiScreening;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentApplicationDecision;
use App\Models\Role;
use App\Models\User;
use App\Services\RecruitmentApplicationStatusService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\BuildsRecruitmentApplications;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

class RecruitmentAiSuggestionsBulkTest extends TestCase
{
    use BuildsRecruitmentApplications, CreatesHrFixtures, RefreshDatabase;

    private City $homs;

    private City $damascus;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);

        $this->homs = $this->makeCity('HMS', '002');
        $this->damascus = $this->makeCity('DMS', '003');
    }

    /**
     * M4 (hiring meeting decision, 2026-12-01): first screening is the
     * automatic shortlist's alone. Accepting AI suggestions moves no
     * submitted application, whatever the model suggested, and sends nothing.
     */
    public function test_accepting_moves_no_submitted_application(): void
    {
        Notification::fake();
        Mail::fake();
        $campaign = $this->makeCampaignIn($this->homs);
        $strong = $this->screened($this->applyTo($campaign, $this->makeApplicant('One')), 'shortlist', 88);
        $weak = $this->screened($this->applyTo($campaign, $this->makeApplicant('Two')), 'reject', 20, 'insufficient_experience');
        $unsure = $this->screened($this->applyTo($campaign, $this->makeApplicant('Three')), 'review', 55);
        $unscreened = $this->applyTo($campaign, $this->makeApplicant('Four'));

        $result = app(RecruitmentApplicationStatusService::class)->applyAiSuggestions(
            $this->hr($this->homs),
            [$strong->id, $weak->id, $unsure->id, $unscreened->id],
            notify: true,
        );

        $this->assertSame([
            'shortlisted' => 0, 'rejected' => 0, 'left_for_review' => 0, 'no_suggestion' => 0, 'ineligible' => 4,
            'out_of_scope' => 0, 'queued' => 0, 'already_notified' => 0, 'no_recipient' => 0, 'queue_failed' => 0,
        ], $result);
        $this->assertSame(
            [Status::Submitted, Status::Submitted, Status::Submitted, Status::Submitted],
            array_map(fn (RecruitmentApplication $a): string => $a->fresh()->status, [$strong, $weak, $unsure, $unscreened]),
        );
        $this->assertSame(0, RecruitmentApplicationDecision::query()->count());
        $this->assertSame(0, RecruitmentAiScreening::query()->whereNotNull('applied_at')->count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_the_list_no_longer_offers_the_action(): void
    {
        $this->actingAs($this->hr($this->homs));

        Livewire::test(\App\Livewire\Recruitment\Applicants\ApplicationTable::class)
            ->assertDontSee(__('recruitment-applicant.ai_screening.bulk_action'));
    }

    public function test_applications_past_screening_and_out_of_scope_ones_are_left_alone(): void
    {
        $campaign = $this->makeCampaignIn($this->homs);
        $shortlisted = $this->screened($this->applyTo($campaign, $this->makeApplicant('One'), ['status' => Status::Shortlisted]), 'reject', 10, 'insufficient_experience');
        $interviewed = $this->screened($this->applyTo($campaign, $this->makeApplicant('Two'), ['status' => Status::Interviewed]), 'reject', 10, 'insufficient_experience');
        $rejected = $this->screened($this->applyTo($campaign, $this->makeApplicant('Three'), ['status' => Status::Rejected]), 'shortlist', 90);
        $theirs = $this->screened($this->applyTo($this->makeCampaignIn($this->damascus), $this->makeApplicant('Four')), 'reject', 10, 'insufficient_experience');

        $result = app(RecruitmentApplicationStatusService::class)->applyAiSuggestions(
            $this->hr($this->homs),
            [$shortlisted->id, $interviewed->id, $rejected->id, $theirs->id, 'x', -3],
            notify: true,
        );

        $this->assertSame(3, $result['ineligible']);
        $this->assertSame(1, $result['out_of_scope']);
        $this->assertSame(0, $result['shortlisted'] + $result['rejected'] + $result['queued']);
        $this->assertSame(
            [Status::Shortlisted, Status::Interviewed, Status::Rejected, Status::Submitted],
            array_map(fn (RecruitmentApplication $a): string => $a->fresh()->status, [$shortlisted, $interviewed, $rejected, $theirs]),
        );
        $this->assertSame(0, RecruitmentApplicationDecision::query()->count());
        $this->assertSame(0, RecruitmentAiScreening::query()->whereNotNull('applied_at')->count());

        $log = Activity::query()->where('description', 'recruitment_application.ai_suggestions_applied')->sole();
        $this->assertSame(1, $log->properties['out_of_scope_count']);
        $this->assertNotContains($theirs->id, $log->properties['ineligible_ids']);
    }

    public function test_accepting_needs_the_bulk_rejection_permission_everywhere(): void
    {
        $application = $this->screened($this->applyTo($this->makeCampaignIn($this->homs), $this->makeApplicant()), 'reject', 10, 'insufficient_experience');
        $hr = $this->hr($this->homs);
        Role::findByName($hr->myRole(), 'web')->revokePermissionTo('recruitment-applicants.bulk-reject');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $hr = $hr->fresh();
        $this->actingAs($hr);

        Livewire::test(BulkAiSuggestions::class)->call('open', [$application->id])->assertForbidden();
        Livewire::test(BulkAiSuggestions::class)->set('applicationIds', [$application->id])->call('apply')->assertForbidden();

        try {
            app(RecruitmentApplicationStatusService::class)->applyAiSuggestions($hr, [$application->id], notify: false);
            $this->fail('The service must refuse without the permission.');
        } catch (AuthorizationException) {
        }

        $this->assertSame(Status::Submitted, $application->fresh()->status);
        $this->assertSame(0, RecruitmentApplicationDecision::query()->count());
    }

    public function test_the_panel_previews_nothing_and_applies_nothing(): void
    {
        Mail::fake();
        Notification::fake();
        $campaign = $this->makeCampaignIn($this->homs);
        $strong = $this->screened($this->applyTo($campaign, $this->makeApplicant('One')), 'shortlist', 90);
        $weak = $this->screened($this->applyTo($campaign, $this->makeApplicant('Two')), 'reject', 20, 'qualifications_mismatch');
        $theirs = $this->screened($this->applyTo($this->makeCampaignIn($this->damascus), $this->makeApplicant('Three')), 'reject', 5, 'qualifications_mismatch');
        $this->actingAs($this->hr($this->homs));

        Livewire::test(BulkAiSuggestions::class)
            ->call('open', [$strong->id, $weak->id, $theirs->id])
            ->assertViewHas('preview', ['shortlist' => 0, 'reject' => 0, 'review' => 0, 'none' => 0])
            ->set('notify', true)
            ->call('apply')
            ->assertHasNoErrors()
            ->assertSet('result', [
                'shortlisted' => 0, 'rejected' => 0, 'left_for_review' => 0, 'no_suggestion' => 0, 'ineligible' => 2,
                'out_of_scope' => 1, 'queued' => 0, 'already_notified' => 0, 'no_recipient' => 0, 'queue_failed' => 0,
            ]);

        $this->assertSame([Status::Submitted, Status::Submitted, Status::Submitted], [$strong->fresh()->status, $weak->fresh()->status, $theirs->fresh()->status]);
        Mail::assertNothingSent();
    }

    public function test_an_empty_selection_is_refused(): void
    {
        $this->actingAs($this->hr($this->homs));

        Livewire::test(BulkAiSuggestions::class)
            ->call('open', [])
            ->call('apply')
            ->assertHasErrors('applicationIds')
            ->assertSet('result', null);
    }

    private function screened(
        RecruitmentApplication $application,
        string $suggestion,
        int $score,
        ?string $reasonCode = null,
        string $status = RecruitmentAiScreening::COMPLETED,
    ): RecruitmentApplication {
        RecruitmentAiScreening::query()->create([
            'application_id' => $application->id,
            'status' => $status,
            'score' => $score,
            'suggestion' => $suggestion,
            'reason_code' => $reasonCode,
            'summary' => 'Summary',
            'model' => 'test-model',
            'prompt_version' => 'v1',
            'screened_at' => now(),
        ]);

        return $application;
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
