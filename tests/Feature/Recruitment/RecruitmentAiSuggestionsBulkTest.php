<?php

namespace Tests\Feature\Recruitment;

use App\Enums\RecruitmentApplicationStatus as Status;
use App\Livewire\Recruitment\Applicants\BulkAiSuggestions;
use App\Mail\RecruitmentRejectionMail;
use App\Models\City;
use App\Models\RecruitmentAiScreening;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentApplicationDecision;
use App\Models\Role;
use App\Models\User;
use App\Notifications\RecruitmentCandidateStageChanged;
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

    public function test_accepting_shortlists_rejects_and_leaves_the_rest_under_the_actors_name(): void
    {
        Notification::fake();
        Mail::fake();
        $campaign = $this->makeCampaignIn($this->homs);
        $strong = $this->screened($this->applyTo($campaign, $this->makeApplicant('One')), 'shortlist', 88);
        $alsoStrong = $this->screened($this->applyTo($campaign, $this->makeApplicant('Two')), 'shortlist', 80);
        $weak = $this->screened($this->applyTo($campaign, $this->makeApplicant('Three')), 'reject', 20, 'insufficient_experience');
        $unsure = $this->screened($this->applyTo($campaign, $this->makeApplicant('Four')), 'review', 55);
        $unscreened = $this->applyTo($campaign, $this->makeApplicant('Five'));
        $failed = $this->screened($this->applyTo($campaign, $this->makeApplicant('Six')), 'reject', 10, 'insufficient_experience', RecruitmentAiScreening::FAILED);
        $hr = $this->hr($this->homs);

        $result = app(RecruitmentApplicationStatusService::class)->applyAiSuggestions(
            $hr,
            [$strong->id, $alsoStrong->id, $weak->id, $unsure->id, $unscreened->id, $failed->id],
            notify: false,
        );

        $this->assertSame([
            'shortlisted' => 2, 'rejected' => 1, 'left_for_review' => 1, 'no_suggestion' => 2, 'ineligible' => 0,
            'out_of_scope' => 0, 'queued' => 0, 'already_notified' => 0, 'no_recipient' => 0, 'queue_failed' => 0,
        ], $result);

        $this->assertSame(
            [Status::Shortlisted, Status::Shortlisted, Status::Rejected, Status::Submitted, Status::Submitted, Status::Submitted],
            array_map(fn (RecruitmentApplication $a): string => $a->fresh()->status, [$strong, $alsoStrong, $weak, $unsure, $unscreened, $failed]),
        );

        $this->assertSame(3, RecruitmentApplicationDecision::query()->count());
        $this->assertSame([$hr->id], RecruitmentApplicationDecision::query()->pluck('decided_by_user_id')->unique()->map(fn ($id) => (int) $id)->values()->all());

        $rejection = RecruitmentApplicationDecision::query()->where('application_id', $weak->id)->sole();
        $this->assertSame('insufficient_experience', $rejection->reason_code);
        $this->assertSame(__('recruitment-applicant.ai_screening.decision_note', ['score' => 20]), $rejection->reason_text);

        $shortlisting = RecruitmentApplicationDecision::query()->where('application_id', $strong->id)->sole();
        $this->assertSame(RecruitmentApplicationStatusService::REASON_CODE, $shortlisting->reason_code);
        $this->assertStringContainsString('88', $shortlisting->reason_text);

        // Accepted suggestions are stamped; the others are not.
        $this->assertSame($hr->id, (int) $strong->aiScreening()->sole()->applied_by_user_id);
        $this->assertNotNull($weak->aiScreening()->sole()->applied_at);
        $this->assertNull($unsure->aiScreening()->sole()->applied_at);
        $this->assertNull($failed->aiScreening()->sole()->applied_at);

        // No email unless asked; the requester hears once for the request, not once per candidate.
        Mail::assertNothingSent();
        Notification::assertSentToTimes($campaign->vacancy->createdFromRequest->requester, RecruitmentCandidateStageChanged::class, 1);

        $log = Activity::query()->where('description', 'recruitment_application.ai_suggestions_applied')->sole();
        $this->assertEqualsCanonicalizing([$strong->id, $alsoStrong->id], $log->properties['shortlisted_ids']);
        $this->assertSame([$weak->id], $log->properties['rejected_ids']);
        $this->assertSame([$unsure->id], $log->properties['left_for_review_ids']);
        $this->assertSame($hr->id, (int) $log->causer_id);
    }

    public function test_a_reason_that_needs_a_human_note_or_is_unknown_falls_back_to_the_neutral_one(): void
    {
        $campaign = $this->makeCampaignIn($this->homs);
        $other = $this->screened($this->applyTo($campaign, $this->makeApplicant('One')), 'reject', 15, 'other');
        $unknown = $this->screened($this->applyTo($campaign, $this->makeApplicant('Two')), 'reject', 12, 'made_up_by_the_model');
        $missing = $this->screened($this->applyTo($campaign, $this->makeApplicant('Three')), 'reject', 9);

        $result = app(RecruitmentApplicationStatusService::class)->applyAiSuggestions($this->hr($this->homs), [$other->id, $unknown->id, $missing->id], notify: false);

        $this->assertSame(3, $result['rejected']);
        $this->assertSame(
            [RecruitmentApplicationStatusService::AI_FALLBACK_REASON],
            RecruitmentApplicationDecision::query()->pluck('reason_code')->unique()->values()->all(),
        );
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

    public function test_the_panel_previews_then_applies_and_emails_only_when_asked(): void
    {
        Mail::fake();
        Notification::fake();
        $campaign = $this->makeCampaignIn($this->homs);
        $strong = $this->screened($this->applyTo($campaign, $this->makeApplicant('One')), 'shortlist', 90);
        $weak = $this->screened($this->applyTo($campaign, $this->makeApplicant('Two')), 'reject', 20, 'qualifications_mismatch');
        $unsure = $this->screened($this->applyTo($campaign, $this->makeApplicant('Three')), 'review', 50);
        $unscreened = $this->applyTo($campaign, $this->makeApplicant('Four'));
        $theirs = $this->screened($this->applyTo($this->makeCampaignIn($this->damascus), $this->makeApplicant('Five')), 'reject', 5, 'qualifications_mismatch');
        $this->actingAs($this->hr($this->homs));

        Livewire::test(BulkAiSuggestions::class)
            ->assertDontSeeHtml('id="bulk-ai-title"')
            ->call('open', [$strong->id, $weak->id, $unsure->id, $unscreened->id, $theirs->id, 'x'])
            ->assertDispatched('focus-element', id: 'bulk-ai-title')
            ->assertSeeHtml('id="bulk-ai-title"')
            ->assertSet('notify', false)
            ->assertViewHas('preview', ['shortlist' => 1, 'reject' => 1, 'review' => 1, 'none' => 1])
            ->assertSee(__('recruitment-applicant.ai_screening.bulk_preview.shortlist', ['count' => 1]))
            ->set('notify', true)
            ->call('apply')
            ->assertHasNoErrors()
            ->assertSet('result', [
                'shortlisted' => 1, 'rejected' => 1, 'left_for_review' => 1, 'no_suggestion' => 1, 'ineligible' => 0,
                'out_of_scope' => 1, 'queued' => 1, 'already_notified' => 0, 'no_recipient' => 0, 'queue_failed' => 0,
            ])
            ->assertDispatched('recruitment-decisions-changed')
            ->assertDispatched('focus-element', id: 'bulk-ai-result')
            ->assertSeeHtml('id="bulk-ai-result"')
            ->assertDontSeeHtml('id="bulk-ai-title"')
            ->call('cancel')
            ->assertDontSeeHtml('id="bulk-ai-result"');

        $this->assertSame(Status::Shortlisted, $strong->fresh()->status);
        $this->assertSame(Status::Rejected, $weak->fresh()->status);
        $this->assertSame(Status::Submitted, $theirs->fresh()->status);
        Mail::assertSentCount(1);
        Mail::assertSent(RecruitmentRejectionMail::class, fn (RecruitmentRejectionMail $mail): bool => ! str_contains($mail->render(), '20/100'));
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
