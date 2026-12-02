<?php

namespace App\Livewire\Recruitment\Applicants;

use App\Livewire\Concerns\GuardsModalClose;
use App\Livewire\Concerns\WithFeedback;
use App\Models\HiringCampaign;
use App\Services\RecruitmentManualApplicantService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * M5: "Add candidate" on the applicants list of a campaign with no
 * application stage (the Center Keeper). HR types what the candidate told
 * them; the service matches the person, refuses a second entry in the same
 * campaign, quarantines the CV and puts them straight on the shortlist.
 *
 * The campaign is re-read through the visibility boundary and the policy on
 * every action; the button alone guards nothing.
 */
class AddCandidate extends Component
{
    use GuardsModalClose, WithFeedback, WithFileUploads;

    #[Locked]
    public int $campaignId;

    public bool $formOpen = false;

    public string $fullName = '';

    public string $phone = '';

    public string $email = '';

    public string $note = '';

    /** @var TemporaryUploadedFile|null */
    public $cv = null;

    public function mount(int $campaignId): void
    {
        $this->campaignId = $campaignId;
        $this->campaign();
    }

    public function open(): void
    {
        $this->campaign();

        $this->closeForm();
        $this->formOpen = true;
        $this->markClean('formOpen');
    }

    public function save(RecruitmentManualApplicantService $candidates): void
    {
        $campaign = $this->campaign();

        $this->validate([
            'cv' => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:'.intdiv((int) config('recruitment-uploads.max_bytes'), 1024)],
        ], attributes: ['cv' => __('recruitment-applicant.add_candidate.cv')]);

        try {
            $candidates->add(auth()->user(), $campaign, [
                'full_name' => $this->fullName,
                'phone' => $this->phone,
                'email' => $this->email,
            ], $this->cv, $this->note);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            return;
        }

        $this->closeForm();
        $this->toast(__('recruitment-applicant.add_candidate.added'));
        // The list and the stage counts read it again.
        $this->dispatch('recruitment-decisions-changed');
    }

    public function render()
    {
        return view('livewire.recruitment.applicants.add-candidate', [
            'campaign' => $this->campaign(),
        ]);
    }

    protected function guardedDialogs(): array
    {
        return ['formOpen'];
    }

    protected function guardedEntries(string $dialog): array
    {
        return ['fullName' => $this->fullName, 'phone' => $this->phone, 'email' => $this->email, 'note' => $this->note, 'cv' => $this->cv];
    }

    protected function closeGuardedDialog(string $dialog): void
    {
        $this->closeForm();
    }

    private function closeForm(): void
    {
        $this->reset('formOpen', 'fullName', 'phone', 'email', 'note', 'cv');
        $this->resetErrorBag();
    }

    private function campaign(): HiringCampaign
    {
        $campaign = HiringCampaign::query()
            ->visibleTo(auth()->user())
            ->with('vacancy.position')
            ->findOrFail($this->campaignId);

        Gate::authorize('addCandidate', $campaign);
        abort_unless($campaign->isNoApplication(), 404);

        return $campaign;
    }
}
