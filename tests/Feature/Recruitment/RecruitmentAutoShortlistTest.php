<?php

namespace Tests\Feature\Recruitment;

use App\Enums\HiringCampaignStatus;
use App\Enums\RecruitmentApplicationStatus as Status;
use App\Enums\RecruitmentCampaignLinkMode;
use App\Enums\RecruitmentFileScanStatus;
use App\Jobs\SendRecruitmentRejectionNotice;
use App\Livewire\Recruitment\Applicants\Show;
use App\Models\City;
use App\Models\HiringCampaign;
use App\Models\RecruitmentAiScreening;
use App\Models\RecruitmentApplicantFile;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentApplicationDecision;
use App\Models\RecruitmentCvAnalysis;
use App\Models\RecruitmentRejectionNotice;
use App\Models\RecruitmentRequestPositionDetail;
use App\Models\RecruitmentRequestVersion;
use App\Models\User;
use App\Services\HiringCampaignService;
use App\Services\Recruitment\AutoShortlistService;
use App\Services\RecruitmentApplicationStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\BuildsRecruitmentApplications;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * M4: when a campaign closes, the best-matching submitted applications fill
 * the shortlist up to recruitment.cv.shortlist_limit and the rest are
 * archived without a rejection notice.
 */
class RecruitmentAutoShortlistTest extends TestCase
{
    use BuildsRecruitmentApplications, CreatesHrFixtures, RefreshDatabase;

    private City $homs;

    private HiringCampaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');

        $this->homs = $this->makeCity('HMS', '002');
        $this->campaign = $this->campaignWithKeywords();
    }

    // ------------------------------------------------------------------
    // Idempotency and the cut (written before the ranking)
    // ------------------------------------------------------------------

    public function test_a_second_run_changes_nothing(): void
    {
        config(['recruitment.cv.shortlist_limit' => 2]);
        $this->scored([90, 70, 50, 30]);
        $this->close();

        $first = RecruitmentApplication::query()->orderBy('id')->pluck('status', 'id')->all();
        $decisions = RecruitmentApplicationDecision::query()->count();

        $again = app(AutoShortlistService::class)->run($this->campaign);

        $this->assertSame(AutoShortlistService::NOTHING_TO_DO, $again['outcome']);
        $this->assertSame($first, RecruitmentApplication::query()->orderBy('id')->pluck('status', 'id')->all());
        $this->assertSame($decisions, RecruitmentApplicationDecision::query()->count());
    }

    public function test_a_tie_at_the_cut_goes_to_the_earlier_submission(): void
    {
        config(['recruitment.cv.shortlist_limit' => 2]);
        [$top, $later, $earlier] = $this->scored([90, 60, 60], submittedDaysAgo: [1, 1, 5]);

        $this->close();

        $this->assertSame(Status::Shortlisted, $top->fresh()->status);
        $this->assertSame(Status::Shortlisted, $earlier->fresh()->status);
        $this->assertSame(Status::Archived, $later->fresh()->status);
    }

    // ------------------------------------------------------------------
    // Ranking
    // ------------------------------------------------------------------

    public function test_the_best_fill_the_shortlist_and_the_rest_are_archived_by_the_system(): void
    {
        config(['recruitment.cv.shortlist_limit' => 3]);
        $applications = $this->scored([40, 90, 10, 80, 60]);

        $this->close();

        $this->assertSame(
            [Status::Archived, Status::Shortlisted, Status::Archived, Status::Shortlisted, Status::Shortlisted],
            array_map(fn (RecruitmentApplication $application): string => $application->fresh()->status, $applications),
        );

        $decision = RecruitmentApplicationDecision::query()->where('application_id', $applications[1]->id)->sole();
        $this->assertNull($decision->decided_by_user_id);
        $this->assertSame(RecruitmentApplicationStatusService::REASON_AUTO_SHORTLIST, $decision->reason_code);
        $this->assertSame('90/100 · 1/5', $decision->reason_text);

        $summary = $this->campaign->fresh()->auto_shortlist_summary_json;
        $this->assertSame([3, 2], [$summary['shortlisted'], $summary['archived']]);
        $this->assertNotNull($this->campaign->fresh()->auto_shortlist_ran_at);
    }

    public function test_the_ai_score_weighs_sixty_percent_and_a_cv_without_one_keeps_its_rules_score(): void
    {
        config(['recruitment.cv.shortlist_limit' => 2, 'recruitment.cv.score_blend' => ['ai' => 60, 'rules' => 40]]);
        // Rules alone would keep the first two; the AI disagrees on the second.
        [$strong, $padded, $plain, $failed] = $this->scored([90, 80, 50, 70]);
        $this->aiScore($strong, 80);   // 0.6 × 80 + 0.4 × 90 = 84
        $this->aiScore($padded, 20);   // 0.6 × 20 + 0.4 × 80 = 44
        $this->aiScore($plain, 90);    // 0.6 × 90 + 0.4 × 50 = 74
        RecruitmentAiScreening::query()->create(['application_id' => $failed->id, 'status' => RecruitmentAiScreening::FAILED]); // 70, rules alone

        $this->close();

        $this->assertSame(
            [Status::Shortlisted, Status::Archived, Status::Shortlisted, Status::Archived],
            [$strong->fresh()->status, $padded->fresh()->status, $plain->fresh()->status, $failed->fresh()->status],
        );
        $this->assertSame([84, '2+ai'], [$strong->fresh()->match_score, $strong->fresh()->match_score_version]);
        $this->assertSame([70, '2'], [$failed->fresh()->match_score, $failed->fresh()->match_score_version]);
        $this->assertSame('84/100 · 1/4', RecruitmentApplicationDecision::query()->where('application_id', $strong->id)->sole()->reason_text);
    }

    public function test_applications_already_on_the_shortlist_take_seats(): void
    {
        config(['recruitment.cv.shortlist_limit' => 3]);
        // On the shortlist already, e.g. from an earlier run of a reopened campaign.
        $handPicked = $this->applyTo($this->campaign, $this->makeApplicant('Seated Sami'), ['status' => Status::Shortlisted]);
        $rest = $this->scored([90, 80, 70]);

        $this->close();

        $this->assertSame(Status::Shortlisted, $handPicked->fresh()->status);
        $this->assertSame(
            [Status::Shortlisted, Status::Shortlisted, Status::Archived],
            array_map(fn (RecruitmentApplication $application): string => $application->fresh()->status, $rest),
        );
    }

    public function test_hr_cannot_screen_a_submitted_application_by_hand(): void
    {
        [$application] = $this->scored([50]);
        $service = app(RecruitmentApplicationStatusService::class);

        $this->assertSame([], $service->targets($application));

        foreach ([Status::Shortlisted, Status::Rejected, Status::Archived] as $to) {
            try {
                $service->change($this->hr(), $application, Status::Submitted, $to, 'A reason long enough to pass.', $service->rejectionReasons()[0]);
                $this->fail("A manual move to {$to} should be refused.");
            } catch (\Illuminate\Validation\ValidationException) {
                $this->assertSame(Status::Submitted, $application->fresh()->status);
            }
        }

        $outcome = $service->bulkReject($this->hr(), [$application->id], $service->rejectionReasons()[0], null, false);
        $this->assertSame([0, 1], [$outcome['rejected'], $outcome['ineligible']]);
    }

    public function test_a_reopened_rejection_goes_back_to_the_shortlist(): void
    {
        $application = $this->applyTo($this->campaign, $this->makeApplicant('Rejected Rami'), ['status' => Status::Shortlisted]);
        $service = app(RecruitmentApplicationStatusService::class);
        $service->change($this->hr(), $application, Status::Shortlisted, Status::Rejected, null, $service->rejectionReasons()[0]);

        $this->assertSame([Status::Shortlisted], $service->targets($application->fresh()));
    }

    public function test_zero_scores_are_archived_even_when_seats_are_left(): void
    {
        $applications = $this->scored([0, 50, 0, 30]);

        $result = $this->close();

        $this->assertSame(
            [Status::Archived, Status::Shortlisted, Status::Archived, Status::Shortlisted],
            array_map(fn (RecruitmentApplication $application): string => $application->fresh()->status, $applications),
        );
        $this->assertSame([AutoShortlistService::RAN, 2, 2], [$result['outcome'], $result['shortlisted'], $result['archived']]);
    }

    public function test_a_full_shortlist_archives_every_candidate(): void
    {
        config(['recruitment.cv.shortlist_limit' => 1]);
        $this->applyTo($this->campaign, $this->makeApplicant('Seated Sami'), ['status' => Status::Shortlisted]);
        $late = $this->scored([90, 0]);

        $this->close();

        $this->assertSame([Status::Archived, Status::Archived], array_map(fn ($a) => $a->fresh()->status, $late));
    }

    public function test_no_bulk_limit_truncates_the_run(): void
    {
        config(['recruitment.cv.shortlist_limit' => 3, 'recruitment.decisions.bulk_limit' => 5]);
        $this->scored([10, 20, 30, 40, 50, 60, 70, 80]);

        $this->close();

        $this->assertSame(3, RecruitmentApplication::query()->where('status', Status::Shortlisted)->count());
        $this->assertSame(5, RecruitmentApplication::query()->where('status', Status::Archived)->count());
    }

    public function test_an_open_campaign_is_not_ranked(): void
    {
        $this->scored([90]);

        $result = app(AutoShortlistService::class)->run($this->campaign);

        $this->assertSame(AutoShortlistService::NOT_CLOSED, $result['outcome']);
        $this->assertSame(0, RecruitmentApplicationDecision::query()->count());
    }

    public function test_an_old_request_with_no_criteria_shortlists_the_earliest(): void
    {
        config(['recruitment.cv.shortlist_limit' => 2]);
        $this->campaign = $this->makeCampaignIn($this->homs);
        [$late, $first, $second] = $this->scored([90, 0, 0], submittedDaysAgo: [1, 9, 5]);

        $result = $this->close();

        $this->assertSame(AutoShortlistService::NO_CRITERIA, $result['outcome']);
        $this->assertSame(
            [Status::Archived, Status::Shortlisted, Status::Shortlisted],
            [$late->fresh()->status, $first->fresh()->status, $second->fresh()->status],
        );
        $this->assertSame('1/3', RecruitmentApplicationDecision::query()->where('application_id', $first->id)->value('reason_text'));
    }

    public function test_an_excluded_link_mode_is_never_ranked(): void
    {
        config(['recruitment.cv.auto_shortlist_excluded_modes' => [RecruitmentCampaignLinkMode::PublicOpen]]);
        $this->scored([90]);

        $result = $this->close();

        $this->assertSame(AutoShortlistService::EXCLUDED, $result['outcome']);
        $this->assertSame(0, RecruitmentApplicationDecision::query()->count());
    }

    public function test_a_reopened_campaign_ranks_only_its_new_applications_on_the_seats_left(): void
    {
        config(['recruitment.cv.shortlist_limit' => 2]);
        [$first] = $this->scored([80]);
        $this->close();
        $this->assertSame(Status::Shortlisted, $first->fresh()->status);

        $this->campaign->forceFill(['status' => HiringCampaignStatus::Open])->save();
        $new = $this->scored([90, 70]);
        $this->close();

        $this->assertSame(Status::Shortlisted, $first->fresh()->status);
        $this->assertSame([Status::Shortlisted, Status::Archived], array_map(fn ($a) => $a->fresh()->status, $new));
    }

    // ------------------------------------------------------------------
    // Waiting for CVs, the triggers, and silence
    // ------------------------------------------------------------------

    public function test_ranking_waits_for_cvs_still_being_read_then_goes_ahead(): void
    {
        config(['recruitment.cv.shortlist_limit' => 1]);
        [$scored] = $this->scored([60]);
        $pending = $this->applyTo($this->campaign, $this->makeApplicant('Pending Pat'));
        $this->cvFile($pending, RecruitmentFileScanStatus::Pending);

        $result = $this->close();

        $this->assertSame(AutoShortlistService::WAITING, $result['outcome']);
        $this->assertSame([$pending->id], $result['missing_cvs']);
        $this->assertSame(Status::Submitted, $scored->fresh()->status);
        $this->assertNotNull($this->campaign->fresh()->auto_shortlist_pending_since);

        $this->travel(23)->hours();
        $this->artisan('recruitment:auto-shortlist')->assertSuccessful();
        $this->assertSame(Status::Submitted, $scored->fresh()->status);

        $this->travel(2)->hours();
        $this->artisan('recruitment:auto-shortlist')->assertSuccessful();

        $this->assertSame(Status::Shortlisted, $scored->fresh()->status);
        $this->assertSame(Status::Archived, $pending->fresh()->status);
        $this->assertSame([$pending->id], $this->campaign->fresh()->auto_shortlist_summary_json['missing_cvs']);
    }

    public function test_closing_by_hand_ranks_at_once(): void
    {
        config(['recruitment.cv.shortlist_limit' => 1]);
        [$best, $other] = $this->scored([90, 10]);
        $hr = $this->makeUser($this->homs, 'HR-HMS', ['recruitment-campaigns.manage']);

        app(HiringCampaignService::class)->close($hr, $this->campaign, 'Enough applicants.');

        $this->assertSame(Status::Shortlisted, $best->fresh()->status);
        $this->assertSame(Status::Archived, $other->fresh()->status);
    }

    public function test_an_expired_campaign_is_ranked(): void
    {
        config(['recruitment.cv.shortlist_limit' => 1]);
        [$best, $other] = $this->scored([90, 10]);
        $this->campaign->forceFill(['ends_at' => now()->subMinute()])->save();

        $this->artisan('recruitment:sync-campaign-states')->assertSuccessful();

        $this->assertSame(HiringCampaignStatus::Expired, (int) $this->campaign->fresh()->status);
        $this->assertSame(Status::Shortlisted, $best->fresh()->status);
        $this->assertSame(Status::Archived, $other->fresh()->status);
    }

    public function test_archiving_sends_no_rejection_notice_and_no_mail(): void
    {
        Bus::fake();
        Mail::fake();
        Notification::fake();
        config(['recruitment.cv.shortlist_limit' => 1]);
        $this->scored([90, 50, 20]);

        $this->close();

        $this->assertSame(2, RecruitmentApplication::query()->where('status', Status::Archived)->count());
        Bus::assertNotDispatched(SendRecruitmentRejectionNotice::class);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        $this->assertSame(0, RecruitmentRejectionNotice::query()->count());
    }

    public function test_hr_brings_an_archived_applicant_back_with_a_reason(): void
    {
        config(['recruitment.cv.shortlist_limit' => 1]);
        [, $archived] = $this->scored([90, 40]);
        $this->close();
        $this->assertSame(Status::Archived, $archived->fresh()->status);

        $this->actingAs($this->hr());
        Livewire::test(Show::class, ['applicantId' => $archived->applicant_id])
            ->call('beginStatusChange', $archived->id, Status::Shortlisted)
            ->set('statusReason', 'short')
            ->call('changeStatus')
            ->assertHasErrors('statusReason')
            ->set('statusReason', 'Strong field experience the CV reader missed.')
            ->call('changeStatus')
            ->assertHasNoErrors();

        $this->assertSame(Status::Shortlisted, $archived->fresh()->status);
    }

    public function test_the_history_and_the_campaign_page_say_what_the_system_did(): void
    {
        config(['recruitment.cv.shortlist_limit' => 1]);
        [$best] = $this->scored([90, 40]);
        $this->close();
        $this->actingAs($this->makeUser($this->homs, 'HR-HMS', [
            'recruitment-campaigns.view', 'recruitment-campaigns.manage',
            ...array_map(fn (string $action): string => "recruitment-applicants.{$action}", config('access-control.groups.recruitment-applicants')),
        ]));

        Livewire::test(Show::class, ['applicantId' => $best->applicant_id])
            ->assertSee(__('recruitment-applicant.match.system'))
            ->assertSee(__('recruitment-applicant.match.auto_reason', ['figures' => '90/100 · 1/2']));

        Livewire::test(\App\Livewire\Recruitment\Campaigns\Show::class, ['campaignId' => $this->campaign->id])
            ->assertSee(__('recruitment-campaign.auto_shortlist.title'))
            ->assertSee(__('recruitment-campaign.auto_shortlist.ran_help', ['limit' => 1]));
    }

    public function test_the_campaign_page_says_when_the_shortlist_is_waiting(): void
    {
        $pending = $this->applyTo($this->campaign, $this->makeApplicant('Pending Pat'));
        $this->cvFile($pending, RecruitmentFileScanStatus::Pending);
        $this->close();
        $this->actingAs($this->makeUser($this->homs, 'HR-HMS', ['recruitment-campaigns.view', 'recruitment-campaigns.manage']));

        Livewire::test(\App\Livewire\Recruitment\Campaigns\Show::class, ['campaignId' => $this->campaign->id])
            ->assertSee(__('recruitment-campaign.auto_shortlist.waiting'));
    }

    public function test_hr_cannot_archive_by_hand(): void
    {
        [$application] = $this->scored([50]);

        $this->assertNotContains(Status::Archived, app(RecruitmentApplicationStatusService::class)->targets($application));
    }

    // ------------------------------------------------------------------

    private function campaignWithKeywords(): HiringCampaign
    {
        $campaign = $this->makeCampaignIn($this->homs);
        $request = $campaign->vacancy->createdFromRequest;
        $version = RecruitmentRequestVersion::query()->forceCreate([
            'request_id' => $request->id,
            'version_no' => 1,
            'snapshot_json' => [],
            'created_by_user_id' => $request->requester_user_id,
            'submitted_at' => now(),
        ]);
        RecruitmentRequestPositionDetail::query()->forceCreate([
            'request_version_id' => $version->id,
            'required_skills' => "Excel\nAccounting",
        ]);

        return $campaign;
    }

    /**
     * Applications whose read CV gives exactly these scores (keywords only:
     * the request names keywords and nothing else, so score = matched share).
     *
     * @param  array<int, int>  $scores  multiples of 10 from 0 to 100
     * @param  array<int, int>  $submittedDaysAgo
     * @return array<int, RecruitmentApplication>
     */
    private function scored(array $scores, array $submittedDaysAgo = []): array
    {
        static $n = 0;

        return array_map(function (int $score, int $i) use ($submittedDaysAgo, &$n): RecruitmentApplication {
            $application = $this->applyTo($this->campaign, $this->makeApplicant('Applicant '.(++$n)), [
                'submitted_at' => now()->subDays($submittedDaysAgo[$i] ?? 1)->subSeconds($n),
            ]);
            $file = $this->cvFile($application, RecruitmentFileScanStatus::Clean);
            RecruitmentCvAnalysis::query()->forceCreate([
                'file_id' => $file->id,
                'application_id' => $application->id,
                'status' => RecruitmentCvAnalysis::COMPLETED,
                'analyzer_version' => 'test',
                'comparison_json' => [
                    'experience' => ['outcome' => 'not_applicable'],
                    'education' => ['outcome' => 'not_applicable'],
                    'skills' => ['outcome' => 'assessed', 'matched' => $score / 10, 'total' => 10, 'items' => []],
                ],
                'analyzed_at' => now(),
            ]);

            return $application;
        }, $scores, array_keys($scores));
    }

    private function aiScore(RecruitmentApplication $application, int $score): void
    {
        RecruitmentAiScreening::query()->create([
            'application_id' => $application->id,
            'status' => RecruitmentAiScreening::COMPLETED,
            'score' => $score,
            'suggestion' => RecruitmentAiScreening::SUGGEST_REVIEW,
            'screened_at' => now(),
        ]);
    }

    private function cvFile(RecruitmentApplication $application, string $scanStatus): RecruitmentApplicantFile
    {
        return RecruitmentApplicantFile::query()->forceCreate([
            'applicant_id' => $application->applicant_id,
            'application_id' => $application->id,
            'file_type' => RecruitmentApplicantFile::TYPE_CV,
            'scan_status' => $scanStatus,
            'uploaded_at' => now(),
        ]);
    }

    /** @return array{outcome: string, shortlisted: int, archived: int, left_for_hr: int, missing_cvs: array<int, int>} */
    private function close(): array
    {
        $this->campaign->forceFill(['status' => HiringCampaignStatus::Closed])->save();

        return app(AutoShortlistService::class)->run($this->campaign->fresh());
    }

    private function hr(): User
    {
        return $this->makeUser($this->homs, 'HR-HMS', [
            'recruitment-campaigns.view',
            ...array_map(
                fn (string $action): string => "recruitment-applicants.{$action}",
                config('access-control.groups.recruitment-applicants'),
            ),
        ]);
    }
}
