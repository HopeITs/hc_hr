<?php

namespace App\Livewire\Recruitment\Applicants;

use App\Models\RecruitmentApplication;
use App\Models\RecruitmentApplicationFlag;
use App\Services\RecruitmentApplicationFlagService;
use App\Services\RecruitmentEvaluationIndicators;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

class ApplicationFlags extends Component
{
    #[Locked]
    public int $applicationId;

    public string $type = RecruitmentApplicationFlag::TYPE_RED;

    public string $indicatorKey = '';

    public string $note = '';

    public bool $confirmFlag = false;

    public function reviewFlag(): void
    {
        Gate::authorize('tag', $this->resolveApplication());
        $this->confirmFlag = true;
    }

    public function mount(int $applicationId): void
    {
        $this->applicationId = $applicationId;
        $this->resolveApplication();
    }

    public function create(RecruitmentApplicationFlagService $flags): void
    {
        $this->confirmFlag = false;
        $application = $this->resolveApplication();
        Gate::authorize('tag', $application);

        try {
            $flags->create(auth()->user(), $application, $this->type, $this->indicatorKey, $this->note);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            return;
        }

        $this->reset('note');
        $this->dispatch('recruitment-flags-changed');
    }

    public function discardFlag(RecruitmentApplicationFlagService $flags, int $flagId): void
    {
        $application = $this->resolveApplication();
        Gate::authorize('tag', $application);

        $flag = $application->flags()->whereKey($flagId)->firstOrFail();
        $flags->discard(auth()->user(), $flag);
        $this->dispatch('recruitment-flags-changed');
    }

    public function render(RecruitmentEvaluationIndicators $indicators)
    {
        $application = $this->resolveApplication();

        return view('livewire.recruitment.applicants.application-flags', [
            'applicationStatus' => $application->status,
            'flags' => $application->flags()->with('creator.profile')->latest('id')->get(),
            'indicators' => Gate::allows('tag', $application) ? $indicators->forApplication($application) : collect(),
            'mayFlag' => Gate::allows('tag', $application),
        ]);
    }

    private function resolveApplication(): RecruitmentApplication
    {
        $application = RecruitmentApplication::query()->visibleTo(auth()->user())->findOrFail($this->applicationId);
        Gate::authorize('view', $application);

        return $application;
    }
}
