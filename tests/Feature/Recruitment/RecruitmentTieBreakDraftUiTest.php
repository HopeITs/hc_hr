<?php

namespace Tests\Feature\Recruitment;

use App\Enums\RecruitmentApplicationStatus as AppStatus;
use App\Enums\RecruitmentInterviewStatus as Status;
use App\Livewire\Recruitment\Applicants\ApplicationInterviews;
use App\Livewire\Recruitment\Applicants\Show as ApplicantShow;
use App\Livewire\Recruitment\Interviews\Board;
use App\Livewire\Recruitment\Interviews\Form;
use App\Livewire\Recruitment\Interviews\Show;
use App\Models\City;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentInterview;
use App\Models\RecruitmentInterviewParticipant as Participant;
use App\Models\User;
use App\Services\RecruitmentInterviewEvaluationService;
use App\Services\RecruitmentInterviewSchedulingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Concerns\BuildsRecruitmentApplications;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * M7 tie-break drafts in the interface: the board lists them under "Awaiting
 * scheduling", the interview page and the application panel render them
 * without a date, and the form opened on one schedules it in place
 * (RecruitmentInterviewSchedulingService::scheduleDraft).
 *
 * Fixture as RecruitmentTieBreakDraftInterviewTest: one seat, two candidates
 * evaluated green by reviewers A and B, a tie once the last evaluation lands.
 */
class RecruitmentTieBreakDraftUiTest extends TestCase
{
    use BuildsRecruitmentApplications, CreatesHrFixtures, RefreshDatabase;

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

        $homs = $this->makeCity('HMS', '002');
        $this->hr = $this->hr($homs);
        $this->reviewerA = $this->makeUser($homs, 'employee');
        $this->reviewerB = $this->makeUser($homs, 'manager');

        $this->application = $this->applyTo($this->makeCampaignIn($homs), $this->makeApplicant('Candidate One'));
        $this->shortlist($this->application);
        $this->interview = $this->scheduleInterview($this->application->fresh());

        $this->other = $this->applyTo($this->application->campaign, $this->makeApplicant('Candidate Two'), ['status' => AppStatus::Shortlisted]);
        $this->otherInterview = $this->scheduleInterview($this->other, '2026-10-07T10:00');

        $this->makeTie();
        $this->actingAs($this->hr);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_board_lists_drafts_under_awaiting_scheduling_with_their_source(): void
    {
        $draft = $this->draftOf($this->application);

        Livewire::test(Board::class)
            ->assertSeeHtml('data-testid="board-awaiting-scheduling"')
            ->assertSee(__('recruitment-applicant.interviews.draft.board_title'))
            ->assertSee($draft->sourceLabel())
            ->assertSee(__('recruitment-applicant.interviews.not_scheduled_yet'))
            ->assertSeeHtml('data-testid="board-schedule-draft"')
            ->assertSee(route('recruitment.interviews.edit', ['interviewId' => $draft->id]), false);
    }

    public function test_the_interview_page_renders_a_draft_with_schedule_and_cancel_only(): void
    {
        $draft = $this->draftOf($this->application);

        Livewire::test(Show::class, ['interviewId' => $draft->id])
            ->assertOk()
            ->assertSee(__('recruitment-applicant.interviews.not_scheduled_yet'))
            ->assertSee($draft->sourceLabel())
            ->assertSeeHtml('data-testid="interview-schedule-draft"')
            ->assertSeeHtml('id="interview-action-cancel"')
            ->assertDontSeeHtml('wire:click="beginOutcome');
    }

    public function test_a_draft_can_be_cancelled_from_its_page(): void
    {
        $draft = $this->draftOf($this->application);

        Livewire::test(Show::class, ['interviewId' => $draft->id])
            ->call('beginCancel')
            ->assertSee(__('recruitment-applicant.interviews.draft.cancel_hint'))
            ->set('cancelReason', app(RecruitmentInterviewSchedulingService::class)->cancellationReasons()[0])
            ->call('cancelInterview')
            ->assertHasNoErrors();

        $this->assertSame(Status::Cancelled, $draft->fresh()->status);
    }

    public function test_an_outcome_cannot_be_opened_on_a_draft(): void
    {
        Livewire::test(Show::class, ['interviewId' => $this->draftOf($this->application)->id])
            ->call('beginOutcome', Status::Completed)
            ->assertForbidden();
    }

    public function test_the_form_on_a_draft_schedules_it_in_place(): void
    {
        $draft = $this->draftOf($this->application);
        $number = $draft->interview_number;

        $component = Livewire::test(Form::class, ['interviewId' => $draft->id])
            ->assertSet('isDraft', true)
            ->assertSet('startsAt', '')
            ->assertSee(__('recruitment-applicant.interviews.draft.title'))
            ->assertSeeHtml('data-testid="tie-break-panel-rule"')
            ->assertDontSeeHtml('wire:model="reason"');

        $component
            ->set('startsAt', '2026-10-08T10:00')
            ->set('locationValue', 'Homs office')
            // The required HR and hiring-manager seats are pre-filled and count towards the
            // 2-3 reviewer panel: one more reviewer makes three.
            ->set('participants', [$this->reviewerA->id => Participant::ROLE_INTERVIEWER])
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('recruitment.interviews.show', ['interviewId' => $draft->id]));

        $scheduled = $draft->fresh();
        $this->assertSame(Status::Scheduled, $scheduled->status);
        $this->assertSame($number, $scheduled->interview_number);
        $this->assertNotNull($scheduled->scheduled_at);
        $this->assertSame(0, RecruitmentInterview::query()->where('status', Status::AwaitingScheduling)->where('application_id', $this->application->id)->count());
    }

    public function test_the_application_panel_shows_the_draft_first_with_its_schedule_button(): void
    {
        $draft = $this->draftOf($this->application);

        Livewire::test(ApplicationInterviews::class, ['applicationId' => $this->application->id])
            ->assertSee(__('recruitment-applicant.interviews.not_scheduled_yet'))
            ->assertSeeHtml('data-testid="application-interview-source"')
            ->assertSeeHtml('data-testid="application-schedule-draft"')
            ->assertSee(route('recruitment.interviews.edit', ['interviewId' => $draft->id]), false);
    }

    public function test_the_applicant_page_points_the_next_step_at_the_draft(): void
    {
        $draft = $this->draftOf($this->application);

        Livewire::test(ApplicantShow::class, ['applicantId' => $this->application->applicant_id])
            ->assertSeeHtml('data-testid="applicant-schedule-draft"')
            ->assertSee(route('recruitment.interviews.edit', ['interviewId' => $draft->id]), false);
    }

    private function makeTie(): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 11:00:00'));
        $this->complete($this->interview);
        $this->evaluate($this->reviewerA, $this->interview);
        $this->evaluate($this->reviewerB, $this->interview);

        $this->travelTo(Carbon::parse('2026-10-07 11:00:00'));
        $this->complete($this->otherInterview);
        $this->evaluate($this->reviewerA, $this->otherInterview);
        $this->evaluate($this->reviewerB, $this->otherInterview);

        $this->assertSame(1, RecruitmentInterview::query()->where('status', Status::AwaitingScheduling)->where('application_id', $this->application->id)->count());
    }

    private function draftOf(RecruitmentApplication $application): RecruitmentInterview
    {
        return RecruitmentInterview::query()->where('application_id', $application->id)
            ->where('status', Status::AwaitingScheduling)->sole();
    }

    private function complete(RecruitmentInterview $interview): void
    {
        $interview = $interview->fresh();
        $this->scheduling()->recordOutcome(
            $this->hr, $interview, $interview->status, $interview->scheduled_at->toIso8601String(), Status::Completed, null,
        );
    }

    private function evaluate(User $reviewer, RecruitmentInterview $interview): void
    {
        app(RecruitmentInterviewEvaluationService::class)->submit($reviewer, $interview->fresh(), [
            'notes' => null,
            'indicatorAnswers' => ['mission_alignment' => ['mark' => 'green', 'note' => '']],
        ], null);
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
}
