<?php

namespace Tests\Feature\Recruitment;

use App\Enums\RecruitmentApplicationStatus as AppStatus;
use App\Enums\RecruitmentInterviewStatus as Status;
use App\Livewire\Recruitment\Applicants\Show as ApplicantShow;
use App\Livewire\Recruitment\Interviews\EvaluationForm;
use App\Livewire\Recruitment\Interviews\EvaluationSummary;
use App\Livewire\Recruitment\Interviews\Index;
use App\Livewire\Recruitment\Interviews\Show;
use App\Mail\RecruitmentInterviewMail;
use App\Models\City;
use App\Models\Contract;
use App\Models\ContractType;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentApplicationDecision;
use App\Models\RecruitmentInterview;
use App\Models\RecruitmentInterviewEvaluation as Evaluation;
use App\Models\RecruitmentInterviewParticipant as Participant;
use App\Models\RecruitmentInterviewRequiredParticipant;
use App\Models\Role;
use App\Models\User;
use App\Notifications\RecruitmentAutomaticSelectionNotice;
use App\Notifications\RecruitmentInterviewParticipantNotice as ParticipantNotice;
use App\Services\RecruitmentApplicationStatusService;
use App\Services\RecruitmentInterviewEvaluationService;
use App\Services\RecruitmentInterviewNoticeService;
use App\Services\RecruitmentInterviewSchedulingService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\BuildsRecruitmentApplications;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * Phase 2 Task 8: interview evaluations.
 *
 * Each test names the spec section it covers: نطاق التنفيذ / المطلوب تنفيذه
 * (scope), قواعد العمل (rules), الأمان والصلاحيات (security), الحالات
 * الاستثنائية (edge), سلامة البيانات (integrity), معايير القبول (acceptance),
 * أخطاء يجب تجنبها (avoid).
 *
 * The clock is frozen on 2026-10-05 09:00 (Europe/Istanbul). The interview is
 * on 2026-10-06 at 10:00; most tests move to 11:00 that day to evaluate it.
 */
class RecruitmentInterviewEvaluationTest extends TestCase
{
    use BuildsRecruitmentApplications, CreatesHrFixtures, RefreshDatabase;

    private const PROS_A = 'A-PROS strong Excel modelling';

    private const CONS_A = 'A-CONS weak on donor reporting';

    private const NOTES_B = 'B-NOTES asked good questions about the budget';

    private City $homs;

    private User $hr;

    private User $reviewerA;

    private User $reviewerB;

    private RecruitmentApplication $application;

    private RecruitmentInterview $interview;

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
        $statuses = app(RecruitmentApplicationStatusService::class);
        $this->shortlist($this->application);
        $this->interview = $this->scheduleInterview($this->application->fresh());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Acceptance / scope
    // ------------------------------------------------------------------

    /** acceptance: participant adds an indicator evaluation with notes. scope: form, fields. */
    public function test_a_participant_adds_an_evaluation_through_the_form(): void
    {
        $this->atInterviewTime();
        $this->actingAs($this->reviewerA);

        Livewire::test(EvaluationForm::class, ['interviewId' => $this->interview->id])
            ->assertSee(__('recruitment-applicant.evaluations.my_title'))
            ->set('indicatorAnswers.mission_alignment.mark', 'green')
            ->set('notes', '  trimmed note  ')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('expectedVersion', 1);

        $evaluation = Evaluation::query()->sole();
        $this->assertSame($this->interview->id, $evaluation->interview_id);
        $this->assertSame($this->reviewerA->id, $evaluation->reviewer_user_id);
        $this->assertSame('green', $evaluation->indicator_answers['mission_alignment']['mark']);
        $this->assertSame($evaluation->indicator_answers, $evaluation->revisions()->sole()->indicator_answers);
        $this->assertSame('trimmed note', $evaluation->notes);
        $this->assertSame(1, $evaluation->version);
        $this->assertSame($this->reviewerA->id, $evaluation->updated_by_user_id);
        $this->assertSame('2026-10-06 11:00', $evaluation->submitted_at->format('Y-m-d H:i'));
        $this->assertSame(Evaluation::ACTION_CREATED, $evaluation->revisions()->sole()->action);
    }

    public function test_a_red_indicator_requires_a_note_and_keeps_its_label_after_a_rename(): void
    {
        $this->atInterviewTime();
        $this->actingAs($this->reviewerA);

        $form = Livewire::test(EvaluationForm::class, ['interviewId' => $this->interview->id])
            ->set('indicatorAnswers.mission_alignment.mark', 'red')
            ->call('save')
            ->assertHasErrors(['indicatorAnswers.mission_alignment.note']);

        $form->set('indicatorAnswers.mission_alignment.note', 'Needs clarification')
            ->call('save')
            ->assertHasNoErrors();

        \App\Models\RecruitmentEvaluationIndicator::query()->where('key', 'mission_alignment')
            ->update(['label_en' => 'Renamed mission alignment']);

        $form->set('notes', 'Second revision')->call('save')->assertHasNoErrors();

        $evaluation = Evaluation::query()->sole();
        $this->assertSame('Mission alignment', $evaluation->indicator_answers['mission_alignment']['label_en']);
        $this->assertSame('Mission alignment', $evaluation->revisions()->latest('version')->firstOrFail()->indicator_answers['mission_alignment']['label_en']);
    }

    public function test_changing_an_interview_indicator_notifies_another_panel_member(): void
    {
        Notification::fake();
        $this->atInterviewTime();
        $this->evaluate($this->reviewerA, ['mark' => 'green']);

        Livewire::actingAs($this->reviewerA)->test(EvaluationForm::class, ['interviewId' => $this->interview->id])
            ->set('indicatorAnswers.mission_alignment.mark', 'red')
            ->set('indicatorAnswers.mission_alignment.note', 'New information from a reference.')
            ->call('reviewRevision')
            ->assertSet('confirmRevision', true)
            ->call('save')
            ->assertHasNoErrors();

        Notification::assertSentTo($this->reviewerB, \App\Notifications\RecruitmentAssessmentChanged::class,
            fn ($notice): bool => str_contains($notice->toArray($this->reviewerB)['body']['en'], 'revised interview indicators'));
        Notification::assertNotSentTo($this->reviewerA, \App\Notifications\RecruitmentAssessmentChanged::class);
    }

    public function test_a_legacy_recommendation_remains_visible_and_read_only(): void
    {
        $this->atInterviewTime();
        Evaluation::query()->forceCreate([
            'interview_id' => $this->interview->id,
            'reviewer_user_id' => $this->reviewerA->id,
            'recommendation' => 'yes',
            'pros' => 'Legacy assessment content',
            'version' => 1,
            'submitted_at' => now(),
        ]);

        $this->actingAs($this->reviewerA);
        Livewire::test(EvaluationForm::class, ['interviewId' => $this->interview->id])
            ->assertSee(__('recruitment-applicant.evaluations.recommendations.yes'))
            ->assertSee('Legacy assessment content')
            ->assertDontSee(__('recruitment-applicant.evaluations.update'))
            ->call('save')
            ->assertHasErrors('evaluation');

        $this->actingAs($this->hr);
        Livewire::test(EvaluationSummary::class, ['interviewId' => $this->interview->id])
            ->assertSee(__('recruitment-applicant.evaluations.recommendations.yes').': 1')
            ->assertSee('Legacy assessment content');

        $this->assertSame(
            ['green_count' => 0, 'red_count' => 0, 'red_in_general' => false],
            $this->service()->indicatorTotals($this->application),
        );
    }

    /** scope: multiple reviewer inputs. rules: each reviewer has their own opinion. acceptance: HR sees them all, aggregated. */
    public function test_several_reviewers_each_keep_their_own_evaluation_and_hr_sees_the_aggregate(): void
    {
        $this->atInterviewTime();
        $this->evaluate($this->reviewerA, ['mark' => 'green', 'notes' => self::PROS_A]);
        $this->evaluate($this->reviewerB, ['mark' => 'red', 'notes' => self::NOTES_B]);

        Notification::fake();
        Livewire::actingAs($this->hr)->test(\App\Livewire\Recruitment\Applicants\ApplicationFlags::class, [
            'applicationId' => $this->application->id,
        ])
            ->set('type', 'green')
            ->set('indicatorKey', 'mission_alignment')
            ->set('note', 'HR reference check')
            ->call('reviewFlag')
            ->assertSet('confirmFlag', true)
            ->call('create')
            ->assertHasNoErrors();

        Notification::assertSentTo($this->reviewerB, \App\Notifications\RecruitmentAssessmentChanged::class,
            fn ($notice): bool => $notice->toArray($this->reviewerB)['url'] === route('recruitment.interviews.show', ['interviewId' => $this->interview->id]));
        Notification::assertNotSentTo($this->hr, \App\Notifications\RecruitmentAssessmentChanged::class);

        $this->assertSame(2, $this->interview->evaluations()->count());
        $this->assertSame(
            ['green_count' => 2, 'red_count' => 1, 'red_in_general' => true],
            app(RecruitmentInterviewEvaluationService::class)->indicatorTotals($this->application),
        );

        $this->actingAs($this->hr);
        Livewire::test(EvaluationSummary::class, ['interviewId' => $this->interview->id])
            ->assertSee(self::PROS_A)
            ->assertSee(self::NOTES_B)
            ->assertSee('Mission alignment')
            ->assertSee('HR reference check')
            ->assertSee(__('recruitment-applicant.evaluations.advisory'));

        app()->setLocale('ar');
        $arabicLabel = \App\Models\RecruitmentEvaluationIndicator::query()
            ->where('key', 'mission_alignment')->value('label_ar');

        Livewire::test(EvaluationSummary::class, ['interviewId' => $this->interview->id])
            ->assertSee($arabicLabel)
            ->assertSee(__('recruitment-evaluation-indicators.red'));

        $this->actingAs($this->reviewerA);
        Livewire::test(EvaluationForm::class, ['interviewId' => $this->interview->id])
            ->assertSee($arabicLabel)
            ->assertSee(__('recruitment-evaluation-indicators.not_observed'));
    }

    /** acceptance: HR's aggregated view is on the interview page; the reviewer's form is not (HR is not a participant). */
    public function test_the_interview_page_shows_the_right_panel_to_each_user(): void
    {
        $this->atInterviewTime();
        $this->evaluate($this->reviewerA, ['mark' => 'green', 'notes' => self::PROS_A]);
        $this->evaluate($this->reviewerB, ['mark' => 'not_observed', 'notes' => self::NOTES_B]);

        $this->actingAs($this->hr);
        Livewire::test(Show::class, ['interviewId' => $this->interview->id])
            ->assertSeeLivewire(EvaluationSummary::class);
        Livewire::test(EvaluationForm::class, ['interviewId' => $this->interview->id])
            ->assertDontSee(__('recruitment-applicant.evaluations.my_title'));

        // Reviewer A: their own form with their own content, never B's.
        $this->actingAs($this->reviewerA);
        Livewire::test(Show::class, ['interviewId' => $this->interview->id])
            ->assertSeeLivewire(EvaluationForm::class)
            ->assertDontSeeLivewire(EvaluationSummary::class)
            ->assertDontSee(self::NOTES_B);
        Livewire::test(EvaluationForm::class, ['interviewId' => $this->interview->id])
            ->assertSet('notes', self::PROS_A)
            ->assertDontSee(self::NOTES_B);
    }

    /** A reviewer who still owes an evaluation is pointed to it; once saved, the form says so in words. */
    public function test_the_page_points_a_reviewer_to_an_evaluation_they_still_owe(): void
    {
        $due = __('recruitment-applicant.interviews.evaluation_due');
        $inbox = app(\App\Services\WorkInbox::class);
        $key = "recruitment-evaluation:{$this->interview->id}:journey";

        // Before the interview starts there is nothing to evaluate yet.
        $this->actingAs($this->reviewerA);
        $this->assertFalse($inbox->rows($this->reviewerA)->contains('key', $key));
        Livewire::test(Show::class, ['interviewId' => $this->interview->id])->assertDontSee($due);

        $this->atInterviewTime();
        $this->assertStringEndsWith('#my-evaluation', $inbox->rows($this->reviewerA)->firstWhere('key', $key)['url']);
        Livewire::test(\App\Livewire\Inbox\Index::class)
            ->assertSee(__('recruitment-applicant.evaluations.needed'))
            ->assertSee(route('recruitment.interviews.show', ['interviewId' => $this->interview->id]).'#my-evaluation');
        Livewire::test(Show::class, ['interviewId' => $this->interview->id])->assertSee($due);

        Livewire::test(EvaluationForm::class, ['interviewId' => $this->interview->id])
            ->set('indicatorAnswers.mission_alignment.mark', 'green')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee(__('recruitment-applicant.evaluations.saved_on', ['date' => '2026-10-06 11:00']));
        Livewire::test(Show::class, ['interviewId' => $this->interview->id])->assertDontSee($due);
        $this->assertFalse($inbox->rows($this->reviewerA)->contains('key', $key));
        $this->assertFalse($inbox->rows($this->hr)->contains('key', $key));

        // HR, who is not a reviewer here, is never told an evaluation is due.
        $this->actingAs($this->hr);
        Livewire::test(Show::class, ['interviewId' => $this->interview->id])->assertDontSee($due);
    }

    /** HR's opinion-note panel moves focus in and back out. */
    public function test_evaluation_panels_move_focus(): void
    {
        $this->atInterviewTime();
        $evaluation = $this->evaluate($this->reviewerA, ['mark' => 'red']);
        $this->actingAs($this->hr);

        Livewire::test(EvaluationSummary::class, ['interviewId' => $this->interview->id])
            ->assertDontSeeHtml('id="evaluation-'.$evaluation->id.'-correct"')
            ->assertDontSeeHtml('id="evaluation-'.$evaluation->id.'-withdraw"')
            ->call('beginNote', $evaluation->id)
            ->assertSet('panelOpen', true)
            ->assertSeeHtml('id="evaluationActionModal"')
            ->assertDispatched('focus-element', id: 'evaluation-panel-title')
            ->call('dismissPanel')
            ->assertSet('panel', null)
            ->assertSet('panelOpen', false)
            ->assertDispatched('focus-element', id: 'evaluation-'.$evaluation->id.'-note')
            ->call('beginNote', $evaluation->id)
            ->set('opinionNote', 'HR has a different professional opinion.')
            ->call('addNote')
            ->assertHasNoErrors()
            ->assertDispatched('focus-element', id: 'evaluations-title');
    }

    /** acceptance + avoid: the recommendation never becomes the hiring decision. */
    public function test_recommendations_never_touch_the_application_decision(): void
    {
        $this->atInterviewTime();
        $decisionsBefore = RecruitmentApplicationDecision::query()->count();

        $this->evaluate($this->reviewerA, ['mark' => 'red']);
        $this->evaluate($this->reviewerB, ['mark' => 'red']);
        $statusAfterInterview = $this->application->fresh()->status;
        $this->assertSame(AppStatus::Interviewed, $statusAfterInterview, 'Interviewed comes from the interview outcome (Task 7), not from the recommendations.');

        $evaluation = Evaluation::query()->where('reviewer_user_id', $this->reviewerA->id)->sole();
        app(RecruitmentInterviewEvaluationService::class)->addNote($this->hr, $evaluation, 'HR recommends proceeding despite the panel result.');

        // Nothing the evaluations did created a decision or moved the application.
        $this->assertSame($decisionsBefore, RecruitmentApplicationDecision::query()->count(), 'The evaluations recorded no decision.');
        $this->assertSame($statusAfterInterview, $this->application->fresh()->status);
        $this->assertSame('red', $evaluation->fresh()->indicator_answers['mission_alignment']['mark']);
        $this->assertSame(1, $evaluation->fresh()->version);

        // A general red indicator leaves the seat open.
        $statuses = app(RecruitmentApplicationStatusService::class);
        $this->assertNotContains(AppStatus::Finalist, $statuses->targets($this->application->fresh()));
        $this->assertSame('red', Evaluation::query()->where('reviewer_user_id', $this->reviewerB->id)->firstOrFail()->indicator_answers['mission_alignment']['mark']);
    }

    public function test_last_required_evaluation_selects_once_and_a_revision_only_flags_hr(): void
    {
        Notification::fake();
        $this->interview->requiredParticipants()->create([
            'seat' => RecruitmentInterviewRequiredParticipant::SEAT_HR,
            'owner_user_id' => $this->hr->id,
            'attendee_user_id' => $this->reviewerA->id,
        ]);
        $this->interview->requiredParticipants()->create([
            'seat' => RecruitmentInterviewRequiredParticipant::SEAT_MANAGER,
            'owner_user_id' => $this->reviewerB->id,
            'attendee_user_id' => $this->reviewerB->id,
        ]);
        $this->atInterviewTime();
        $first = $this->evaluate($this->reviewerA);
        $this->assertSame(AppStatus::Interviewed, $this->application->fresh()->status);

        $this->evaluate($this->reviewerB);
        $this->assertSame(AppStatus::Selected, $this->application->fresh()->status);
        $decision = $this->application->decisions()->latest('id')->firstOrFail();
        $this->assertSame(RecruitmentApplicationStatusService::REASON_AUTOMATIC_SELECTION, $decision->reason_code);
        $this->assertStringContainsString('2 green indicators', $decision->reason_text);
        $this->assertDatabaseHas('activity_log', [
            'subject_id' => $this->application->id,
            'description' => 'recruitment_application.status_changed',
            'properties->decision_id' => $decision->id,
            'properties->reason_code' => RecruitmentApplicationStatusService::REASON_AUTOMATIC_SELECTION,
        ]);
        Notification::assertSentToTimes($this->hr, RecruitmentAutomaticSelectionNotice::class, 1);
        $this->actingAs($this->hr);
        Livewire::test(ApplicantShow::class, ['applicantId' => $this->application->applicant_id])
            ->assertSee('Automatic selection')
            ->assertSee('2 green indicators')
            ->assertDontSee(trans('recruitment-automatic-selection.reason', ['green_count' => 2, 'red_count' => 0], 'ar'));

        app()->setLocale('ar');
        Livewire::test(ApplicantShow::class, ['applicantId' => $this->application->applicant_id])
            ->assertSee(trans('recruitment-automatic-selection.reason', ['green_count' => 2, 'red_count' => 0], 'ar'))
            ->assertDontSee('2 green indicators');
        app()->setLocale('en');

        $this->evaluate($this->reviewerA, expectedVersion: $first->version);
        Notification::assertSentToTimes($this->hr, RecruitmentAutomaticSelectionNotice::class, 1);

        $this->evaluate($this->reviewerA, ['mark' => 'red'], $first->version);
        $this->assertSame($decision->id, $this->application->decisions()->latest('id')->value('id'));
        Notification::assertSentToTimes($this->hr, RecruitmentAutomaticSelectionNotice::class, 2);

        Livewire::test(ApplicantShow::class, ['applicantId' => $this->application->applicant_id])
            ->call('beginStatusChange', $this->application->id, AppStatus::Finalist)
            ->assertForbidden();
        $this->assertSame(AppStatus::Selected, $this->application->fresh()->status);
    }

    public function test_an_open_interview_blocks_selection_until_it_is_cancelled(): void
    {
        Notification::fake();
        $other = $this->applyTo($this->application->campaign, $this->makeApplicant('Other applicant'), ['status' => AppStatus::Shortlisted]);
        $open = $this->scheduleInterview($other, '2026-10-07T10:00');
        $this->atInterviewTime();
        $this->evaluate($this->reviewerA);
        $this->evaluate($this->reviewerB);
        $this->assertSame(AppStatus::Interviewed, $this->application->fresh()->status);

        $this->scheduling()->cancel(
            $this->hr, $open, $open->status, $open->scheduled_at->toIso8601String(),
            RecruitmentInterviewSchedulingService::REASON_OTHER, 'The applicant withdrew from this interview.', false,
        );

        $this->assertSame(AppStatus::Selected, $this->application->fresh()->status);
        $this->assertSame(AppStatus::Shortlisted, $other->fresh()->status);
    }

    public function test_selection_notifies_the_requesters_manager_and_hr_in_scope(): void
    {
        Notification::fake();
        $vacancy = $this->application->vacancy;
        $requester = $vacancy->createdFromRequest->requester;
        $manager = $this->makeUser($this->homs, 'manager');
        $foreignHr = $this->hr($this->makeCity('ALP', '001'));
        $position = $vacancy->position;
        $managerPosition = $position->replicate();
        $managerPosition->fill(['title_en' => 'Hiring manager'])->save();
        $position->update(['direct_manager_id' => $managerPosition->id]);
        $contractType = ContractType::query()->create(['name_en' => 'Annual', 'name_ar' => 'سنوي']);
        foreach ([$requester->employee_id => $position->id, $manager->employee_id => $managerPosition->id] as $employeeId => $positionId) {
            Contract::query()->forceCreate([
                'employee_id' => $employeeId,
                'position_id' => $positionId,
                'contract_type_id' => $contractType->id,
                'start_date' => now()->subMonth(),
                'end_date' => now()->addYear(),
                'currency' => 2,
                'salary_per' => 1,
                'weekly_hours' => 40,
                'is_active' => true,
            ]);
        }

        $this->atInterviewTime();
        $this->evaluate($this->reviewerA);
        $this->evaluate($this->reviewerB);

        Notification::assertSentTo($manager, RecruitmentAutomaticSelectionNotice::class, fn ($notice): bool => str_ends_with(
            $notice->toArray($manager)['url'], '#application-'.$this->application->id,
        ));
        Notification::assertSentTo($this->hr, RecruitmentAutomaticSelectionNotice::class);
        Notification::assertNotSentTo($foreignHr, RecruitmentAutomaticSelectionNotice::class);
    }

    #[DataProvider('automaticSelectionCases')]
    public function test_automatic_selection_ranks_candidates_and_notifies_hr(
        int $seats,
        array $scores,
        array $expectedWinners,
        ?string $expectedNotice,
        ?string $withdrawnWinner = null,
        ?string $expectedReplacement = null,
        ?string $flaggedWinner = null,
    ): void {
        Notification::fake();
        $this->application->vacancy->update(['needed_count' => $seats]);
        $this->travelTo(Carbon::parse('2026-10-06 11:00:00'));
        $this->outcome(Status::NoShow);
        $applications = [];
        foreach ($scores as $name => $score) {
            $candidate = $this->applyTo($this->application->campaign, $this->makeApplicant($name), ['status' => AppStatus::Interviewed]);
            $applications[$name] = $candidate;
            $interview = $candidate->interviews()->create([
                'interview_type' => 'hr',
                'status' => Status::Completed,
                'scheduled_at' => now()->subHour(),
                'location_type' => 'in_person',
                'created_by_user_id' => $this->hr->id,
            ]);
            $answers = null;
            if ($score !== null) {
                [$green, $redGeneral] = $score;
                $answers = [];
                for ($index = 0; $index < $green; $index++) {
                    $answers['green_'.$index] = ['label_en' => 'Green', 'label_ar' => 'Green', 'scope' => 'general', 'mark' => 'green', 'note' => null];
                }
                if ($redGeneral) {
                    $answers['red'] = ['label_en' => 'Red', 'label_ar' => 'Red', 'scope' => 'general', 'mark' => 'red', 'note' => 'General red'];
                }
            }

            DB::table('recruitment_interview_evaluations')->insert([
                'interview_id' => $interview->id,
                'reviewer_user_id' => $this->reviewerA->id,
                'recommendation' => 'yes',
                'submitted_at' => now(),
                'indicator_answers' => $answers === null ? null : json_encode($answers),
            ]);
        }

        $selection = app(\App\Services\RecruitmentAutomaticSelectionService::class);
        $selection->check($this->interview, $this->hr);
        $selection->check($this->interview, $this->hr);

        foreach ($applications as $name => $candidate) {
            $this->assertSame(in_array($name, $expectedWinners, true) ? AppStatus::Selected : AppStatus::Interviewed, $candidate->fresh()->status);
        }

        $sent = Notification::sent($this->hr, RecruitmentAutomaticSelectionNotice::class);
        $this->assertCount(count($expectedWinners) + (int) ($expectedNotice !== null), $sent);
        if ($expectedNotice !== null) {
            $this->assertStringContainsString($expectedNotice, $sent->last()->toArray($this->hr)['body']['en']);
        }

        if ($withdrawnWinner !== null) {
            $withdrawn = $applications[$withdrawnWinner];
            Livewire::actingAs($this->hr)->test(ApplicantShow::class, ['applicantId' => $withdrawn->applicant_id])
                ->call('beginStatusChange', $withdrawn->id, AppStatus::Withdrawn)
                ->set('statusReason', 'The candidate withdrew by phone before an offer was sent.')
                ->call('changeStatus')
                ->assertHasNoErrors();

            $this->assertSame(AppStatus::Withdrawn, $withdrawn->fresh()->status);
            foreach ($applications as $name => $candidate) {
                if ($name !== $withdrawnWinner) {
                    $this->assertSame(
                        in_array($name, $expectedWinners, true) || $name === $expectedReplacement ? AppStatus::Selected : AppStatus::Interviewed,
                        $candidate->fresh()->status,
                    );
                }
            }

            $notice = Notification::sent($this->hr, RecruitmentAutomaticSelectionNotice::class)->last()->toArray($this->hr);
            $this->assertSame(
                trans('recruitment-automatic-selection.'.($expectedReplacement === null ? 'replacement_unavailable' : 'replacement_selected'), [], 'en'),
                $notice['body']['en'],
            );
            $this->assertStringEndsWith('#application-'.($expectedReplacement === null ? $withdrawn->id : $applications[$expectedReplacement]->id), $notice['url']);
        }

        if ($flaggedWinner !== null) {
            $candidate = $applications[$flaggedWinner];
            Livewire::actingAs($this->hr)->test(\App\Livewire\Recruitment\Applicants\ApplicationFlags::class, ['applicationId' => $candidate->id])
                ->set('type', 'red')
                ->set('indicatorKey', 'mission_alignment')
                ->set('note', 'Updated assessment after checking the reference.')
                ->call('create')
                ->assertHasNoErrors();

            $this->assertSame(AppStatus::Interviewed, $candidate->fresh()->status);
            $this->assertSame('automatic_selection_released', $candidate->decisions()->latest('id')->value('reason_code'));
            $this->assertSame(AppStatus::Selected, $applications['Other selected']->fresh()->status);
            $this->assertSame(AppStatus::Selected, $applications['Runner-up']->fresh()->status);
            $notice = Notification::sent($this->hr, RecruitmentAutomaticSelectionNotice::class)->last()->toArray($this->hr);
            $this->assertSame(trans('recruitment-automatic-selection.flag_selected', [], 'en'), $notice['body']['en']);
            $this->assertStringEndsWith('#application-'.$applications['Runner-up']->id, $notice['url']);
        }
    }

    public static function automaticSelectionCases(): array
    {
        return [
            'general red excludes the top scorer' => [1, ['Red' => [4, true], 'Eligible' => [2, false]], ['Eligible'], null],
            'several seats select highest scores' => [2, ['One' => [4, false], 'Two' => [3, false], 'Three' => [2, false]], ['One', 'Two'], null],
            'only the cutoff group needs interviews' => [2, ['Winner' => [4, false], 'Tied A' => [2, false], 'Tied B' => [2, false], 'Lower' => [1, false]], ['Winner'], 'Tied A, Tied B'],
            'tie for the only seat' => [1, ['One' => [2, false], 'Two' => [2, false]], [], 'One, Two'],
            'nobody eligible' => [1, ['Red' => [2, true]], [], 'general red indicator'],
            'legacy evaluations' => [1, ['Legacy' => null], [], null],
            'withdrawal fills only the released seat' => [2, ['One' => [5, false], 'Two' => [4, false], 'Red' => [3, true], 'Next' => [2, false], 'Lower' => [1, false]], ['One', 'Two'], null, 'One', 'Next'],
            'withdrawal leaves a seat open without an eligible replacement' => [1, ['Winner' => [3, false], 'Red' => [2, true], 'Legacy' => null], ['Winner'], null, 'Winner'],
            'HR red flag replaces a selection before offer' => [2, ['Winner' => [4, false], 'Other selected' => [3, false], 'Runner-up' => [2, false]], ['Winner', 'Other selected'], null, null, null, 'Winner'],
        ];
    }

    #[DataProvider('refusalReplacementCases')]
    public function test_closing_a_refused_offer_replaces_the_candidate_for_that_seat_only(
        int $seats,
        array $scores,
        string $refuser,
        ?string $expectedReplacement,
        string $expectedOutcome,
    ): void {
        Notification::fake();
        $this->application->vacancy->update(['needed_count' => $seats]);
        $this->travelTo(Carbon::parse('2026-10-06 11:00:00'));
        $this->outcome(Status::NoShow);
        $applications = [];
        foreach ($scores as $name => [$green, $redGeneral]) {
            $candidate = $this->applyTo($this->application->campaign, $this->makeApplicant($name), ['status' => AppStatus::Interviewed]);
            $applications[$name] = $candidate;
            $interview = $candidate->interviews()->create([
                'interview_type' => 'hr',
                'status' => Status::Completed,
                'scheduled_at' => now()->subHour(),
                'location_type' => 'in_person',
                'created_by_user_id' => $this->hr->id,
            ]);
            $answers = [];
            for ($index = 0; $index < $green; $index++) {
                $answers['green_'.$index] = ['label_en' => 'Green', 'label_ar' => 'Green', 'scope' => 'general', 'mark' => 'green', 'note' => null];
            }
            if ($redGeneral) {
                $answers['red'] = ['label_en' => 'Red', 'label_ar' => 'Red', 'scope' => 'general', 'mark' => 'red', 'note' => 'General red'];
            }

            DB::table('recruitment_interview_evaluations')->insert([
                'interview_id' => $interview->id,
                'reviewer_user_id' => $this->reviewerA->id,
                'recommendation' => 'yes',
                'submitted_at' => now(),
                'indicator_answers' => json_encode($answers),
            ]);
        }

        $selection = app(\App\Services\RecruitmentAutomaticSelectionService::class);
        $statuses = app(RecruitmentApplicationStatusService::class);
        $selection->check($this->interview, $this->hr);
        $selected = collect($applications)->filter(fn ($candidate) => $candidate->fresh()->status === AppStatus::Selected)->keys()->all();
        $this->assertContains($refuser, $selected);

        // The offer went out and the candidate refused it.
        $refused = $applications[$refuser]->fresh();
        $statuses->applyOfferTransition($this->hr, $refused, AppStatus::OfferSent);
        $statuses->applyOfferTransition($this->hr, $refused->fresh(), AppStatus::OfferRejected);

        // While the refusal is open the seat stays with the refuser: a revised offer may still go out.
        $selection->checkAfterFlag($applications[array_key_last($applications)]->fresh(), $this->hr);
        foreach ($applications as $name => $candidate) {
            if ($name !== $refuser) {
                $this->assertSame(in_array($name, $selected, true) ? AppStatus::Selected : AppStatus::Interviewed, $candidate->fresh()->status);
            }
        }

        $noticesBefore = Notification::sent($this->hr, RecruitmentAutomaticSelectionNotice::class)->count();

        Livewire::actingAs($this->hr)->test(ApplicantShow::class, ['applicantId' => $refused->applicant_id])
            ->call('beginStatusChange', $refused->id, AppStatus::Rejected)
            ->set('statusReasonCode', $statuses->rejectionReasons()[0])
            ->set('statusReason', 'The candidate refused the offer and will not reconsider.')
            ->set('statusNotify', false)
            ->call('changeStatus')
            ->assertHasNoErrors();

        $this->assertSame(AppStatus::Rejected, $refused->fresh()->status);
        foreach ($applications as $name => $candidate) {
            if ($name !== $refuser) {
                $this->assertSame(
                    in_array($name, $selected, true) || $name === $expectedReplacement ? AppStatus::Selected : AppStatus::Interviewed,
                    $candidate->fresh()->status,
                    $name,
                );
            }
        }

        $sent = Notification::sent($this->hr, RecruitmentAutomaticSelectionNotice::class);
        $this->assertCount($noticesBefore + 1, $sent);
        $notice = $sent->last()->toArray($this->hr);
        $this->assertSame(trans('recruitment-automatic-selection.'.$expectedOutcome, [], 'en'), $notice['body']['en']);
        $this->assertSame(trans('recruitment-automatic-selection.'.$expectedOutcome, [], 'ar'), $notice['body']['ar']);
        $this->assertStringEndsWith('#application-'.($expectedReplacement === null ? $refused->id : $applications[$expectedReplacement]->id), $notice['url']);

        // Handled once: running it again selects nobody and notifies nobody.
        $closing = $refused->decisions()->latest('id')->firstOrFail();
        $this->assertNotNull($closing->replacement_handled_at);
        $this->assertNull($selection->replaceAfterRefusal($closing, $this->hr));
        $this->assertCount($noticesBefore + 1, Notification::sent($this->hr, RecruitmentAutomaticSelectionNotice::class));
        $this->assertSame(
            count($selected) - 1 + (int) ($expectedReplacement !== null),
            collect($applications)->filter(fn ($candidate) => $candidate->fresh()->status === AppStatus::Selected)->count(),
        );
    }

    public static function refusalReplacementCases(): array
    {
        return [
            'the next eligible candidate takes the seat' => [1, ['Top' => [4, false], 'Red' => [3, true], 'Next' => [2, false]], 'Top', 'Next', 'refusal_replacement_selected'],
            'only the released seat is filled' => [2, ['One' => [5, false], 'Two' => [4, false], 'Next' => [2, false], 'Lower' => [1, false]], 'One', 'Next', 'refusal_replacement_selected'],
            'no eligible replacement leaves the seat open' => [1, ['Top' => [3, false], 'Red' => [2, true]], 'Top', null, 'refusal_replacement_unavailable'],
        ];
    }

    public function test_a_refusal_closed_on_an_ordinary_rejection_does_not_trigger_a_replacement(): void
    {
        $selection = app(\App\Services\RecruitmentAutomaticSelectionService::class);
        $decision = $this->application->decisions()->create([
            'from_status' => AppStatus::Shortlisted,
            'to_status' => AppStatus::Rejected,
            'reason_code' => 'manual_review',
            'decided_by_user_id' => $this->hr->id,
            'decided_at' => now(),
        ]);

        $this->assertNull($selection->replaceAfterRefusal($decision, $this->hr));
        $this->assertNull($decision->fresh()->replacement_handled_at);
    }

    #[DataProvider('repeatInterviewCases')]
    public function test_repeat_interviews_automatically_resolve_only_the_tied_seat(string $lastMark, bool $needsAnotherRound, ?string $generalRedSource = null): void
    {
        Notification::fake();
        $third = $this->makeUser($this->application->vacancy->createdFromRequest->scopeCity, 'manager');
        $other = $this->applyTo($this->application->campaign, $this->makeApplicant('Repeat interview candidate'), ['status' => AppStatus::Shortlisted]);
        $firstOther = $this->scheduleInterview($other, '2026-10-07T10:00');
        $this->atInterviewTime();
        $this->evaluate($this->reviewerA);
        $this->evaluate($this->reviewerB);
        $this->travelTo(Carbon::parse('2026-10-07 11:00:00'));
        $this->completeRepeatInterview($firstOther);
        $this->evaluate($this->reviewerA, interview: $firstOther);
        $this->evaluate($this->reviewerB, interview: $firstOther);
        $this->assertNotNull($other->vacancy->fresh()->automatic_selection_tie);
        $this->assertSame([], app(RecruitmentApplicationStatusService::class)->targets($other->fresh()));

        if ($generalRedSource === 'flag') {
            app(\App\Services\RecruitmentApplicationFlagService::class)
                ->create($this->hr, $other->fresh(), 'red', 'mission_alignment', 'New information from a reference.');
        } elseif ($generalRedSource === 'earlier_interview') {
            $this->evaluate($this->reviewerA, ['mark' => 'red'], expectedVersion: 1, interview: $firstOther);
        }

        $runRound = function (int $firstDay, string $lastMark) use ($other, $third): void {
            foreach ([$this->application, $other] as $index => $candidate) {
                $panel = [$this->reviewerA, $this->reviewerB];
                if ($index === 1) {
                    $panel[] = $third;
                }

                $day = sprintf('2026-10-%02d', $firstDay + $index);
                // The tie created this round's interview as a draft; HR schedules it.
                $draft = RecruitmentInterview::query()->where('application_id', $candidate->id)
                    ->where('status', Status::AwaitingScheduling)->sole();
                $round = $this->scheduling()->scheduleDraft($this->hr, $draft, [
                    'type' => 'final',
                    'startsAt' => $day.'T10:00',
                    'duration' => 60,
                    'locationType' => 'in_person',
                    'locationValue' => 'Homs office',
                    'participants' => collect($panel)->mapWithKeys(fn (User $reviewer): array => [$reviewer->id => Participant::ROLE_INTERVIEWER])->all(),
                ], false);
                $this->travelTo(Carbon::parse($day.' 11:00:00'));
                $this->completeRepeatInterview($round);
                $this->assertValidationError(fn () => $this->service()->close($this->hr, $round->fresh(), Status::Completed), 'evaluation');
                foreach ($panel as $reviewer) {
                    if ($index === 1 && $reviewer->is($third)) {
                        $this->assertSame(AppStatus::Interviewed, $this->application->fresh()->status);
                    }
                    $mark = $index === 1 && $reviewer->is($third) ? $lastMark : 'green';
                    $this->evaluate($reviewer, ['mark' => $mark], interview: $round);
                }
            }
        };

        $runRound(8, $lastMark);
        if ($needsAnotherRound) {
            $this->assertSame(AppStatus::Interviewed, $this->application->fresh()->status);
            $this->assertNotNull($other->vacancy->fresh()->automatic_selection_tie);
            Notification::assertSentTo($this->hr, RecruitmentAutomaticSelectionNotice::class, fn ($notice): bool => str_contains(
                $notice->toArray($this->hr)['body']['en'], 'still tied',
            ));
            $runRound(10, 'not_observed');
        }

        $this->assertSame(AppStatus::Selected, $this->application->fresh()->status);
        $this->assertStringContainsString('2 green indicators', $this->application->decisions()->latest('id')->value('reason_text'));
        $this->assertSame(AppStatus::Interviewed, $other->fresh()->status);
        $this->assertNull($other->vacancy->fresh()->automatic_selection_tie);
        Notification::assertSentTo($this->hr, RecruitmentAutomaticSelectionNotice::class, fn ($notice): bool => str_contains(
            $notice->toArray($this->hr)['body']['en'], 'selected a candidate',
        ));
    }

    public static function repeatInterviewCases(): array
    {
        return [
            'clear winner after repeat interviews' => ['not_observed', false],
            'persistent tie advances to another round' => ['green', true],
            'a profile flag excludes a tied candidate' => ['green', false, 'flag'],
            'a revised earlier interview excludes a tied candidate' => ['green', false, 'earlier_interview'],
        ];
    }

    // ------------------------------------------------------------------
    // Authorization
    // ------------------------------------------------------------------

    /** rules: only an authorized participant evaluates. edge: a non-participant tries. */
    public function test_only_current_participants_in_a_reviewer_role_may_evaluate(): void
    {
        $this->atInterviewTime();
        $outsider = $this->makeUser($this->homs, 'employee');

        // HR (who can schedule) but not on the interview.
        $this->assertThrows(fn () => $this->evaluate($this->hr), AuthorizationException::class);
        $this->assertThrows(fn () => $this->evaluate($outsider), AuthorizationException::class);
        $this->actingAs($outsider);
        Livewire::test(EvaluationForm::class, ['interviewId' => $this->interview->id])->assertNotFound();

        // A role the policy does not list.
        config(['recruitment.evaluations.reviewer_roles' => ['interviewer']]);
        $this->assertThrows(fn () => $this->evaluate($this->reviewerB), AuthorizationException::class);
        $this->evaluate($this->reviewerA);

        // Taken off the interview: can no longer evaluate. (A held interview
        // is no longer edited, so the row is ended directly.)
        Participant::query()->where('interview_id', $this->interview->id)->where('user_id', $this->reviewerA->id)->update(['removed_at' => now()]);
        $this->assertThrows(fn () => $this->evaluate($this->reviewerA, [], 1), AuthorizationException::class);

        // An inactive account cannot evaluate.
        config(['recruitment.evaluations.reviewer_roles' => ['interviewer', 'observer']]);
        $this->reviewerB->profile->forceFill(['is_active' => false])->save();
        $this->assertThrows(fn () => $this->evaluate($this->reviewerB->fresh()), AuthorizationException::class);
        $this->assertSame(1, Evaluation::query()->count());
    }

    /** security: HR can add an opinion but nobody edits another reviewer's evaluation. */
    public function test_no_one_edits_another_reviewers_evaluation_without_permission(): void
    {
        $this->atInterviewTime();
        $evaluationA = $this->evaluate($this->reviewerA, ['notes' => self::PROS_A]);

        // Reviewer B saving writes B's own row; A's is untouched.
        $this->evaluate($this->reviewerB, ['notes' => 'B overwrites?']);
        $this->assertSame(self::PROS_A, $evaluationA->fresh()->notes);
        $this->assertTrue($this->reviewerB->cannot('update', $evaluationA));
        $this->assertTrue($this->reviewerB->cannot('correct', $evaluationA));

        // Correction and withdrawal remain forbidden even when the legacy
        // permission exists. An HR user without add-notes cannot add one.
        $this->assertTrue($this->hr->cannot('correct', $evaluationA));
        $this->assertTrue($this->hr->cannot('withdraw', $evaluationA));

        $viewer = $this->without($this->hr, ['recruitment-applicants.add-notes']);
        $this->assertThrows(fn () => $this->service()->addNote($viewer, $evaluationA, 'Different opinion'), AuthorizationException::class);
        $this->actingAs($viewer);
        Livewire::test(EvaluationSummary::class, ['interviewId' => $this->interview->id])
            ->assertDontSee(__('recruitment-applicant.evaluations.add_note'))
            ->call('beginNote', $evaluationA->id)->assertForbidden();

        $this->assertSame(self::PROS_A, $evaluationA->fresh()->notes);
        $this->assertSame(1, $evaluationA->fresh()->version);
    }

    /** security: a reviewer sees nothing outside their own evaluation unless HR; HR only in scope; sensitive fields hidden. */
    public function test_evaluations_are_visible_only_to_their_author_and_hr_in_scope(): void
    {
        $this->atInterviewTime();
        $this->evaluate($this->reviewerA, ['notes' => self::PROS_A]);
        $evaluationB = $this->evaluate($this->reviewerB, ['notes' => self::NOTES_B]);

        $this->assertTrue($this->reviewerA->cannot('view', $evaluationB));
        $this->assertTrue($this->reviewerA->cannot('viewEvaluations', $this->interview));
        $this->actingAs($this->reviewerA);
        Livewire::test(EvaluationSummary::class, ['interviewId' => $this->interview->id])->assertForbidden();

        // HR of another governorate: not in scope.
        $otherHr = $this->hr($this->makeCity('DMS', '003'));
        $this->actingAs($otherHr);
        Livewire::test(EvaluationSummary::class, ['interviewId' => $this->interview->id])->assertNotFound();

        // HR in scope who can read applicants but not evaluations: sees the interview, not a word of any evaluation.
        $reader = $this->without($this->hr, ['recruitment-applicants.view-evaluations']);
        $this->actingAs($reader);
        Livewire::test(Show::class, ['interviewId' => $this->interview->id])
            ->assertOk()
            ->assertDontSeeLivewire(EvaluationSummary::class)
            ->assertDontSee(self::PROS_A)
            ->assertDontSee(self::NOTES_B);
        Livewire::test(ApplicantShow::class, ['applicantId' => $this->application->applicant_id])
            ->assertDontSee(trans_choice('recruitment-applicant.evaluations.count', 2, ['count' => 2]));

        // Who evaluated, and when, is itself evaluation data: another
        // participant cannot tell whether B has evaluated at all.
        $this->actingAs($this->reviewerA);
        Livewire::test(Show::class, ['interviewId' => $this->interview->id])
            ->assertDontSee(self::NOTES_B)
            ->assertDontSee(trans_choice('recruitment-applicant.evaluations.count', 2, ['count' => 2]))
            ->assertDontSee(__('recruitment-applicant.evaluations.submitted_on', ['date' => '2026-10-06 11:00']));

        // Never serialized with the model — evaluation content and HR notes alike.
        Role::findByName($this->hr->myRole(), 'web')->givePermissionTo('recruitment-applicants.view-evaluations');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->hr = $this->hr->fresh();
        $note = $this->service()->addNote($this->hr, $evaluationB, 'HR-OPINION secret');
        $serialized = json_encode($evaluationB->fresh()->toArray()).json_encode($evaluationB->revisions()->get()->toArray()).json_encode($note->toArray());
        foreach (['pros', 'cons', 'notes', 'recommendation', 'indicator_answers', 'withdrawal_reason', 'reason'] as $field) {
            $this->assertArrayNotHasKey($field, $evaluationB->fresh()->toArray());
            $this->assertArrayNotHasKey($field, $evaluationB->revisions()->first()->toArray());
        }
        $this->assertArrayNotHasKey('body', $note->toArray());
        foreach ([self::NOTES_B, 'HR-OPINION secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $serialized);
        }
    }

    /** security + avoid: evaluations are internal and never reach the candidate. */
    public function test_evaluations_never_reach_the_candidate(): void
    {
        Mail::fake();
        $this->atInterviewTime(); // 2026-10-06 11:00
        $this->evaluate($this->reviewerA, ['mark' => 'red', 'notes' => self::PROS_A]);

        // The candidate hears about a further interview; nothing of the evaluation travels with it.
        $second = $this->scheduleInterview($this->application->fresh(), '2026-10-09T10:00');
        $this->travelTo(Carbon::parse('2026-10-08 12:00:00'));
        app(RecruitmentInterviewNoticeService::class)->queueDueReminders();

        $count = 0;
        Mail::assertSent(RecruitmentInterviewMail::class, function (RecruitmentInterviewMail $mail) use (&$count) {
            $html = $mail->render();
            $count++;

            foreach ([self::PROS_A, self::CONS_A] as $secret) {
                $this->assertStringNotContainsString($secret, $html);
            }

            return true;
        });
        // The second interview's invitation and its reminder (the first invitation went before the fake).
        $this->assertSame(2, $count);
        $this->assertNotNull($second);
    }

    // ------------------------------------------------------------------
    // Exceptional cases
    // ------------------------------------------------------------------

    /**
     * edge: evaluation opens when HR records the interview as held — not
     * before its time, and not merely because its time has come.
     */
    public function test_evaluation_before_the_interview_is_held_is_refused(): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 09:59:00'));
        $errors = $this->assertValidationError(fn () => $this->evaluate($this->reviewerA), 'evaluation');
        $this->assertSame(__('recruitment-applicant.evaluations.errors.not_held'), $errors['evaluation'][0]);

        // Its time has come, but nobody has said it took place.
        $this->travelTo(Carbon::parse('2026-10-06 10:00:00'));
        $this->assertValidationError(fn () => $this->evaluate($this->reviewerA), 'evaluation');
        $this->actingAs($this->reviewerA);
        Livewire::test(EvaluationForm::class, ['interviewId' => $this->interview->id])
            ->assertSee(__('recruitment-applicant.evaluations.errors.not_held'))
            ->assertDontSee(__('recruitment-applicant.evaluations.submit'));
        $this->assertSame([], RecruitmentInterview::query()->awaitingEvaluationBy($this->reviewerA)->pluck('id')->all());

        // HR records it as held: evaluation opens.
        $this->outcome(Status::Completed);
        $this->assertSame([$this->interview->id], RecruitmentInterview::query()->awaitingEvaluationBy($this->reviewerA)->pluck('id')->all());
        $this->assertSame(1, $this->evaluate($this->reviewerA)->version);
    }

    /** edge + avoid: a cancelled interview (and a no-show) cannot be evaluated. */
    public function test_cancelled_and_no_show_interviews_cannot_be_evaluated(): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 11:00:00'));
        $this->scheduling()->cancel($this->hr, $this->interview->fresh(), Status::Scheduled, $this->interview->scheduled_at->toIso8601String(), 'candidate_declined', null);

        $errors = $this->assertValidationError(fn () => $this->evaluate($this->reviewerA), 'evaluation');
        $this->assertSame(__('recruitment-applicant.evaluations.errors.cancelled'), $errors['evaluation'][0]);

        $other = $this->scheduleInterview($this->application->fresh(), '2026-10-06T11:30');
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00'));
        $this->scheduling()->recordOutcome($this->hr, $other, $other->status, $other->scheduled_at->toIso8601String(), Status::NoShow, null);
        $this->assertValidationError(fn () => $this->evaluate($this->reviewerA, [], null, $other->fresh()), 'evaluation');
        $this->assertSame(0, Evaluation::query()->count());
    }

    /** edge: several reviewers writing at the same time; the same reviewer from two tabs. */
    public function test_concurrent_writes(): void
    {
        $this->atInterviewTime();

        // Different reviewers: each writes their own row, nothing is lost.
        foreach ([$this->reviewerA, $this->reviewerB] as $reviewer) {
            $this->evaluate($reviewer, ['notes' => 'by '.$reviewer->id]);
        }
        $this->assertSame(['by '.$this->reviewerA->id, 'by '.$this->reviewerB->id], Evaluation::query()->orderBy('id')->pluck('notes')->all());

        // Same reviewer, second tab opened before the first save: refused, not a second row.
        $this->assertValidationError(fn () => $this->evaluate($this->reviewerA, ['notes' => 'from tab 2'], null), 'evaluation');

        // Both tabs editing version 1: the first wins, the second is refused.
        $this->evaluate($this->reviewerA, ['notes' => 'tab 1 edit'], 1);
        $this->assertValidationError(fn () => $this->evaluate($this->reviewerA, ['notes' => 'tab 2 edit'], 1), 'evaluation');
        $this->assertSame('tab 1 edit', Evaluation::query()->where('reviewer_user_id', $this->reviewerA->id)->value('notes'));
        $this->assertSame(1, Evaluation::query()->where('reviewer_user_id', $this->reviewerA->id)->count());

        // The database itself refuses a second row per reviewer per interview.
        $this->assertThrows(fn () => DB::table('recruitment_interview_evaluations')->insert([
            'interview_id' => $this->interview->id, 'reviewer_user_id' => $this->reviewerA->id,
            'recommendation' => 'yes', 'version' => 1, 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]), UniqueConstraintViolationException::class);

        // The Livewire form offers a reload after a stale save.
        $this->actingAs($this->reviewerB);
        $form = Livewire::test(EvaluationForm::class, ['interviewId' => $this->interview->id]);
        $this->evaluate($this->reviewerB, ['notes' => 'saved elsewhere'], 1);
        $form->set('notes', 'stale edit')->call('save')
            ->assertHasErrors('evaluation')
            ->assertSee(__('recruitment-applicant.evaluations.reload'))
            ->call('reload')
            ->assertSet('notes', 'saved elsewhere')
            ->assertSet('expectedVersion', 2);
    }

    /** HR records a separate opinion without changing the participant's evaluation. */
    public function test_hr_adds_an_opinion_note_without_changing_the_evaluation(): void
    {
        $this->atInterviewTime();
        $evaluation = $this->evaluate($this->reviewerA, ['mark' => 'red', 'notes' => self::PROS_A]);

        $this->assertValidationError(fn () => $this->service()->addNote($this->hr, $evaluation, '  '), 'opinionNote');

        $this->actingAs($this->hr);
        Livewire::test(EvaluationSummary::class, ['interviewId' => $this->interview->id])
            ->call('beginNote', $evaluation->id)
            ->set('opinionNote', 'HR recommends a second interview before deciding.')
            ->call('addNote')
            ->assertHasNoErrors()
            ->assertSee('HR recommends a second interview before deciding.');

        $evaluation->refresh();
        $this->assertSame('red', $evaluation->indicator_answers['mission_alignment']['mark']);
        $this->assertSame(1, $evaluation->version);
        $this->assertSame($this->reviewerA->id, $evaluation->updated_by_user_id);
        $this->assertSame(1, $evaluation->revisions()->count());
        $note = $evaluation->opinionNotes()->sole();
        $this->assertSame($this->hr->id, $note->author_user_id);
        $this->assertSame('HR recommends a second interview before deciding.', $note->body);
        $audit = Activity::query()->where('description', 'recruitment_interview_evaluation.note_added')->sole();
        $this->assertStringNotContainsString($note->body, json_encode($audit->properties));
    }

    // ------------------------------------------------------------------
    // Closing, history, deletion
    // ------------------------------------------------------------------

    /** Evaluation can close after completion; HR may still add a separate note. */
    public function test_evaluation_closes_after_completion(): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 11:00:00'));
        $this->assertValidationError(fn () => $this->service()->close($this->hr, $this->interview->fresh(), Status::Scheduled), 'evaluation');
        $this->assertThrows(fn () => $this->service()->close($this->reviewerA, $this->interview->fresh(), Status::Scheduled), AuthorizationException::class);

        $this->outcome(Status::Completed);
        $evaluation = $this->evaluate($this->reviewerA);
        $this->actingAs($this->hr);
        Livewire::test(EvaluationSummary::class, ['interviewId' => $this->interview->id])
            ->call('closeEvaluations')
            ->assertHasNoErrors()
            ->assertSee(__('recruitment-applicant.evaluations.closed_on', ['date' => '2026-10-06 11:00']));
        $this->assertValidationError(fn () => $this->service()->close($this->hr, $this->interview->fresh(), Status::Completed), 'evaluation');

        $errors = $this->assertValidationError(fn () => $this->evaluate($this->reviewerA, ['notes' => 'late edit'], 1), 'evaluation');
        $this->assertSame(__('recruitment-applicant.evaluations.errors.closed'), $errors['evaluation'][0]);
        $this->assertValidationError(fn () => $this->evaluate($this->reviewerB), 'evaluation');

        $closeAudit = Activity::query()->where('description', 'recruitment_interview.evaluations_closed')->sole();
        $this->assertSame($this->interview->id, $closeAudit->subject_id);
        $this->assertSame($this->hr->id, $closeAudit->causer_id);

        // HR's later opinion is separate and does not reopen or alter evaluation.
        $this->service()->addNote($this->hr, $evaluation, 'HR would like another reference check.');
        $evaluation->refresh();
        $this->assertSame('green', $evaluation->indicator_answers['mission_alignment']['mark']);
        $this->assertSame(1, $evaluation->version);
        $this->assertSame(1, $evaluation->opinionNotes()->count());
        $this->assertTrue($this->interview->fresh()->evaluationsClosed(), 'Adding a note does not reopen evaluation.');
    }

    /** rules: the optional policy — evaluation closes itself N days after completion. */
    public function test_evaluation_can_close_automatically_by_policy(): void
    {
        config(['recruitment.evaluations.auto_close_days' => 3]);
        $this->atInterviewTime();

        $this->travelTo(Carbon::parse('2026-10-09 10:59:00'));
        $this->evaluate($this->reviewerA);

        $this->travelTo(Carbon::parse('2026-10-09 11:01:00'));
        $this->assertValidationError(fn () => $this->evaluate($this->reviewerB), 'evaluation');
    }

    /** integrity + avoid: every change keeps the full history; audit entries name changes without repeating content. */
    public function test_edits_never_lose_history_and_are_audited(): void
    {
        $this->atInterviewTime();
        $this->evaluate($this->reviewerA, ['mark' => 'not_observed', 'notes' => 'first']);
        $this->evaluate($this->reviewerA, ['mark' => 'green', 'notes' => 'second'], 1);
        $evaluation = $this->evaluate($this->reviewerA, ['mark' => 'green', 'notes' => 'second'], 2);
        $this->assertSame(2, $evaluation->version, 'Saving the same content again is not a change.');
        $evaluation = $this->evaluate($this->reviewerA, ['mark' => 'red', 'notes' => 'third'], 2);

        $this->assertSame(
            [[1, 'created', 'first', 'not_observed'], [2, 'updated', 'second', 'green'], [3, 'updated', 'third', 'red']],
            $evaluation->revisions()->orderBy('version')->get()->map(fn ($r) => [$r->version, $r->action, $r->notes, $r->indicator_answers['mission_alignment']['mark']])->all(),
        );

        $audit = Activity::query()->where('log_name', RecruitmentInterviewEvaluationService::AUDIT_LOG)->orderBy('id')->get();
        $this->assertSame(['recruitment_interview_evaluation.created', 'recruitment_interview_evaluation.updated', 'recruitment_interview_evaluation.updated'], $audit->pluck('description')->all());
        $this->assertSame(['notes', 'indicator_answers'], $audit->last()->properties['changed_fields']);
        foreach ($audit as $entry) {
            $this->assertStringNotContainsString('third', json_encode($entry->properties));
            $this->assertStringNotContainsString('"no"', json_encode($entry->properties));
        }

        // History is append-only.
        $this->expectException(LogicException::class);
        $evaluation->revisions()->first()->forceFill(['notes' => 'rewritten'])->save();
    }

    /** integrity: linked to its interview and its reviewer. */
    public function test_an_evaluation_belongs_to_an_interview_and_a_reviewer(): void
    {
        $this->atInterviewTime();
        $evaluation = $this->evaluate($this->reviewerA);

        $this->assertTrue($evaluation->interview->is($this->interview));
        $this->assertTrue($evaluation->reviewer->is($this->reviewerA));
        $this->assertTrue($this->interview->evaluations->first()->is($evaluation));
    }

    /** Evaluations cannot be deleted, corrected, or withdrawn by HR. */
    public function test_evaluations_cannot_be_deleted_corrected_or_withdrawn(): void
    {
        $this->atInterviewTime();
        $evaluation = $this->evaluate($this->reviewerA, ['mark' => 'red', 'notes' => self::PROS_A]);
        $this->evaluate($this->reviewerB, ['mark' => 'green']);

        $this->assertThrows(fn () => $evaluation->delete(), LogicException::class);
        $this->assertThrows(fn () => Evaluation::query()->whereKey($evaluation->id)->delete(), LogicException::class);
        $this->assertThrows(fn () => $this->interview->evaluations()->delete(), LogicException::class);
        $this->assertThrows(fn () => $evaluation->revisions()->first()->delete(), LogicException::class);

        $evaluation->refresh();
        $this->assertFalse($evaluation->isWithdrawn());
        $this->assertSame(self::PROS_A, $evaluation->notes, 'The content stays.');
        $this->assertSame(1, $evaluation->version);
        $this->assertSame(['green_count' => 1, 'red_count' => 1, 'red_in_general' => true], $this->service()->indicatorTotals($this->application));
    }

    /** Held: each reviewer is told their evaluation is needed, with a link straight to their form. */
    public function test_reviewers_are_notified_when_the_interview_is_held(): void
    {
        Notification::fake();
        $this->atInterviewTime();

        $link = route('recruitment.interviews.show', ['interviewId' => $this->interview->id]).'#my-evaluation';
        foreach ([$this->reviewerA, $this->reviewerB] as $reviewer) {
            Notification::assertSentTo($reviewer, ParticipantNotice::class, fn (ParticipantNotice $notice): bool => $notice->kind === ParticipantNotice::EVALUATION_OPEN
                && $notice->toArray($reviewer)['url'] === $link);
        }
        Notification::assertNotSentTo($this->hr, ParticipantNotice::class, fn (ParticipantNotice $notice): bool => $notice->kind === ParticipantNotice::EVALUATION_OPEN);
    }

    /** scope: reviewers find the interviews waiting on their evaluation. */
    public function test_reviewers_can_list_the_interviews_waiting_for_their_evaluation(): void
    {
        $later = $this->scheduleInterview($this->application->fresh(), '2026-10-12T10:00');
        $this->atInterviewTime();
        $this->actingAs($this->reviewerA);
        $evaluateLink = route('recruitment.interviews.show', ['interviewId' => $this->interview->id]).'#my-evaluation';

        // Held and not yet evaluated: waiting. The later one has not been held.
        $this->assertSame([$this->interview->id], RecruitmentInterview::query()->awaitingEvaluationBy($this->reviewerA)->pluck('id')->all());
        Livewire::test(Index::class)
            ->assertViewHas('waitingCount', 1)
            ->assertSee('Candidate One')
            ->assertSee($evaluateLink, false);

        $this->evaluate($this->reviewerA);

        $this->assertSame([], RecruitmentInterview::query()->awaitingEvaluationBy($this->reviewerA)->pluck('id')->all());
        Livewire::test(Index::class)
            ->assertViewHas('waitingCount', 0)
            ->assertDontSee($evaluateLink, false);

        // Reviewer B still owes theirs.
        $this->assertSame([$this->interview->id], RecruitmentInterview::query()->awaitingEvaluationBy($this->reviewerB)->pluck('id')->all());
        $this->assertNotNull($later);
    }

    private function completeRepeatInterview(RecruitmentInterview $interview): void
    {
        $this->scheduling()->recordOutcome(
            $this->hr, $interview, $interview->status, $interview->scheduled_at->toIso8601String(), Status::Completed, null,
        );
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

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

    private function without(User $user, array $permissions): User
    {
        Role::findByName($user->myRole(), 'web')->revokePermissionTo($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->fresh();
    }

    private function service(): RecruitmentInterviewEvaluationService
    {
        return app(RecruitmentInterviewEvaluationService::class);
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

    private function reschedule(array $overrides): void
    {
        $interview = $this->interview->fresh();

        $this->scheduling()->update($this->hr, $interview, $interview->status, $interview->scheduled_at->toIso8601String(), array_merge([
            'objective' => $interview->objective,
            'startsAt' => $interview->scheduled_at->format('Y-m-d\TH:i'),
            'duration' => 60,
            'locationType' => $interview->location_type,
            'locationValue' => $interview->location_value,
            'participants' => $interview->currentParticipants()->pluck('role', 'user_id')->all(),
        ], $overrides), null);
    }

    /** Evaluation opens when HR records the interview as held: after it, at 11:00. */
    private function atInterviewTime(): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 11:00:00'));
        $this->outcome(Status::Completed);
    }

    private function outcome(string $outcome): void
    {
        $interview = $this->interview->fresh();
        $this->scheduling()->recordOutcome($this->hr, $interview, $interview->status, $interview->scheduled_at->toIso8601String(), $outcome, null);
    }

    private function evaluate(User $reviewer, array $input = [], ?int $expectedVersion = null, ?RecruitmentInterview $interview = null): Evaluation
    {
        $mark = $input['mark'] ?? 'green';

        return $this->service()->submit($reviewer, ($interview ?? $this->interview)->fresh(), [
            'notes' => $input['notes'] ?? null,
            'indicatorAnswers' => [
                'mission_alignment' => ['mark' => $mark, 'note' => $mark === 'red' ? 'Red mark rationale' : ''],
            ],
        ], $expectedVersion);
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
