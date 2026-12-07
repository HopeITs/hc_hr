<?php

namespace Tests\Feature\Recruitment;

use App\Enums\RecruitmentApplicationStatus as AppStatus;
use App\Enums\RecruitmentInterviewStatus as Status;
use App\Jobs\SendRecruitmentInterviewNotice;
use App\Models\City;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentInterview;
use App\Models\RecruitmentInterviewEvaluation as Evaluation;
use App\Models\RecruitmentInterviewNotice as Notice;
use App\Models\RecruitmentInterviewParticipant as Participant;
use App\Models\User;
use App\Models\Vacancy;
use App\Notifications\RecruitmentAutomaticSelectionNotice;
use App\Notifications\RecruitmentInterviewParticipantNotice as ParticipantNotice;
use App\Services\ActivityLogger;
use App\Services\RecruitmentApplicationStatusService;
use App\Services\RecruitmentAutomaticSelectionService;
use App\Services\RecruitmentInterviewEvaluationService;
use App\Services\RecruitmentInterviewNoticeService;
use App\Services\RecruitmentInterviewSchedulingService;
use App\Services\RecruitmentTieBreakInterviewService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use RuntimeException;
use Tests\Concerns\BuildsRecruitmentApplications;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * M7 tie-break drafts: when automatic selection finds a tie at the seat
 * cutoff it creates one AwaitingScheduling interview per tied application
 * (no slot, no place, no panel, nothing sent). HR schedules each through
 * RecruitmentInterviewSchedulingService::scheduleDraft(), and only then do
 * the invitations go out.
 *
 * Fixture (same as RecruitmentInterviewEvaluationTest): one seat; "Candidate
 * One" ($application, interview #1 on 2026-10-06) and "Candidate Two"
 * ($other, interview #1 on 2026-10-07), both evaluated green by reviewers A
 * and B — a tie for the only seat once the second set of evaluations lands
 * (2026-10-07 11:00).
 */
class RecruitmentTieBreakDraftInterviewTest extends TestCase
{
    use BuildsRecruitmentApplications, CreatesHrFixtures, RefreshDatabase;

    private City $homs;

    private User $hr;

    private User $reviewerA;

    private User $reviewerB;

    private RecruitmentApplication $application;

    private RecruitmentApplication $other;

    private RecruitmentInterview $interview;

    private RecruitmentInterview $otherInterview;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);
        Carbon::setTestNow(Carbon::parse('2026-10-05 09:00:00', 'Europe/Istanbul'));

        $this->homs = $this->makeCity('HMS', '002');
        $this->hr = $this->hr($this->homs);
        $this->reviewerA = $this->makeUser($this->homs, 'employee');
        $this->reviewerB = $this->makeUser($this->homs, 'manager');

        $this->application = $this->applyTo($this->makeCampaignIn($this->homs), $this->makeApplicant('Candidate One'));
        $this->shortlist($this->application);
        $this->interview = $this->scheduleInterview($this->application->fresh());

        $this->other = $this->applyTo($this->application->campaign, $this->makeApplicant('Candidate Two'), ['status' => AppStatus::Shortlisted]);
        $this->otherInterview = $this->scheduleInterview($this->other, '2026-10-07T10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // 1-3: what a tie creates
    // ------------------------------------------------------------------

    public function test_a_tie_creates_one_awaiting_scheduling_draft_per_tied_candidate(): void
    {
        $this->makeTie();

        $drafts = RecruitmentInterview::query()->where('status', Status::AwaitingScheduling)->get();
        $this->assertCount(2, $drafts);
        $this->assertEqualsCanonicalizing([$this->application->id, $this->other->id], $drafts->pluck('application_id')->all());
        foreach ([$this->application, $this->other] as $candidate) {
            $this->assertSame(1, $this->draftsOf($candidate)->count());
        }
    }

    public function test_a_draft_is_linked_to_the_application_and_carries_the_round_and_baseline(): void
    {
        $this->makeTie();
        $tie = $this->vacancy()->automatic_selection_tie;

        $this->assertSame(1, $tie['round']);
        $this->assertSame(1, $tie['seats']);
        $this->assertEquals([
            $this->application->id => $this->interview->id,
            $this->other->id => $this->otherInterview->id,
        ], $tie['candidates']);

        foreach ([$this->application, $this->other] as $candidate) {
            $draft = $this->draftsOf($candidate)->sole();
            $this->assertSame($candidate->id, $draft->application->id);
            $this->assertSame($candidate->applicant_id, $draft->application->applicant_id);
            $this->assertSame($this->vacancy()->id, $draft->application->vacancy_id);
            $this->assertSame(1, $draft->tie_break_round);
            $this->assertSame((int) $tie['candidates'][$candidate->id], $draft->tie_break_after_interview_id);
            $this->assertTrue($draft->isTieBreak());
            $this->assertTrue($draft->isAwaitingScheduling());
        }
    }

    public function test_a_draft_has_no_date_time_location_meeting_link_or_participants(): void
    {
        $this->makeTie();

        foreach ($this->allDrafts() as $draft) {
            $this->assertNull($draft->scheduled_at);
            $this->assertNull($draft->ends_at);
            $this->assertNull($draft->timezone);
            $this->assertNull($draft->location_type);
            $this->assertNull($draft->location_value);
            $this->assertNull($draft->meeting_url);
            $this->assertNull($draft->slot_set_at);
            $this->assertSame(0, $draft->participants()->count());
            $this->assertSame(0, $draft->requiredParticipants()->count());
            $this->assertFalse($draft->isOpen());
        }
        // The application is not held in InterviewScheduled by a draft.
        $this->assertSame(AppStatus::Interviewed, $this->application->fresh()->status);
        $this->assertSame(AppStatus::Interviewed, $this->other->fresh()->status);
    }

    // ------------------------------------------------------------------
    // 4-5, 17: idempotency
    // ------------------------------------------------------------------

    public function test_reprocessing_the_check_creates_no_duplicate_drafts(): void
    {
        $this->makeTie();
        $before = $this->allDrafts()->pluck('id')->all();

        $selection = app(RecruitmentAutomaticSelectionService::class);
        $selection->check($this->otherInterview->fresh(), $this->hr);
        $selection->check($this->interview->fresh(), $this->hr);
        $selection->check($this->otherInterview->fresh(), $this->hr, revised: true);

        $this->assertSame($before, $this->allDrafts()->pluck('id')->all());
        $this->assertSame(1, $this->vacancy()->automatic_selection_tie['round']);
    }

    public function test_create_drafts_is_idempotent_and_the_unique_index_rejects_a_duplicate(): void
    {
        $this->makeTie();
        $tie = $this->vacancy()->automatic_selection_tie;

        $created = $this->tieBreaks()->createDrafts($this->vacancy(), $tie, $this->hr);
        $this->assertCount(0, $created);
        $this->assertCount(2, $this->allDrafts());

        $this->expectException(QueryException::class);
        RecruitmentInterview::query()->forceCreate([
            'application_id' => $this->application->id,
            'interview_number' => 99,
            'status' => Status::AwaitingScheduling,
            'tie_break_round' => 1,
            'tie_break_after_interview_id' => $this->interview->id,
            'created_by_user_id' => $this->hr->id,
        ]);
    }

    /**
     * Two invocations one after the other, each in its own transaction. True
     * parallel runs are serialised by run()'s lockForUpdate on the vacancy's
     * applications and the vacancy, with the ri_tie_break_uq unique index as
     * the backstop; SQLite has no row locks, so real parallelism is not
     * reproducible here.
     */
    public function test_two_invocations_leave_a_single_draft_per_candidate(): void
    {
        $this->makeTie();
        $tie = $this->vacancy()->automatic_selection_tie;
        DB::table('recruitment_interviews')->where('status', Status::AwaitingScheduling)->delete();

        $first = DB::transaction(fn (): Collection => $this->tieBreaks()->createDrafts($this->vacancy(), $tie, $this->hr));
        $second = DB::transaction(fn (): Collection => $this->tieBreaks()->createDrafts($this->vacancy(), $tie, $this->hr));

        $this->assertCount(2, $first);
        $this->assertCount(0, $second);
        foreach ([$this->application, $this->other] as $candidate) {
            $this->assertSame(1, $this->draftsOf($candidate)->count());
        }

        $selection = app(RecruitmentAutomaticSelectionService::class);
        DB::transaction(fn () => $selection->check($this->otherInterview->fresh(), $this->hr));
        DB::transaction(fn () => $selection->check($this->otherInterview->fresh(), $this->hr));
        $this->assertCount(2, $this->allDrafts());
    }

    // ------------------------------------------------------------------
    // 6-7: further rounds
    // ------------------------------------------------------------------

    public function test_a_persisting_tie_creates_new_round_two_drafts_and_leaves_round_one_untouched(): void
    {
        $this->makeTie();
        $roundOne = $this->allDrafts()->keyBy('application_id');

        $held = $this->runRound(8);

        $this->assertSame(2, $this->vacancy()->automatic_selection_tie['round']);
        $roundTwo = $this->allDrafts()->keyBy('application_id');
        $this->assertCount(2, $roundTwo);
        foreach ([$this->application, $this->other] as $candidate) {
            $new = $roundTwo[$candidate->id];
            $old = $roundOne[$candidate->id];
            $this->assertNotSame($old->id, $new->id);
            $this->assertSame(2, $new->tie_break_round);
            $this->assertSame($held[$candidate->id]->id, $new->tie_break_after_interview_id);
            $this->assertNotSame($old->tie_break_after_interview_id, $new->tie_break_after_interview_id);

            // Round 1's record is the held interview: same row, still round 1, its baseline unchanged.
            $old->refresh();
            $this->assertSame($held[$candidate->id]->id, $old->id);
            $this->assertSame(Status::Completed, $old->status);
            $this->assertSame(1, $old->tie_break_round);
            $this->assertSame((int) [$this->application->id => $this->interview->id, $this->other->id => $this->otherInterview->id][$candidate->id], $old->tie_break_after_interview_id);
            $this->assertSame(2, $old->evaluations()->count());
        }
    }

    public function test_the_round_reference_is_one_then_two_on_the_tie_and_its_drafts(): void
    {
        $this->makeTie();
        $this->assertSame(1, $this->vacancy()->automatic_selection_tie['round']);
        $this->assertSame([1], $this->allDrafts()->pluck('tie_break_round')->unique()->values()->all());

        $this->runRound(8);

        $this->assertSame(2, $this->vacancy()->automatic_selection_tie['round']);
        $this->assertSame([2], $this->allDrafts()->pluck('tie_break_round')->unique()->values()->all());
        $this->assertSame([1, 2], RecruitmentInterview::query()->whereNotNull('tie_break_round')
            ->distinct()->orderBy('tie_break_round')->pluck('tie_break_round')->all());
        $this->assertSame('M7 – Tie-breaking round 2', $this->allDrafts()->first()->sourceLabel('en'));
    }

    // ------------------------------------------------------------------
    // 8-10: notices
    // ------------------------------------------------------------------

    public function test_creating_drafts_sends_no_candidate_notice_job_staff_notification_or_mail(): void
    {
        $this->makeTie(function (): void {
            Notification::fake();
            Bus::fake();
            Queue::fake();
            Mail::fake();
        });

        $this->assertCount(2, $this->allDrafts());
        $this->assertSame(0, Notice::query()->whereIn('interview_id', $this->allDrafts()->modelKeys())->count());
        Bus::assertNotDispatched(SendRecruitmentInterviewNotice::class);
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSentTo([$this->reviewerA, $this->reviewerB]);
        Notification::assertNotSentTo($this->hr, ParticipantNotice::class);
        // Only the HR tie notice.
        Notification::assertSentToTimes($this->hr, RecruitmentAutomaticSelectionNotice::class, 1);
        $this->assertSame(0, DB::table('activity_log')->where('description', 'recruitment_interview.scheduled')
            ->whereIn('subject_id', $this->allDrafts()->modelKeys())->count());
        $this->assertSame(2, DB::table('activity_log')->where('description', 'recruitment_interview.drafted')->count());
    }

    public function test_scheduling_a_draft_sends_the_invitation_and_keeps_the_same_row(): void
    {
        $this->makeTie();
        Notification::fake();
        Bus::fake();
        $draft = $this->draftsOf($this->application)->sole();

        $scheduled = $this->scheduleDraft($draft, '2026-10-08', notify: true);

        $this->assertSame($draft->id, $scheduled->id);
        $scheduled->refresh();
        $this->assertSame(Status::Scheduled, $scheduled->status);
        $this->assertSame('2026-10-08 10:00', $scheduled->scheduled_at->timezone(RecruitmentInterviewSchedulingService::TIMEZONE)->format('Y-m-d H:i'));
        $this->assertSame('in_person', $scheduled->location_type);
        $this->assertSame(1, $scheduled->tie_break_round);
        $this->assertSame($this->interview->id, $scheduled->tie_break_after_interview_id);
        $this->assertSame(2, $scheduled->currentParticipants()->count());
        $this->assertSame(AppStatus::InterviewScheduled, $this->application->fresh()->status);

        $notice = Notice::query()->where('interview_id', $draft->id)->sole();
        $this->assertSame(Notice::KIND_SCHEDULED, $notice->kind);
        Bus::assertDispatchedTimes(SendRecruitmentInterviewNotice::class, 1);
        Notification::assertSentTo($this->reviewerA, ParticipantNotice::class);
        Notification::assertSentTo($this->reviewerB, ParticipantNotice::class);
        $this->assertSame(1, RecruitmentInterview::query()->where('application_id', $this->application->id)
            ->where('tie_break_round', 1)->count());
    }

    public function test_a_second_schedule_of_the_same_draft_is_refused_and_sends_nothing(): void
    {
        $this->makeTie();
        Notification::fake();
        Bus::fake();
        $draft = $this->draftsOf($this->application)->sole();
        $this->scheduleDraft($draft, '2026-10-08', notify: true);
        $sentBefore = Notification::sent($this->reviewerA, ParticipantNotice::class)->count();

        $errors = $this->assertValidationError(fn () => $this->scheduleDraft($draft, '2026-10-09', notify: true), 'interview');

        $this->assertSame([__('recruitment-applicant.interviews.errors.draft_already_scheduled')], $errors['interview']);
        $this->assertSame(1, Notice::query()->where('interview_id', $draft->id)->count());
        Bus::assertDispatchedTimes(SendRecruitmentInterviewNotice::class, 1);
        $this->assertSame($sentBefore, Notification::sent($this->reviewerA, ParticipantNotice::class)->count());
        $this->assertSame('2026-10-08', $draft->fresh()->scheduled_at->timezone(RecruitmentInterviewSchedulingService::TIMEZONE)->format('Y-m-d'));
        $this->assertSame(2, $draft->fresh()->currentParticipants()->count());
    }

    // ------------------------------------------------------------------
    // 11-12: manual scheduling and numbering
    // ------------------------------------------------------------------

    public function test_manual_scheduling_is_refused_while_a_draft_waits_and_unchanged_without_one(): void
    {
        $this->assertNull($this->interview->tie_break_round);
        $this->assertNull($this->interview->tie_break_after_interview_id);
        $this->assertSame(Status::Scheduled, $this->interview->status);
        $this->assertSame(1, $this->interview->interview_number);

        $this->makeTie();

        $errors = $this->assertValidationError(fn () => $this->scheduling()->schedule($this->hr, $this->application->fresh(), $this->slot('2026-10-09')), 'interview');
        $this->assertSame([__('recruitment-applicant.interviews.errors.draft_pending')], $errors['interview']);
        $this->assertSame(2, RecruitmentInterview::query()->where('application_id', $this->application->id)->count());

        // Another vacancy, no tie: scheduled exactly as before.
        $elsewhere = $this->applyTo($this->makeCampaignIn($this->homs, title: 'Accountant'), $this->makeApplicant('Unrelated'), ['status' => AppStatus::Shortlisted]);
        $normal = $this->scheduling()->schedule($this->hr, $elsewhere, $this->slot('2026-10-09'))->fresh();
        $this->assertSame(Status::Scheduled, $normal->status);
        $this->assertSame(1, $normal->interview_number);
        $this->assertNull($normal->tie_break_round);
        $this->assertNull($normal->tie_break_after_interview_id);
        $this->assertSame(AppStatus::InterviewScheduled, $elsewhere->fresh()->status);
    }

    public function test_a_draft_takes_the_next_number_keeps_it_when_scheduled_and_a_later_interview_follows(): void
    {
        $this->makeTie();
        $draft = $this->draftsOf($this->application)->sole();
        $this->assertSame(2, $draft->interview_number);
        $this->assertSame(2, $this->draftsOf($this->other)->sole()->interview_number);

        $scheduled = $this->scheduleDraft($draft, '2026-10-08');
        $this->assertSame(2, $scheduled->fresh()->interview_number);

        $later = $this->scheduling()->schedule($this->hr, $this->application->fresh(), $this->slot('2026-10-12'), false);
        $this->assertSame(3, $later->fresh()->interview_number);
    }

    // ------------------------------------------------------------------
    // 13: HR tie notice
    // ------------------------------------------------------------------

    public function test_the_hr_tie_notice_is_sent_once_per_round_with_the_round_text(): void
    {
        Notification::fake();
        $secondHr = $this->hr($this->homs);
        $foreignHr = $this->hr($this->makeCity('ALP', '001'));

        $this->makeTie();

        foreach ([$this->hr, $secondHr] as $recipient) {
            Notification::assertSentToTimes($recipient, RecruitmentAutomaticSelectionNotice::class, 1);
            $data = Notification::sent($recipient, RecruitmentAutomaticSelectionNotice::class)->last()->toArray($recipient);
            $this->assertSame(1, $data['round']);
            $this->assertStringContainsString('The round 1 tie-break interview records were created', $data['body']['en']);
            $this->assertStringContainsString('Candidate One, Candidate Two', $data['body']['en']);
        }
        Notification::assertNotSentTo($foreignHr, RecruitmentAutomaticSelectionNotice::class);

        // Reprocessing does not repeat it.
        app(RecruitmentAutomaticSelectionService::class)->check($this->otherInterview->fresh(), $this->hr);
        Notification::assertSentToTimes($this->hr, RecruitmentAutomaticSelectionNotice::class, 1);

        $this->runRound(8);

        foreach ([$this->hr, $secondHr] as $recipient) {
            Notification::assertSentToTimes($recipient, RecruitmentAutomaticSelectionNotice::class, 2);
            $data = Notification::sent($recipient, RecruitmentAutomaticSelectionNotice::class)->last()->toArray($recipient);
            $this->assertSame(2, $data['round']);
            $this->assertStringContainsString('still tied', $data['body']['en']);
            $this->assertStringContainsString('The round 2 tie-break interview records were created', $data['body']['en']);
        }
        Notification::assertNotSentTo($foreignHr, RecruitmentAutomaticSelectionNotice::class);
    }

    // ------------------------------------------------------------------
    // 14: rollback
    // ------------------------------------------------------------------

    public function test_a_failed_draft_creation_rolls_back_the_tie_and_its_notice(): void
    {
        $this->app->instance(RecruitmentTieBreakInterviewService::class, new class(app(ActivityLogger::class)) extends RecruitmentTieBreakInterviewService
        {
            public function createDrafts(Vacancy $vacancy, array $tie, User $actor): Collection
            {
                // One draft written, then a failure: neither may survive.
                RecruitmentInterview::query()->forceCreate([
                    'application_id' => array_key_first($tie['candidates']),
                    'interview_number' => 50,
                    'status' => Status::AwaitingScheduling,
                    'tie_break_round' => $tie['round'],
                    'tie_break_after_interview_id' => reset($tie['candidates']),
                    'created_by_user_id' => $actor->getKey(),
                ]);

                throw new RuntimeException('draft creation failed');
            }
        });

        try {
            $this->makeTie();
            $this->fail('The failure in createDrafts should surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('draft creation failed', $exception->getMessage());
        }

        $vacancy = $this->vacancy();
        $this->assertNull($vacancy->automatic_selection_tie);
        $this->assertNull($vacancy->automatic_selection_decided_at);
        $this->assertSame(0, RecruitmentInterview::query()->where('status', Status::AwaitingScheduling)->count());
        $this->assertSame(0, DB::table('notifications')->where('type', RecruitmentAutomaticSelectionNotice::class)->count());
        // The evaluation itself was committed before the check ran.
        $this->assertSame(2, Evaluation::query()->where('interview_id', $this->otherInterview->id)->count());

        // With the real service back, the same check completes the tie.
        $this->app->forgetInstance(RecruitmentTieBreakInterviewService::class);
        app(RecruitmentAutomaticSelectionService::class)->check($this->otherInterview->fresh(), $this->hr);
        $this->assertSame(1, $this->vacancy()->automatic_selection_tie['round']);
        $this->assertCount(2, $this->allDrafts());
        $this->assertSame(1, DB::table('notifications')->where('type', RecruitmentAutomaticSelectionNotice::class)
            ->where('notifiable_id', $this->hr->id)->count());
    }

    // ------------------------------------------------------------------
    // 15-16: cancel, close, refused writes
    // ------------------------------------------------------------------

    public function test_cancelling_a_draft_is_silent_and_closing_the_application_cancels_its_draft(): void
    {
        $this->makeTie();
        Notification::fake();
        Bus::fake();
        Mail::fake();
        $draft = $this->draftsOf($this->application)->sole();

        $this->scheduling()->cancel(
            $this->hr, $draft, Status::AwaitingScheduling, '',
            RecruitmentInterviewSchedulingService::REASON_OTHER, 'Created by mistake for this round.',
        );

        $this->assertSame(Status::Cancelled, $draft->fresh()->status);
        $this->assertSame(0, Notice::query()->where('interview_id', $draft->id)->count());
        Bus::assertNotDispatched(SendRecruitmentInterviewNotice::class);
        Notification::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();

        $otherDraft = $this->draftsOf($this->other)->sole();
        $this->actingAs($this->hr);
        // While the tie is active a tied candidate has no manual targets, so
        // HR cannot reject from the decision panel...
        $this->assertSame([], app(RecruitmentApplicationStatusService::class)->targets($this->other->fresh()));
        // ...so the close is driven through applyDecision(), the hook every
        // service closing path (reject, withdraw, archive) ends in; its
        // observer calls closeForApplication().
        DB::transaction(function (): void {
            $locked = RecruitmentApplication::query()->whereKey($this->other->id)->lockForUpdate()->firstOrFail();
            RecruitmentApplication::applyDecision($locked, AppStatus::Rejected);
        });

        $otherDraft->refresh();
        $this->assertSame(AppStatus::Rejected, $this->other->fresh()->status);
        $this->assertSame(Status::Cancelled, $otherDraft->status);
        $this->assertSame(RecruitmentInterviewSchedulingService::REASON_APPLICATION_CLOSED, $otherDraft->cancellation_reason);
        $this->assertSame(0, Notice::query()->where('interview_id', $otherDraft->id)->count());
        Bus::assertNotDispatched(SendRecruitmentInterviewNotice::class);
        Notification::assertNotSentTo([$this->reviewerA, $this->reviewerB], ParticipantNotice::class);
    }

    public function test_update_and_record_outcome_refuse_a_draft(): void
    {
        $this->makeTie();
        $draft = $this->draftsOf($this->application)->sole();

        $errors = $this->assertValidationError(fn () => $this->scheduling()->update(
            $this->hr, $draft, Status::AwaitingScheduling, '', $this->slot('2026-10-08'), 'Setting the slot through edit.',
        ), 'interview');
        $this->assertSame([__('recruitment-applicant.interviews.errors.draft_not_editable')], $errors['interview']);

        $errors = $this->assertValidationError(fn () => $this->scheduling()->recordOutcome(
            $this->hr, $draft, Status::AwaitingScheduling, '', Status::Completed, null,
        ), 'interview');
        $this->assertSame([__('recruitment-applicant.interviews.errors.draft_not_editable')], $errors['interview']);

        $fresh = $draft->fresh();
        $this->assertSame(Status::AwaitingScheduling, $fresh->status);
        $this->assertNull($fresh->scheduled_at);
        $this->assertNull($fresh->outcome_recorded_at);
        $this->assertSame(0, $fresh->participants()->count());
    }

    // ------------------------------------------------------------------
    // End to end, reminders, scopes
    // ------------------------------------------------------------------

    public function test_m7_resolves_the_tie_once_the_drafts_are_scheduled_held_and_evaluated(): void
    {
        Notification::fake();
        $this->makeTie();

        $this->runRound(8, otherMarkB: 'not_observed');

        $this->assertSame(AppStatus::Selected, $this->application->fresh()->status);
        $this->assertSame(AppStatus::Interviewed, $this->other->fresh()->status);
        $this->assertNull($this->vacancy()->automatic_selection_tie);
        $this->assertCount(0, $this->allDrafts());
        $this->assertSame(2, RecruitmentInterview::query()->where('tie_break_round', 1)->where('status', Status::Completed)->count());
        Notification::assertSentTo($this->hr, RecruitmentAutomaticSelectionNotice::class, fn ($notice): bool => str_contains(
            $notice->toArray($this->hr)['body']['en'], 'selected a candidate',
        ));
    }

    public function test_drafts_are_not_in_reminder_scans_or_the_upcoming_and_held_scopes(): void
    {
        $this->makeTie();
        $draftIds = $this->allDrafts()->modelKeys();
        $this->assertCount(2, $draftIds);

        // A normal interview tomorrow, to prove the scan itself runs.
        $elsewhere = $this->applyTo($this->makeCampaignIn($this->homs, title: 'Accountant'), $this->makeApplicant('Unrelated'), ['status' => AppStatus::Shortlisted]);
        $normal = $this->scheduling()->schedule($this->hr, $elsewhere, $this->slot('2026-10-08'), false);
        $this->travelTo(Carbon::parse('2026-10-08 08:00:00'));

        app(RecruitmentInterviewNoticeService::class)->queueDueReminders();
        $this->artisan('recruitment:interview-reminders')->assertSuccessful();

        $this->assertSame(0, Notice::query()->whereIn('interview_id', $draftIds)->count());
        $this->assertEmpty(array_intersect($draftIds, RecruitmentInterview::query()->upcoming()->pluck('id')->all()));
        $this->assertEmpty(array_intersect($draftIds, RecruitmentInterview::query()->heldOrPast()->pluck('id')->all()));
        $this->assertEmpty(array_intersect($draftIds, RecruitmentInterview::query()->open()->pluck('id')->all()));
        $this->assertContains($normal->id, RecruitmentInterview::query()->upcoming()->pluck('id')->all());
        $this->assertEqualsCanonicalizing($draftIds, RecruitmentInterview::query()->awaitingScheduling()->pluck('id')->all());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Holds both first interviews and has A and B evaluate each green: a tie
     * for the only seat, written when the last evaluation lands. $beforeTie
     * runs just before that last evaluation (to install fakes).
     */
    private function makeTie(?callable $beforeTie = null): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 11:00:00'));
        $this->complete($this->interview);
        $this->evaluate($this->reviewerA, $this->interview);
        $this->evaluate($this->reviewerB, $this->interview);

        $this->travelTo(Carbon::parse('2026-10-07 11:00:00'));
        $this->complete($this->otherInterview);
        $this->evaluate($this->reviewerA, $this->otherInterview);

        if ($beforeTie !== null) {
            $beforeTie();
        }

        $this->evaluate($this->reviewerB, $this->otherInterview);
    }

    /**
     * Schedules, holds and evaluates the current drafts: $application on day
     * $firstDay, $other the day after. Every mark green unless reviewer B's
     * mark for $other is overridden — all green keeps the tie.
     *
     * @return array<int, RecruitmentInterview> the held interviews by application id
     */
    private function runRound(int $firstDay, string $otherMarkB = 'green'): array
    {
        $held = [];
        foreach ([$this->application, $this->other] as $index => $candidate) {
            $day = sprintf('2026-10-%02d', $firstDay + $index);
            $round = $this->scheduleDraft($this->draftsOf($candidate)->sole(), $day);
            $this->travelTo(Carbon::parse($day.' 11:00:00'));
            $this->complete($round);
            $this->evaluate($this->reviewerA, $round);
            $this->evaluate($this->reviewerB, $round, $index === 1 ? $otherMarkB : 'green');
            $held[$candidate->id] = $round->fresh();
        }

        return $held;
    }

    private function scheduleDraft(RecruitmentInterview $draft, string $day, bool $notify = false): RecruitmentInterview
    {
        return $this->scheduling()->scheduleDraft($this->hr, $draft, $this->slot($day), $notify);
    }

    /** @return array<string, mixed> */
    private function slot(string $day): array
    {
        return [
            'objective' => 'final',
            'startsAt' => $day.'T10:00',
            'duration' => 60,
            'locationType' => 'in_person',
            'locationValue' => 'Homs office',
            'participants' => [
                $this->reviewerA->id => Participant::ROLE_INTERVIEWER,
                $this->reviewerB->id => Participant::ROLE_INTERVIEWER,
            ],
        ];
    }

    private function complete(RecruitmentInterview $interview): void
    {
        $interview = $interview->fresh();
        $this->scheduling()->recordOutcome(
            $this->hr, $interview, $interview->status, $interview->scheduled_at->toIso8601String(), Status::Completed, null,
        );
    }

    private function evaluate(User $reviewer, RecruitmentInterview $interview, string $mark = 'green'): Evaluation
    {
        return app(RecruitmentInterviewEvaluationService::class)->submit($reviewer, $interview->fresh(), [
            'notes' => null,
            'indicatorAnswers' => [
                'mission_alignment' => ['mark' => $mark, 'note' => $mark === 'red' ? 'Red mark rationale' : ''],
            ],
        ], null);
    }

    /** @return Collection<int, RecruitmentInterview> */
    private function allDrafts(): Collection
    {
        return RecruitmentInterview::query()->where('status', Status::AwaitingScheduling)->orderBy('id')->get();
    }

    /** @return Collection<int, RecruitmentInterview> */
    private function draftsOf(RecruitmentApplication $application): Collection
    {
        return RecruitmentInterview::query()->where('application_id', $application->id)
            ->where('status', Status::AwaitingScheduling)->get();
    }

    private function vacancy(): Vacancy
    {
        return Vacancy::query()->findOrFail($this->application->vacancy_id);
    }

    private function tieBreaks(): RecruitmentTieBreakInterviewService
    {
        return app(RecruitmentTieBreakInterviewService::class);
    }

    private function hr(City $city): User
    {
        return $this->makeUser($city, 'HR-'.$city->slug, [
            'recruitment-campaigns.view',
            'recruitment-vacancies.view',
            ...array_map(
                fn (string $action): string => "recruitment-applicants.{$action}",
                config('access-control.groups.recruitment-applicants'),
            ),
        ]);
    }

    private function scheduling(): RecruitmentInterviewSchedulingService
    {
        return app(RecruitmentInterviewSchedulingService::class);
    }

    /** An interview with reviewer A (interviewer) and reviewer B (observer). */
    private function scheduleInterview(RecruitmentApplication $application, string $startsAt = '2026-10-06T10:00'): RecruitmentInterview
    {
        return $this->scheduling()->schedule($this->hr, $application, [
            'objective' => 'hr_evaluation',
            'startsAt' => $startsAt,
            'duration' => 60,
            'locationType' => 'in_person',
            'locationValue' => 'Homs office',
            'participants' => [
                $this->reviewerA->id => Participant::ROLE_INTERVIEWER,
                $this->reviewerB->id => Participant::ROLE_OBSERVER,
            ],
        ]);
    }

    /** @return array<string, array<int, string>> */
    private function assertValidationError(callable $action, string $field): array
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors(), 'Errors: '.json_encode($exception->errors()));

            return $exception->errors();
        }

        $this->fail("Expected a validation error on '{$field}'.");
    }
}
