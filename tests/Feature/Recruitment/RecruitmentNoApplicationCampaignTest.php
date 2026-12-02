<?php

namespace Tests\Feature\Recruitment;

use App\Enums\HiringCampaignStatus;
use App\Enums\RecruitmentApplicationStatus;
use App\Enums\RecruitmentFileScanStatus;
use App\Enums\RecruitmentInterviewType;
use App\Livewire\Recruitment\Applicants\AddCandidate;
use App\Livewire\Recruitment\Applicants\Index;
use App\Livewire\Recruitment\Applicants\Show;
use App\Livewire\Recruitment\Campaigns\Create;
use App\Models\City;
use App\Models\HiringCampaign;
use App\Models\JobPost;
use App\Models\RecruitmentApplicant;
use App\Models\RecruitmentApplicantFile;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentApplicationDecision;
use App\Models\RecruitmentPrivacyAudit;
use App\Models\User;
use App\Services\HiringCampaignService;
use App\Services\PublicRecruitmentLinkService;
use App\Services\Recruitment\AutoShortlistService;
use App\Services\Recruitment\Privacy\RecruitmentRetentionService;
use App\Services\RecruitmentApplicantIdentityService;
use App\Services\RecruitmentApplicationFilters;
use App\Services\RecruitmentApplicationStatusService;
use App\Services\RecruitmentInterviewSchedulingService;
use App\Services\RecruitmentManualApplicantService;
use App\Services\Reports\RecruitmentFunnelReport;
use App\Support\AccessPermissionCatalog;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRecruitmentApplications;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * M5: the Center Keeper is recruited without an application stage. The
 * campaign announces the post, HR adds the candidates the center already
 * knows, and they go straight to interview.
 */
class RecruitmentNoApplicationCampaignTest extends TestCase
{
    use BuildsRecruitmentApplications, CreatesHrFixtures, RefreshDatabase;

    private City $homs;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);

        Storage::fake('recruitment-quarantine');
        Storage::fake('recruitment-files');
        config([
            'recruitment-uploads.quarantine_disk' => 'recruitment-quarantine',
            'recruitment-uploads.clean_disk' => 'recruitment-files',
        ]);

        $this->homs = $this->makeCity('HMS', '002');
        $this->hr = $this->hr($this->homs);
    }

    // ------------------------------------------------------------------
    // Publishing and opening
    // ------------------------------------------------------------------

    public function test_a_campaign_with_no_application_stage_publishes_and_opens_with_the_post_alone(): void
    {
        $campaign = $this->keeperCampaign(HiringCampaignStatus::Draft, withPost: false);
        $service = app(HiringCampaignService::class);

        try {
            $service->publish($this->hr, $campaign);
            $this->fail('Nothing to read: the campaign should not publish.');
        } catch (ValidationException $exception) {
            $this->assertSame([__('recruitment-campaign.needs_post')], $exception->errors()['campaign']);
        }

        $this->publishPost($campaign);

        $published = $service->publish($this->hr, $campaign->fresh());
        $this->assertSame(HiringCampaignStatus::Published, (int) $published->status);

        // No form and no link, and still it opens.
        $opened = $service->open($this->hr, $published->fresh());
        $this->assertSame(HiringCampaignStatus::Open, (int) $opened->status);
        $this->assertNull($opened->applicationForm);
        $this->assertSame(0, $opened->publicLinks()->count());
        $this->assertTrue($service->acceptsSubmissions($opened));
    }

    /** The other three modes still need a form before they publish, and a link before they open. */
    #[DataProvider('applicationModes')]
    public function test_the_other_modes_still_need_a_form_and_a_link(string $mode): void
    {
        $campaign = $this->keeperCampaign(HiringCampaignStatus::Draft);
        $campaign->forceFill(['link_mode' => $mode])->save();

        try {
            app(HiringCampaignService::class)->publish($this->hr, $campaign->fresh());
            $this->fail("A {$mode} campaign with no form should not publish.");
        } catch (ValidationException $exception) {
            $this->assertSame([__('recruitment-campaign.needs_post_and_form')], $exception->errors()['campaign']);
        }

        $campaign->forceFill(['status' => HiringCampaignStatus::Published])->save();
        $this->expectException(ValidationException::class);
        app(HiringCampaignService::class)->open($this->hr, $campaign->fresh());
    }

    /** @return array<string, array{string}> */
    public static function applicationModes(): array
    {
        return [
            'public' => [HiringCampaign::PUBLIC_OPEN],
            'staff only' => [HiringCampaign::INTERNAL],
            'named list' => [HiringCampaign::INVITE_ONLY],
        ];
    }

    // ------------------------------------------------------------------
    // Preselection
    // ------------------------------------------------------------------

    public function test_the_mode_is_preselected_for_a_listed_post_in_either_language_and_hr_may_change_it(): void
    {
        // The Arabic title as it is stored on the real position, with its diacritics.
        $keeper = $this->freeVacancy('Building keeper', 'مُدَبِرة مركز');
        $other = $this->freeVacancy('IT Specialist', 'اختصاصي');
        $this->actingAs($this->hr);

        Livewire::test(Create::class, ['vacancyId' => $keeper])
            ->assertSet('linkMode', HiringCampaign::NO_APPLICATION)
            ->assertSet('suggestedMode', true)
            ->assertSee(__('recruitment-campaign.mode_suggested'))
            ->set('linkMode', HiringCampaign::PUBLIC_OPEN)
            ->assertSet('suggestedMode', false)
            ->assertSet('linkMode', HiringCampaign::PUBLIC_OPEN);

        Livewire::test(Create::class, ['vacancyId' => $other])
            ->assertSet('linkMode', HiringCampaign::PUBLIC_OPEN)
            ->assertSet('suggestedMode', false);

        // Moving from the listed seat to another undoes only the suggestion.
        Livewire::test(Create::class)
            ->set('vacancyId', $keeper)
            ->assertSet('linkMode', HiringCampaign::NO_APPLICATION)
            ->set('vacancyId', $other)
            ->assertSet('linkMode', HiringCampaign::PUBLIC_OPEN);
    }

    public function test_no_title_is_preselected_when_the_list_is_empty(): void
    {
        config(['recruitment.no_application_position_titles' => []]);
        $keeper = $this->freeVacancy('Center keeper', 'مدبرة مركز');

        $this->actingAs($this->hr);
        Livewire::test(Create::class, ['vacancyId' => $keeper])
            ->assertSet('linkMode', HiringCampaign::PUBLIC_OPEN);
    }

    // ------------------------------------------------------------------
    // The careers page and the apply endpoint
    // ------------------------------------------------------------------

    public function test_the_careers_page_shows_the_announcement_and_no_form(): void
    {
        $campaign = $this->keeperCampaign();
        $token = app(PublicRecruitmentLinkService::class)->generate($campaign, $this->hr, now()->addDays(10))['token'];

        $this->assertSame(HiringCampaign::NO_APPLICATION, $campaign->fresh()->link_mode);

        $this->get(route('careers.show', ['token' => $token, 'lang' => 'en']))
            ->assertOk()
            ->assertSee('data-careers-announcement', false)
            ->assertSee(__('careers.no_application.title', [], 'en'))
            ->assertSee('Center keeper')
            ->assertDontSee('name="submission_key"', false);

        $this->get(route('careers.show', ['token' => $token, 'lang' => 'ar']))
            ->assertOk()
            ->assertSee(__('careers.no_application.title', [], 'ar'));
    }

    public function test_a_direct_post_to_the_apply_endpoint_is_refused_with_the_generic_error(): void
    {
        $campaign = $this->keeperCampaign();
        $token = app(PublicRecruitmentLinkService::class)->generate($campaign, $this->hr, now()->addDays(10))['token'];

        $this->post(route('careers.submit', $token), [
            'locale' => 'en',
            'submission_key' => bin2hex(random_bytes(32)),
            'answers' => ['full_name' => 'Someone', 'email' => 'someone@example.com', 'privacy_consent' => '1'],
        ])
            ->assertStatus(422)
            ->assertSee(__('careers.errors.generic', [], 'en'));

        $this->assertSame(0, RecruitmentApplication::query()->count());
        $this->assertSame(0, RecruitmentApplicant::query()->count());
    }

    public function test_a_campaign_in_another_mode_cannot_have_a_link_without_a_form(): void
    {
        $campaign = $this->keeperCampaign();
        $campaign->forceFill(['link_mode' => HiringCampaign::PUBLIC_OPEN])->save();

        $this->expectException(DomainException::class);
        app(PublicRecruitmentLinkService::class)->generate($campaign->fresh(), $this->hr, now()->addDays(10), HiringCampaign::NO_APPLICATION);
    }

    // ------------------------------------------------------------------
    // Add candidate
    // ------------------------------------------------------------------

    public function test_hr_adds_a_new_person_straight_onto_the_shortlist(): void
    {
        $campaign = $this->keeperCampaign();

        $application = $this->add($campaign, [
            'full_name' => '  Rana   Haddad ',
            'phone' => '٠٩٤٤١٢٣٤٥٦',
        ], note: 'Recommended by the parish.');

        $this->assertSame(RecruitmentApplicationStatus::Shortlisted, $application->status);
        $this->assertSame($this->hr->id, (int) $application->added_by_user_id);
        $this->assertTrue($application->wasAddedByHr());
        $this->assertNull($application->form_version_id);
        $this->assertNull($application->public_link_id);
        $this->assertNull($application->email_normalized);
        $this->assertNotNull($application->submitted_at);

        $applicant = $application->applicant;
        $this->assertSame('Rana Haddad', $applicant->full_name);
        $this->assertSame('0944123456', $applicant->phone_normalized);
        $this->assertSame(RecruitmentManualApplicantService::SOURCE, $applicant->source);
        $this->assertSame($this->homs->id, (int) $applicant->city_id);
        $this->assertNull($applicant->email_normalized);

        $decision = RecruitmentApplicationDecision::query()->where('application_id', $application->id)->sole();
        $this->assertSame(RecruitmentApplicationStatus::Submitted, $decision->from_status);
        $this->assertSame(RecruitmentApplicationStatus::Shortlisted, $decision->to_status);
        $this->assertSame(RecruitmentApplicationStatusService::REASON_ADDED_BY_HR, $decision->reason_code);
        $this->assertSame($this->hr->id, (int) $decision->decided_by_user_id);

        $this->assertSame(1, $application->notes()->count());
    }

    public function test_a_returning_person_is_matched_by_email_or_by_phone(): void
    {
        $previous = $this->makeCampaignIn($this->homs);
        $known = $this->makeApplicant('Known Person', $this->homs);
        $known->forceFill([
            'phone_normalized' => '0933000111',
            'identity_key_hash' => app(RecruitmentApplicantIdentityService::class)->identityKeyHash($known->email_normalized),
            'retention_until' => now()->addMonth(),
        ])->save();
        $this->applyTo($previous, $known);

        $byPhone = $this->add($this->keeperCampaign(), ['full_name' => 'Known P.', 'phone' => '0933 000 111']);
        $this->assertSame($known->id, (int) $byPhone->applicant_id);
        // A new application restarts the retention clock.
        $this->assertNull($known->fresh()->retention_until);

        $byEmail = $this->add($this->keeperCampaign(), [
            'full_name' => 'Known Person', 'phone' => '0999999999', 'email' => strtoupper($known->email_normalized),
        ]);
        $this->assertSame($known->id, (int) $byEmail->applicant_id);
        $this->assertSame($known->email_normalized, $byEmail->email_normalized);

        $this->assertSame(1, RecruitmentApplicant::query()->count());
    }

    /** Two people sharing one number cannot be told apart: a new person is made. */
    public function test_a_phone_shared_by_two_people_matches_neither(): void
    {
        foreach (['First Holder', 'Second Holder'] as $name) {
            $this->makeApplicant($name, $this->homs)->forceFill(['phone_normalized' => '0933000222'])->save();
        }

        $application = $this->add($this->keeperCampaign(), ['full_name' => 'Third', 'phone' => '0933000222']);

        $this->assertSame(3, RecruitmentApplicant::query()->count());
        $this->assertSame('Third', $application->applicant->full_name);
    }

    public function test_the_same_person_cannot_be_added_twice_to_one_campaign(): void
    {
        $campaign = $this->keeperCampaign();
        $this->add($campaign, ['full_name' => 'Rana Haddad', 'phone' => '0944123456']);

        try {
            $this->add($campaign, ['full_name' => 'Rana H.', 'phone' => '0944 123 456']);
            $this->fail('The same person was added twice.');
        } catch (ValidationException $exception) {
            $this->assertSame([__('recruitment-applicant.add_candidate.duplicate')], $exception->errors()['fullName']);
        }

        $this->assertSame(1, RecruitmentApplication::query()->count());
    }

    public function test_the_form_is_validated(): void
    {
        $campaign = $this->keeperCampaign();

        try {
            $this->add($campaign, ['full_name' => ' ', 'phone' => '12345', 'email' => 'not-an-email']);
            $this->fail('An empty name and a bad phone were accepted.');
        } catch (ValidationException $exception) {
            $this->assertEqualsCanonicalizing(['fullName', 'phone', 'email'], array_keys($exception->errors()));
        }

        $this->assertSame(0, RecruitmentApplication::query()->count());
    }

    public function test_hr_outside_the_scope_cannot_add_a_candidate(): void
    {
        $campaign = $this->keeperCampaign();
        $damascusHr = $this->hr($this->makeCity('DMS', '003'));

        try {
            app(RecruitmentManualApplicantService::class)->add($damascusHr, $campaign, ['full_name' => 'X', 'phone' => '0944123456']);
            $this->fail('HR of another city added a candidate.');
        } catch (AuthorizationException) {
        }

        $this->actingAs($damascusHr);
        Livewire::test(AddCandidate::class, ['campaignId' => $campaign->id])->assertNotFound();

        $this->assertSame(0, RecruitmentApplication::query()->count());
    }

    public function test_a_user_without_the_manage_permission_cannot_add_a_candidate(): void
    {
        $campaign = $this->keeperCampaign();
        $viewer = $this->makeUser($this->homs, 'HR-HMS-viewer', ['recruitment-campaigns.view', 'recruitment-applicants.view']);

        $this->expectException(AuthorizationException::class);
        app(RecruitmentManualApplicantService::class)->add($viewer, $campaign, ['full_name' => 'X', 'phone' => '0944123456']);
    }

    public function test_a_campaign_in_another_mode_or_not_open_takes_no_added_candidate(): void
    {
        $public = $this->makeCampaignIn($this->homs);

        try {
            $this->add($public, ['full_name' => 'X', 'phone' => '0944123456']);
            $this->fail('A public campaign took an added candidate.');
        } catch (ValidationException $exception) {
            $this->assertSame([__('recruitment-applicant.add_candidate.wrong_mode')], $exception->errors()['campaign']);
        }

        $closed = $this->keeperCampaign(HiringCampaignStatus::Closed);

        try {
            $this->add($closed, ['full_name' => 'X', 'phone' => '0944123456']);
            $this->fail('A closed campaign took an added candidate.');
        } catch (ValidationException $exception) {
            $this->assertSame([__('recruitment-applicant.add_candidate.not_open')], $exception->errors()['campaign']);
        }

        $this->assertSame(0, RecruitmentApplication::query()->count());
    }

    public function test_the_cv_goes_into_quarantine_like_any_other(): void
    {
        $application = $this->add($this->keeperCampaign(), ['full_name' => 'Rana Haddad', 'phone' => '0944123456'], $this->pdf());

        $file = RecruitmentApplicantFile::query()->where('application_id', $application->id)->sole();
        $this->assertSame(RecruitmentApplicantFile::TYPE_CV, $file->file_type);
        $this->assertSame(RecruitmentFileScanStatus::Pending, $file->scan_status);
    }

    public function test_the_form_on_the_applicants_list_adds_a_candidate(): void
    {
        $campaign = $this->keeperCampaign();
        $this->actingAs($this->hr);

        Livewire::test(Index::class, ['activeCampaignId' => $campaign->id])
            ->assertSee('data-add-candidate', false);

        // Not on a campaign in another mode.
        Livewire::test(Index::class, ['activeCampaignId' => $this->makeCampaignIn($this->homs)->id])
            ->assertDontSee('data-add-candidate', false);

        Livewire::test(AddCandidate::class, ['campaignId' => $campaign->id])
            ->call('open')
            ->assertSet('formOpen', true)
            ->set('fullName', 'Rana Haddad')
            ->set('phone', '0944123456')
            ->set('note', 'Knows the neighbourhood.')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('formOpen', false)
            ->assertDispatched('recruitment-decisions-changed');

        $this->assertSame(RecruitmentApplicationStatus::Shortlisted, RecruitmentApplication::query()->sole()->status);

        Livewire::test(AddCandidate::class, ['campaignId' => $campaign->id])
            ->call('open')
            ->set('fullName', 'Rana Haddad')
            ->set('phone', '0944123456')
            ->call('save')
            ->assertHasErrors(['fullName'])
            ->assertSet('formOpen', true);
    }

    /** A new interviews-only campaign has no applications yet, and must still be pickable. */
    public function test_the_campaign_picker_lists_an_interviews_only_campaign_before_it_has_candidates(): void
    {
        $keeper = $this->keeperCampaign();
        $empty = $this->makeCampaignIn($this->homs);
        $elsewhere = $this->makeCampaignIn($this->makeCity('DMS', '003'));
        $elsewhere->forceFill(['link_mode' => HiringCampaign::NO_APPLICATION])->save();

        $options = app(RecruitmentApplicationFilters::class)->campaignOptions($this->hr);

        $this->assertArrayHasKey($keeper->id, $options);
        $this->assertArrayNotHasKey($empty->id, $options);
        $this->assertArrayNotHasKey($elsewhere->id, $options);
    }

    /** Every screen renders an application that has no answers. */
    public function test_the_applicant_page_renders_without_answers(): void
    {
        $application = $this->add($this->keeperCampaign(), ['full_name' => 'Rana Haddad', 'phone' => '0944123456']);
        $this->actingAs($this->hr);

        Livewire::test(Show::class, ['applicantId' => $application->applicant_id])
            ->assertOk()
            ->assertSee(__('recruitment-applicant.add_candidate.no_answers'))
            ->assertSee(__('recruitment-applicant.add_candidate.history'));
    }

    // ------------------------------------------------------------------
    // After adding
    // ------------------------------------------------------------------

    public function test_an_interview_can_be_scheduled_straight_away(): void
    {
        $application = $this->add($this->keeperCampaign(), ['full_name' => 'Rana Haddad', 'phone' => '0944123456']);

        $interview = app(RecruitmentInterviewSchedulingService::class)->schedule($this->hr, $application, [
            'type' => RecruitmentInterviewType::Hr,
            'startsAt' => now()->addDays(3)->setTime(10, 0)->format('Y-m-d\TH:i'),
            'duration' => 45,
            'locationType' => 'in_person',
            'locationValue' => 'Homs center',
            'meetingUrl' => null,
            'participants' => [],
        ]);

        $this->assertSame($application->id, (int) $interview->application_id);
        $this->assertSame(RecruitmentApplicationStatus::InterviewScheduled, $application->fresh()->status);
    }

    public function test_the_ranking_and_the_silent_archive_skip_the_campaign(): void
    {
        $campaign = $this->keeperCampaign();
        $this->add($campaign, ['full_name' => 'First', 'phone' => '0944000001']);
        $this->add($campaign, ['full_name' => 'Second', 'phone' => '0944000002']);

        $campaign->forceFill(['status' => HiringCampaignStatus::Closed])->save();
        $result = app(AutoShortlistService::class)->run($campaign->fresh());

        $this->assertSame(AutoShortlistService::EXCLUDED, $result['outcome']);
        $this->assertSame(2, RecruitmentApplication::query()->where('status', RecruitmentApplicationStatus::Shortlisted)->count());
        $this->assertSame(0, RecruitmentApplication::query()->where('status', RecruitmentApplicationStatus::Archived)->count());
    }

    public function test_the_funnel_report_counts_added_candidates_under_their_own_source(): void
    {
        $this->add($this->keeperCampaign(), ['full_name' => 'First', 'phone' => '0944000001']);
        $this->applyTo($this->makeCampaignIn($this->homs), $this->makeApplicant('Applied Online', $this->homs));

        $sources = (new RecruitmentFunnelReport($this->hr, 0))->build()['bySource']->keyBy('key');

        $this->assertSame(1, $sources[RecruitmentManualApplicantService::SOURCE]['count']);
        $this->assertSame(__('recruitment-applicant.sources.hr_added'), $sources[RecruitmentManualApplicantService::SOURCE]['label']);
        $this->assertSame(1, $sources['public_link']['count']);
    }

    /** The privacy constraint: the retention sweep treats an added candidate like any other. */
    public function test_the_retention_sweep_anonymizes_an_added_candidate_like_any_other(): void
    {
        config(['recruitment-privacy.retention.enforce' => true]);
        $application = $this->add($this->keeperCampaign(), ['full_name' => 'Rana Haddad', 'phone' => '0944123456'], $this->pdf());

        // Rejected two years ago: past any retention period.
        DB::table('recruitment_applications')->where('id', $application->id)->update(['status' => RecruitmentApplicationStatus::Rejected]);
        DB::table('recruitment_application_decisions')->insert([
            'application_id' => $application->id,
            'from_status' => RecruitmentApplicationStatus::Shortlisted,
            'to_status' => RecruitmentApplicationStatus::Rejected,
            'reason_code' => 'other',
            'decided_by_user_id' => $this->hr->id,
            'decided_at' => now()->subYears(2),
            'created_at' => now()->subYears(2),
        ]);
        DB::table('recruitment_application_decisions')->where('application_id', $application->id)->update(['decided_at' => now()->subYears(2)]);

        $stats = app(RecruitmentRetentionService::class)->sweep();

        $this->assertSame(1, $stats['anonymized']);
        $applicant = $application->applicant->fresh();
        $this->assertNotNull($applicant->anonymized_at);
        $this->assertSame('[anonymized]', $applicant->full_name);
        $this->assertNull($applicant->phone_normalized);
        $this->assertSame(1, RecruitmentPrivacyAudit::query()->where('action', 'anonymization')->count());

        // Added again later, the person starts a new record; the old one stays anonymous.
        $again = $this->add($this->keeperCampaign(), ['full_name' => 'Rana Haddad', 'phone' => '0944123456']);
        $this->assertNotSame($applicant->id, (int) $again->applicant_id);
        $this->assertSame('[anonymized]', $applicant->fresh()->full_name);
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function hr(City $city): User
    {
        return $this->makeUser($city, 'HR-'.$city->slug, array_values(array_unique([
            ...AccessPermissionCatalog::roleGrantableNames(),
            'recruitment-campaigns.view',
            'recruitment-campaigns.manage',
            ...array_map(
                fn (string $action): string => "recruitment-applicants.{$action}",
                config('access-control.groups.recruitment-applicants'),
            ),
        ])));
    }

    private function keeperCampaign(int $status = HiringCampaignStatus::Open, bool $withPost = true): HiringCampaign
    {
        $campaign = $this->makeCampaignIn($this->homs, $status, 'Center keeper');
        $campaign->forceFill(['link_mode' => HiringCampaign::NO_APPLICATION])->save();

        if ($withPost) {
            $this->publishPost($campaign);
        }

        return $campaign->fresh();
    }

    private function publishPost(HiringCampaign $campaign): void
    {
        $post = JobPost::query()->forceCreate([
            'campaign_id' => $campaign->id, 'status' => 'published', 'created_by_user_id' => $this->hr->id,
        ]);
        $version = $post->versions()->create([
            'version_no' => 1,
            'title_en' => 'Center keeper',
            'title_ar' => 'مدبرة مركز',
            'body_en' => 'Looking after the center.',
            'body_ar' => 'رعاية المركز.',
            'public_payload_json' => ['template' => 'hope_center_hiring_v1', 'city' => 'HOMS', 'program' => 'DISC', 'job_title' => 'Center keeper', 'outputs' => []],
            'status' => 'published',
            'published_at' => now(),
        ]);
        $post->forceFill(['current_version_id' => $version->id])->save();
    }

    /** An open seat with no campaign on it, for the create form. */
    private function freeVacancy(string $titleEn, string $titleAr): int
    {
        $campaign = $this->makeCampaignIn($this->homs);
        $campaign->vacancy->position->forceFill(['title_en' => $titleEn, 'title_ar' => $titleAr])->save();
        $vacancyId = (int) $campaign->vacancy_id;
        $campaign->delete();

        return $vacancyId;
    }

    private function add(HiringCampaign $campaign, array $data, ?UploadedFile $cv = null, ?string $note = null): RecruitmentApplication
    {
        return app(RecruitmentManualApplicantService::class)->add($this->hr, $campaign, $data, $cv, $note);
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<<>>\n%%EOF\n");
    }
}
