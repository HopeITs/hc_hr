<?php

namespace App\Livewire\Recruitment\Interviews;

use App\Enums\RecruitmentApplicationStatus;
use App\Enums\RecruitmentInterviewLocationType;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentInterview;
use App\Models\RecruitmentInterviewParticipant;
use App\Models\User;
use App\Services\RecruitmentInterviewSchedulingService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Phase 2 Task 7: schedule an interview for an application, or edit one.
 *
 * On edit, a change of time or place is a reschedule and needs a reason; the
 * service decides that from what actually changed, not from which button was
 * pressed. The status and start time the user opened the form with are
 * locked here and handed to the service, which refuses if someone else
 * changed the interview in between.
 *
 * Both the component and the service authorize: this guards the screen, the
 * service the action. The meeting link is loaded into the form only for a
 * user allowed to see it — and the form is HR-only anyway.
 *
 * An M7 tie-break draft (AwaitingScheduling) opens through the edit route but
 * is not an edit: it has no slot to change, so the form starts empty, asks
 * for no reschedule reason, and save() gives the draft its first slot through
 * scheduleDraft(), which keeps the draft's number and round.
 */
class Form extends Component
{
    public const OBJECTIVE_OTHER = 'other';

    #[Locked]
    public ?int $applicationId = null;

    #[Locked]
    public ?int $interviewId = null;

    #[Locked]
    public ?string $expectedStatus = null;

    #[Locked]
    public ?string $expectedStartsAt = null;

    /** The interview is an M7 tie-break draft being given its first slot. */
    #[Locked]
    public bool $isDraft = false;

    /**
     * A preset key from config recruitment.interviews.objectives, OBJECTIVE_OTHER,
     * or none ('' or null: the select sends null for its empty option).
     */
    public ?string $objective = null;

    /** HR's own words, when $objective is OBJECTIVE_OTHER. */
    public string $objectiveOther = '';

    /** Local wall-clock time, Y-m-d\TH:i, in the application timezone. */
    public string $startsAt = '';

    public int|string $duration = 60;

    public string $locationType = RecruitmentInterviewLocationType::InPerson;

    public string $locationValue = '';

    public string $meetingUrl = '';

    /** @var array<int|string, string> [user_id => role] */
    public array $participants = [];

    /** @var array<string, int> [required seat => attendee user id] */
    public array $requiredParticipants = [];

    /** @var array<string, int> [required seat => role owner user id] */
    #[Locked]
    public array $requiredParticipantOwners = [];

    public ?string $newParticipantId = null;

    public string $newParticipantRole = RecruitmentInterviewParticipant::ROLE_INTERVIEWER;

    /** Edit only: why the time or place is changing. Internal, never emailed. */
    public string $reason = '';

    public bool $notifyCandidate = true;

    #[Locked]
    public bool $fromCalendar = false;

    public function mount(?int $applicationId = null, ?int $interviewId = null): void
    {
        $scheduling = app(RecruitmentInterviewSchedulingService::class);

        if ($interviewId !== null) {
            $interview = $this->resolveInterview($interviewId);
            Gate::authorize('manage', $interview);

            if ($interview->isAwaitingScheduling()) {
                $this->mountDraft($scheduling, $interview);

                return;
            }

            abort_unless($interview->isOpen(), 404);

            $timezone = $scheduling->timezone();
            $this->interviewId = $interview->getKey();
            $this->applicationId = $interview->application_id;
            $this->expectedStatus = $interview->status;
            $this->expectedStartsAt = $interview->scheduled_at->toIso8601String();
            $this->fillObjective($interview->objective);
            $this->startsAt = $interview->scheduled_at->copy()->setTimezone($timezone)->format('Y-m-d\TH:i');
            $this->duration = $interview->ends_at ? (int) $interview->scheduled_at->diffInMinutes($interview->ends_at) : 60;
            $this->locationType = $interview->location_type;
            $this->locationValue = (string) $interview->location_value;
            $this->meetingUrl = Gate::allows('viewMeetingLink', $interview) ? (string) $interview->meeting_url : '';
            $assignments = $scheduling->requiredParticipantAssignments(auth()->user(), $interview->application, $interview);
            $this->requiredParticipantOwners = collect($assignments)->mapWithKeys(fn (array $assignment, string $seat): array => [$seat => $assignment['owner_id']])->all();
            $this->requiredParticipants = collect($assignments)->mapWithKeys(fn (array $assignment, string $seat): array => [$seat => $assignment['attendee_id']])->all();
            $this->participants = $interview->currentParticipants()
                ->whereNotIn('user_id', array_values($this->requiredParticipants))
                ->pluck('role', 'user_id')->all();

            return;
        }

        abort_if($applicationId === null, 404);
        $application = $this->resolveApplication($applicationId);
        Gate::authorize('schedule', [RecruitmentInterview::class, $application]);

        // A tie-break draft is waiting: a new interview would be refused on
        // save (draft_pending), so open the draft instead of an empty form.
        $draftId = RecruitmentInterview::query()->where('application_id', $application->getKey())->awaitingScheduling()->value('id');
        if ($draftId !== null) {
            $this->redirectRoute('recruitment.interviews.edit', ['interviewId' => $draftId]);

            return;
        }

        $this->applicationId = $application->getKey();
        $date = request()->query('date');
        if (is_string($date) && Validator::make(['date' => $date], ['date' => ['date_format:Y-m-d', 'after_or_equal:today']])->passes()) {
            $this->startsAt = $date.'T09:00';
        }
        $this->fromCalendar = request()->boolean('from_calendar');
        $this->duration = (int) config('recruitment.interviews.default_duration_minutes', 60);
        $assignments = $scheduling->requiredParticipantAssignments(auth()->user(), $application);
        $this->requiredParticipantOwners = collect($assignments)->mapWithKeys(fn (array $assignment, string $seat): array => [$seat => $assignment['owner_id']])->all();
        $this->requiredParticipants = collect($assignments)->mapWithKeys(fn (array $assignment, string $seat): array => [$seat => $assignment['attendee_id']])->all();

        if ($application->status === RecruitmentApplicationStatus::Finalist) {
            $this->fillObjective('final_interview');
        }
    }

    /** Form state only; the list is validated again, user by user, on save. */
    public function addParticipant(): void
    {
        $userId = filter_var($this->newParticipantId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($userId === false || ! in_array($this->newParticipantRole, RecruitmentInterviewParticipant::roles(), true)) {
            return;
        }

        if (in_array($userId, array_values($this->requiredParticipants), true)) {
            return;
        }

        $this->participants[$userId] = $this->newParticipantRole;
        $this->newParticipantId = null;
        $this->resetErrorBag('participants');
    }

    public function removeParticipant(int $userId): void
    {
        unset($this->participants[$userId]);
    }

    public function save(RecruitmentInterviewSchedulingService $scheduling): void
    {
        // Errors from a previous attempt must not outlive the fix.
        $this->resetErrorBag();

        if ($this->objective === self::OBJECTIVE_OTHER && trim($this->objectiveOther) === '') {
            $this->addError('objective', __('recruitment-applicant.interviews.errors.objective_other_required'));

            return;
        }

        $input = [
            'objective' => $this->objectiveValue(),
            'startsAt' => $this->startsAt,
            'duration' => $this->duration,
            'locationType' => $this->locationType,
            'locationValue' => $this->locationValue,
            'meetingUrl' => $this->meetingUrl,
            'participants' => $this->participants,
            'requiredParticipants' => $this->requiredParticipants,
        ];

        try {
            if ($this->isDraft) {
                $draft = $this->resolveInterview((int) $this->interviewId);
                Gate::authorize('manage', $draft);
                Gate::authorize('schedule', [RecruitmentInterview::class, $this->resolveApplication((int) $draft->application_id)]);

                $interview = $scheduling->scheduleDraft(auth()->user(), $draft, $input, $this->notifyCandidate);
                session()->flash('recruitment_toast', __('recruitment-applicant.interviews.draft.scheduled'));
            } elseif ($this->interviewId !== null) {
                $interview = $this->resolveInterview($this->interviewId);
                Gate::authorize('manage', $interview);

                $interview = $scheduling->update(
                    auth()->user(),
                    $interview,
                    (string) $this->expectedStatus,
                    (string) $this->expectedStartsAt,
                    $input,
                    $this->reason,
                    $this->notifyCandidate,
                );
                session()->flash('recruitment_toast', __('recruitment-applicant.interviews.updated'));
            } else {
                $application = $this->resolveApplication((int) $this->applicationId);
                Gate::authorize('schedule', [RecruitmentInterview::class, $application]);

                $interview = $scheduling->schedule(auth()->user(), $application, $input, $this->notifyCandidate);
                session()->flash('recruitment_toast', __('recruitment-applicant.interviews.scheduled'));
            }
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            return;
        }

        if ($this->fromCalendar) {
            $this->redirectRoute('recruitment.interviews.index', ['view' => 'calendar', 'month' => substr($this->startsAt, 0, 7)], navigate: true);

            return;
        }

        $this->redirectRoute('recruitment.interviews.show', ['interviewId' => $interview->getKey()], navigate: true);
    }

    public function render(RecruitmentInterviewSchedulingService $scheduling)
    {
        $application = $this->resolveApplication((int) $this->applicationId);
        $interview = $this->interviewId ? $this->resolveInterview($this->interviewId) : null;
        $shortNoticeHours = max(0, (int) config('recruitment.interviews.reschedule_warning_hours', 24));
        $chosen = User::query()->whereKey(array_keys($this->participants))->with('profile')->get()->keyBy('id');
        $activeUsers = User::query()
            ->whereHas('profile', fn ($query) => $query->where('is_active', true))
            ->with('profile.contracts.position.jobLevel')
            ->get()
            ->sortBy(fn (User $user) => $user->profile?->name)
            ->values();

        return view('livewire.recruitment.interviews.form', [
            'application' => $application->loadMissing('applicant', 'campaign.vacancy.position'),
            'interview' => $interview,
            // Shown before saving; the service assigns the real one under the lock.
            'interviewNumber' => $interview?->interview_number ?? RecruitmentInterview::nextNumberFor($application->getKey()),
            'objectivePresets' => RecruitmentInterview::objectivePresets(),
            'chosen' => $chosen,
            'requiredOwners' => User::query()->whereKey(array_values($this->requiredParticipantOwners))->with('profile')->get()->keyBy('id'),
            'requiredAttendees' => User::query()->whereKey(array_values($this->requiredParticipants))->with('profile')->get()->keyBy('id'),
            'substituteCandidates' => $activeUsers,
            // Only active staff can be added; someone already on the interview
            // who became inactive stays listed (and flagged) until removed.
            'candidates' => $activeUsers
                ->whereNotIn('id', array_merge(array_map('intval', array_keys($this->participants)), array_values($this->requiredParticipants)))
                ->values(),
            'timezone' => $scheduling->timezone(),
            'shortNoticeHours' => $shortNoticeHours,
            'shortNoticeReschedule' => $interview !== null
                && $interview->scheduled_at !== null
                && $this->startsAt !== $interview->scheduled_at->copy()->setTimezone($scheduling->timezone())->format('Y-m-d\TH:i')
                && ($newTime = $scheduling->parseLocal($this->startsAt)) !== null
                && $newTime->isFuture()
                && $newTime->lt(now()->addHours($shortNoticeHours)),
            'isReopenable' => $application->status === RecruitmentApplicationStatus::Rejected,
        ]);
    }

    /**
     * A tie-break draft: nothing to edit yet, so the slot starts empty, as for
     * a new interview, and the panel from the seats' owners. Scheduling it is
     * scheduling for its application, so that ability is asked too.
     */
    private function mountDraft(RecruitmentInterviewSchedulingService $scheduling, RecruitmentInterview $draft): void
    {
        $application = $this->resolveApplication((int) $draft->application_id);
        Gate::authorize('schedule', [RecruitmentInterview::class, $application]);

        $this->isDraft = true;
        $this->interviewId = $draft->getKey();
        $this->applicationId = $application->getKey();
        $this->expectedStatus = $draft->status;
        $this->expectedStartsAt = '';
        $this->fillObjective($draft->objective);
        $this->duration = (int) config('recruitment.interviews.default_duration_minutes', 60);
        $assignments = $scheduling->requiredParticipantAssignments(auth()->user(), $application, $draft);
        $this->requiredParticipantOwners = collect($assignments)->mapWithKeys(fn (array $assignment, string $seat): array => [$seat => $assignment['owner_id']])->all();
        $this->requiredParticipants = collect($assignments)->mapWithKeys(fn (array $assignment, string $seat): array => [$seat => $assignment['attendee_id']])->all();
        $this->participants = $draft->currentParticipants()
            ->whereNotIn('user_id', array_values($this->requiredParticipants))
            ->pluck('role', 'user_id')->all();
    }

    /** What is stored: a preset key, HR's own words, or null. */
    private function objectiveValue(): ?string
    {
        $value = $this->objective === self::OBJECTIVE_OTHER ? $this->objectiveOther : (string) $this->objective;

        return trim($value) ?: null;
    }

    private function fillObjective(?string $stored): void
    {
        $stored = trim((string) $stored);

        if ($stored === '' || in_array($stored, RecruitmentInterview::objectivePresets(), true)) {
            $this->objective = $stored;
            $this->objectiveOther = '';

            return;
        }

        $this->objective = self::OBJECTIVE_OTHER;
        $this->objectiveOther = $stored;
    }

    private function resolveApplication(int $applicationId): RecruitmentApplication
    {
        $application = RecruitmentApplication::query()->visibleTo(auth()->user())->findOrFail($applicationId);
        Gate::authorize('view', $application);

        return $application;
    }

    private function resolveInterview(int $interviewId): RecruitmentInterview
    {
        return RecruitmentInterview::query()->visibleTo(auth()->user())->findOrFail($interviewId);
    }
}
