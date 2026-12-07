<?php

namespace App\Livewire\Recruitment\Interviews;

use App\Enums\RecruitmentInterviewStatus;
use App\Livewire\Concerns\GuardsModalClose;
use App\Livewire\Concerns\WithFeedback;
use App\Models\RecruitmentInterview;
use App\Services\RecruitmentInterviewEvaluationService;
use App\Services\RecruitmentInterviewSchedulingService;
use App\Traits\WithAlerts;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Phase 2 Task 7: one interview.
 *
 * Seen by its participants and by HR in scope. The meeting link is rendered
 * only through the viewMeetingLink ability; it is never a public property,
 * so it never reaches the browser of anyone else.
 *
 * HR with schedule-interviews can cancel it (the candidate declined, someone
 * is unavailable, a mistake) or record how it went (held / no-show) once it
 * has started. Each action has an open / confirm pair, shown in a popup (the
 * Leaves decision popup, <x-modal.dialog>); the status and time the user saw
 * are locked when the popup opens and checked by the service.
 */
class Show extends Component
{
    use GuardsModalClose, WithAlerts, WithFeedback, WithFileUploads;

    #[Locked]
    public int $interviewId;

    /** 'cancel' | 'completed' | 'no_show' | null */
    #[Locked]
    public ?string $panel = null;

    /**
     * Whether the popup is showing. Not locked: the popup closes itself on
     * Escape or a click outside, and writes that back. Which action it holds
     * is $panel, which stays locked.
     */
    public bool $panelOpen = false;

    #[Locked]
    public ?string $expectedStatus = null;

    #[Locked]
    public ?string $expectedStartsAt = null;

    public string $cancelReason = '';

    /** Internal: kept on the interview, never sent to the candidate. */
    public string $cancelNote = '';

    public bool $notifyCandidate = true;

    /** Internal note on the outcome. */
    public string $outcomeNote = '';

    public mixed $attachment = null;

    public function mount(int $interviewId): void
    {
        $this->interviewId = $interviewId;
        $this->resolveInterview();

        if ($message = session()->pull('recruitment_toast')) {
            $this->successToast($message);
        }
    }

    /** The viewer saved their evaluation on this page: re-render so the "evaluation due" note goes. */
    #[On('recruitment-evaluations-changed')]
    public function refreshEvaluationDue(): void {}

    public function beginCancel(): void
    {
        $this->openPanel('cancel');
    }

    public function beginOutcome(string $outcome): void
    {
        abort_unless(in_array($outcome, [RecruitmentInterviewStatus::Completed, RecruitmentInterviewStatus::NoShow], true), 403);

        $this->openPanel($outcome);
    }

    /** The user backs out: the panel closes and focus returns to the button that opened it. */
    public function dismissPanel(): void
    {
        $opener = $this->panel !== null ? 'interview-action-'.$this->panel : 'interview-title';

        $this->closePanel();
        $this->dispatch('focus-element', id: $opener);
    }

    public function cancelInterview(RecruitmentInterviewSchedulingService $scheduling): void
    {
        abort_unless($this->panel === 'cancel', 404);

        $interview = $this->resolveInterview();
        Gate::authorize('manage', $interview);

        $this->attempt(fn () => $scheduling->cancel(
            auth()->user(),
            $interview,
            (string) $this->expectedStatus,
            (string) $this->expectedStartsAt,
            $this->cancelReason,
            $this->cancelNote,
            $this->notifyCandidate,
        ), __('recruitment-applicant.interviews.cancelled'));
    }

    public function recordOutcome(RecruitmentInterviewSchedulingService $scheduling): void
    {
        abort_unless(in_array($this->panel, [RecruitmentInterviewStatus::Completed, RecruitmentInterviewStatus::NoShow], true), 404);

        $interview = $this->resolveInterview();
        Gate::authorize('manage', $interview);

        $this->attempt(fn () => $scheduling->recordOutcome(
            auth()->user(),
            $interview,
            (string) $this->expectedStatus,
            (string) $this->expectedStartsAt,
            (string) $this->panel,
            $this->outcomeNote,
        ), __('recruitment-applicant.interviews.outcome_recorded'));
    }

    public function uploadAttachment(): void
    {
        $interview = $this->resolveInterview();
        Gate::authorize('manage', $interview);

        $this->validate([
            'attachment' => [
                'required', 'file', 'max:12288',
                'mimetypes:audio/mpeg,audio/mp4,audio/x-m4a,audio/wav,audio/x-wav,video/mp4,video/webm,application/pdf,image/jpeg,image/png',
            ],
        ], [
            'attachment.required' => __('recruitment-applicant.interviews.attachments.required'),
            'attachment.file' => __('recruitment-applicant.interviews.attachments.invalid'),
            'attachment.max' => __('recruitment-applicant.interviews.attachments.too_large'),
            'attachment.mimetypes' => __('recruitment-applicant.interviews.attachments.invalid'),
        ]);

        $originalName = basename($this->attachment->getClientOriginalName());
        $extension = strtolower((string) $this->attachment->getClientOriginalExtension());

        $interview
            ->addMedia($this->attachment->getRealPath())
            ->usingName(Str::limit(pathinfo($originalName, PATHINFO_FILENAME), 120, ''))
            ->usingFileName(Str::uuid().($extension !== '' ? '.'.$extension : ''))
            ->withCustomProperties([
                'original_name' => $originalName,
                'uploaded_by_user_id' => auth()->id(),
            ])
            ->toMediaCollection(RecruitmentInterview::ATTACHMENTS);

        $this->reset('attachment');
        $this->successToast(__('recruitment-applicant.interviews.attachments.uploaded'));
    }

    public function discardAttachment(int $mediaId): void
    {
        $interview = $this->resolveInterview();
        Gate::authorize('manage', $interview);

        $media = $interview->media()
            ->whereKey($mediaId)
            ->where('collection_name', RecruitmentInterview::ATTACHMENTS)
            ->firstOrFail();

        $media->delete();
        $this->successToast(__('recruitment-applicant.interviews.attachments.removed'));
    }

    public function render(RecruitmentInterviewSchedulingService $scheduling)
    {
        $interview = $this->resolveInterview()->load([
            'application.applicant',
            'application.campaign.vacancy.position',
            'participants' => fn ($participants) => $participants->orderByRaw('removed_at is not null')->orderBy('id'),
            'participants.user.profile',
            'requiredParticipants.owner.profile',
            'requiredParticipants.attendee.profile',
            'creator.profile',
            'cancelledBy.profile',
            'outcomeRecordedBy.profile',
            'reschedules' => fn ($history) => $history->latest('rescheduled_at')->latest('id'),
            'reschedules.rescheduledBy.profile',
            'media',
        ]);

        $canManage = Gate::allows('manage', $interview);
        $isDraft = $interview->isAwaitingScheduling();

        return view('livewire.recruitment.interviews.show', [
            'interview' => $interview,
            'canManage' => $canManage,
            'evaluationDue' => $this->evaluationDue($interview),
            'canSeeApplicant' => Gate::allows('viewApplicant', $interview),
            // Rendered only when allowed; never stored on the component.
            'meetingUrl' => Gate::allows('viewMeetingLink', $interview) ? $interview->meeting_url : null,
            // Held, cancelled or a no-show: nothing left to join, the link stays for the record.
            'canJoin' => $interview->isOpen(),
            'notices' => $canManage ? $interview->notices()->latest('id')->get() : collect(),
            'cancellationReasons' => $scheduling->cancellationReasons(),
            // A tie-break draft has no date: it has not started.
            'hasStarted' => $interview->scheduled_at !== null && ! $interview->scheduled_at->isFuture(),
            'isDraft' => $isDraft,
            // Scheduling a draft is scheduling for its application: the form asks both.
            'canScheduleDraft' => $isDraft && $canManage && $interview->application !== null
                && Gate::allows('schedule', [RecruitmentInterview::class, $interview->application]),
            'attachments' => $interview->getMedia(RecruitmentInterview::ATTACHMENTS),
        ]);
    }

    /** A5-M: the popup's close guard. Its dialog id; it is shown by $panelOpen. */
    protected function guardedDialogs(): array
    {
        return ['interviewActionModal'];
    }

    protected function guardedDialogIsOpen(string $dialog): bool
    {
        return $this->panelOpen;
    }

    /** What the user can change in the popup. */
    protected function guardedEntries(string $dialog): array
    {
        return ['cancelReason' => $this->cancelReason, 'cancelNote' => $this->cancelNote, 'notifyCandidate' => $this->notifyCandidate, 'outcomeNote' => $this->outcomeNote];
    }

    protected function closeGuardedDialog(string $dialog): void
    {
        $this->dismissPanel();
    }

    private function openPanel(string $panel): void
    {
        $interview = $this->resolveInterview();
        Gate::authorize('manage', $interview);
        // A tie-break draft can only be cancelled (or scheduled, on the form).
        abort_unless($interview->isOpen() || ($panel === 'cancel' && $interview->isAwaitingScheduling()), 403);

        $this->closePanel();
        $this->panel = $panel;
        $this->panelOpen = true;
        $this->expectedStatus = $interview->status;
        // A draft has no start; the service expects '' for it.
        $this->expectedStartsAt = $interview->scheduled_at?->toIso8601String() ?? '';
        $this->markClean('interviewActionModal');

        $this->dispatch('focus-element', id: 'interview-panel-title');
    }

    private function closePanel(): void
    {
        $this->reset('panel', 'panelOpen', 'expectedStatus', 'expectedStartsAt', 'cancelReason', 'cancelNote', 'notifyCandidate', 'outcomeNote');
        $this->resetErrorBag();
    }

    private function attempt(callable $action, string $message): void
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            return;
        }

        $this->closePanel();
        $this->successToast($message);

        // The buttons that opened and confirmed the panel are gone once the
        // interview is closed: the interview itself, with its new status, is next.
        $this->dispatch('focus-element', id: 'interview-title');
    }

    /**
     * The viewer may evaluate, evaluation is open, and they have not yet
     * submitted: the page points them to their form from the top.
     */
    private function evaluationDue(RecruitmentInterview $interview): bool
    {
        return Gate::allows('evaluate', $interview)
            && app(RecruitmentInterviewEvaluationService::class)->closedReason($interview) === null
            && ! $interview->evaluations()->where('reviewer_user_id', auth()->id())->exists();
    }

    /** Out of reach is a 404, not a 403: guessing ids reveals nothing. */
    private function resolveInterview(): RecruitmentInterview
    {
        $interview = RecruitmentInterview::query()->visibleTo(auth()->user())->findOrFail($this->interviewId);
        Gate::authorize('view', $interview);

        return $interview;
    }
}
