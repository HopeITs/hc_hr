<?php

namespace App\Livewire\Recruitment\Applicants;

use App\Models\RecruitmentAiScreening;
use App\Models\RecruitmentApplication;
use App\Services\RecruitmentApplicationStatusService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Accepts the AI screening's suggestions for the applications selected in the
 * table: the suggested shortlist is shortlisted, the suggested rejections are
 * rejected, and "needs a look" stays for a person.
 *
 * Nothing is decided by the AI: this panel is the human step. It shows what
 * would change before anything is written, and each decision is recorded
 * under the user who pressed the button. The ids come from the browser and
 * are re-scoped by the service; the permission is asked in every method.
 */
class BulkAiSuggestions extends Component
{
    /** @var array<int, int> from the browser; re-scoped before any write */
    public array $applicationIds = [];

    public bool $open = false;

    /** Off by default: an email on an AI-suggested rejection is a deliberate choice. */
    public bool $notify = false;

    /** @var array<string, int>|null */
    public ?array $result = null;

    #[On('recruitment-bulk-ai-suggestions')]
    public function open(array $applicationIds = []): void
    {
        Gate::authorize('bulkReject', RecruitmentApplication::class);

        $this->resetErrorBag();
        $this->result = null;
        $this->applicationIds = collect($applicationIds)
            ->filter(fn ($id): bool => is_scalar($id) && filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $this->notify = false;
        $this->open = true;

        $this->dispatch('focus-element', id: 'bulk-ai-title');
    }

    public function apply(RecruitmentApplicationStatusService $statuses): void
    {
        Gate::authorize('bulkReject', RecruitmentApplication::class);
        $this->resetErrorBag();

        try {
            $this->result = $statuses->applyAiSuggestions(auth()->user(), $this->applicationIds, $this->notify);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            return;
        }

        $this->reset('applicationIds', 'open', 'notify');
        $this->dispatch('recruitment-decisions-changed');
        $this->dispatch('focus-element', id: 'bulk-ai-result');
    }

    public function cancel(): void
    {
        $this->reset('applicationIds', 'open', 'notify', 'result');
        $this->resetErrorBag();
        $this->dispatch('focus-element', id: 'applicants-title');
    }

    public function render(RecruitmentApplicationStatusService $statuses)
    {
        return view('livewire.recruitment.applicants.bulk-ai-suggestions', [
            'limit' => $statuses->bulkLimit(),
            'preview' => $this->open ? $this->preview() : [],
        ]);
    }

    /**
     * What accepting would do, counted through the same scope and the same
     * screening states the service uses.
     *
     * @return array{shortlist: int, reject: int, review: int, none: int}
     */
    private function preview(): array
    {
        $preview = ['shortlist' => 0, 'reject' => 0, 'review' => 0, 'none' => 0];

        if ($this->applicationIds === [] || ! Gate::allows('bulkReject', RecruitmentApplication::class)) {
            return $preview;
        }

        RecruitmentApplication::query()
            ->visibleTo(auth()->user())
            ->whereKey($this->applicationIds)
            ->whereIn('status', RecruitmentApplicationStatusService::AI_SUGGESTION_APPLICABLE)
            ->with('aiScreening:id,application_id,status,suggestion')
            ->get(['id'])
            ->each(function (RecruitmentApplication $application) use (&$preview): void {
                $screening = $application->aiScreening;
                $suggestion = $screening?->isCompleted() ? $screening->suggestion : null;

                $preview[in_array($suggestion, RecruitmentAiScreening::SUGGESTIONS, true) ? $suggestion : 'none']++;
            });

        return $preview;
    }
}
