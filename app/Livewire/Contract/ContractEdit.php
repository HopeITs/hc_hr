<?php

namespace App\Livewire\Contract;

use App\Enums\ContractType as ContractTypeEnum;
use App\Livewire\Concerns\WithFeedback;
use App\Livewire\Contract\Concerns\DrivesContractComposer;
use App\Livewire\Contract\Concerns\ResolvesContractLocationOptions;
use App\Livewire\Forms\ContractForm;
use App\Livewire\Forms\LeaveBalanceForm;
use App\Models\Contract;
use App\Models\TerminationReason;
use App\Services\EmployeeActivation;
use App\Services\NewColleagueWelcome;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Component;

/**
 * Single-page contract composer, editing an existing contract.
 *
 * The same screen as ContractCreate — same sections, same Alpine component,
 * same one-request submit — opened on a contract that already exists and with
 * one extra section on the end: termination, which cannot apply to a contract
 * that has not been signed yet.
 *
 * Work days are deliberately *not* required here even though create demands
 * them: contracts imported from Excel before the field existed have null work
 * days, and editing an unrelated salary must not be blocked on filling them in.
 */
class ContractEdit extends Component
{
    use DrivesContractComposer, ResolvesContractLocationOptions {
        DrivesContractComposer::composerSections as private baseComposerSections;
        DrivesContractComposer::sectionOfField as private baseSectionOfField;
    }
    use WithFeedback;

    public ContractForm $form;

    public LeaveBalanceForm $balanceForm;

    public Contract $contract;

    public ?int $city_id = null;

    public ?int $program_id = null;

    public ?int $center_id = null;

    // ────────────────────────────────────────────────
    // Lifecycle
    // ────────────────────────────────────────────────

    public function mount(Contract $contract): void
    {
        Gate::authorize('update', $contract);

        $this->contract = $contract->loadMissing('position.center');

        $this->form->setDefaults();
        $this->form->setContract($contract);

        $this->initLocationContext($contract);
    }

    // ────────────────────────────────────────────────
    // Submission
    // ────────────────────────────────────────────────

    public function submit(array $payload): mixed
    {
        Gate::authorize('update', $this->contract);
        $this->guardAutoRenewPayload($payload);

        $this->applyComposerPayload($payload);

        // Once an amendment has changed the schedule or pay, they change only
        // through amendments: whatever the browser sent for them is replaced
        // by what is stored, or the amendment history would stop being true.
        if ($this->contract->hasAppliedAmendments()) {
            $this->form->keepAmendableTermsOf($this->contract->fresh('payTiers'));
        }

        try {
            $this->form->validateIdentity();
            $this->form->validateTerms();
            $this->form->validateLeaveCarryOver();
            $this->form->validatePay();
        } catch (ValidationException $exception) {
            // Reopen the offending section before Livewire renders the errors.
            $this->dispatch('composer-invalid', sections: $this->sectionsFor(array_keys($exception->errors())));

            throw $exception;
        }

        if (! $this->validateCityConsistency()) {
            $this->dispatch('composer-invalid', sections: $this->sectionsFor($this->getErrorBag()->keys()));

            return null;
        }

        // Read before the save: the form's type is the one being written.
        $wasDraft = (int) $this->contract->type === ContractTypeEnum::Draft;

        DB::transaction(function (): void {
            $this->form->update($this->contract);

            // All contract types receive annual leave balances.
            if ($this->contract->leaveBalances()->exists()) {
                $this->balanceForm->update($this->contract->id);
            } else {
                $this->balanceForm->store($this->contract->id);
            }
        });

        // A reservation filled in here is a first real contract, exactly as
        // the same upgrade through ContractCreate (B5, T13). Any other edit
        // leaves accounts alone (B5D-Q8: never for an edit).
        $activation = $wasDraft
            ? app(EmployeeActivation::class)->activateForContract($this->contract)
            : EmployeeActivation::RESULT_NONE;

        // The colleagues' welcome follows the same upgrade (T13d), as in
        // ContractCreate::notifyIfFirstContract: only a first contract.
        if ($wasDraft && (int) $this->contract->type !== ContractTypeEnum::Draft) {
            $this->notifyIfFirstContract();
        }

        $this->toast();

        if ($activation === EmployeeActivation::RESULT_ACCOUNT_CREATED) {
            $this->toast(__('employees.onboarding.account-created'), type: 'info');
        } elseif ($activation === EmployeeActivation::RESULT_EMAIL_TAKEN) {
            $this->toast(__('employees.onboarding.account-email-taken'), type: 'error');
        }

        return $this->redirectRoute('contracts.show', $this->contract->id, navigate: true);
    }

    // ────────────────────────────────────────────────
    // Rendering
    // ────────────────────────────────────────────────

    public function render(): View
    {
        $locale = app()->getLocale();
        $nameColumn = "name_{$locale}";

        $cities = $this->getCities($nameColumn);
        $termsLocked = $this->contract->hasAppliedAmendments();

        return view('livewire.contract.contract-edit', [
            'cities' => $cities,
            'lockedCity' => $cities->count() === 1 ? $cities->first() : null,
            'types' => $this->contractTypeCards($nameColumn),
            'terminationReasons' => TerminationReason::query()
                ->select('id', "title_{$locale}")
                ->orderBy("title_{$locale}")
                ->get(),
            'seed' => $this->composerSeed(),
            'errorSections' => $this->errorSections(),
            'canManageAutoRenew' => auth()->user()->can('manageAutoRenew', $this->contract),
            'termsLocked' => $termsLocked,
            'frozenSections' => $termsLocked ? ['schedule', 'pay'] : [],
            'canAmend' => auth()->user()->can('amend', $this->contract),
        ]);
    }

    protected function locationOptionsPermission(): string
    {
        return 'contracts.update';
    }

    protected function locationOptionsEmployeeId(): ?int
    {
        Gate::authorize('update', $this->contract);

        return $this->contract->employee_id;
    }

    protected function composerContractKey(): ?int
    {
        return $this->contract->id;
    }

    /** Editing adds the one section a contract that does not exist cannot have. */
    protected function composerSections(): array
    {
        return [...$this->baseComposerSections(), 'termination'];
    }

    /**
     * The termination trio is editable here, and recording one dated today or
     * earlier deactivates the contract; a future date keeps it running until
     * that night (Contract::terminationEndsNow, the rule saveTerms() applies).
     * Clearing the date again does not reactivate, and does not switch
     * auto-renew back on either: both are decisions for the contract list,
     * not side effects of tidying up a field.
     */
    protected function applyComposerTermination(array $payload): void
    {
        if (auth()->user()->can('manageAutoRenew', $this->contract)) {
            $this->form->auto_renew = (bool) ($payload['autoRenew'] ?? false);
        }

        $this->form->terminated_at = $this->dateOrNull($payload['terminatedAt'] ?? null);
        $this->form->leave_notice_at = array_key_exists('leaveNoticeAt', $payload)
            ? $this->textOrNull($payload['leaveNoticeAt'])
            : $this->contract->leave_notice_at?->toDateString();
        $this->form->termination_reason_id = $this->selectionId($payload, 'terminationReasonId');
        $this->form->reason_of_termination = $this->textOrNull($payload['reasonOfTermination'] ?? null);

        $isTerminated = filled($this->form->terminated_at) || filled($this->form->termination_reason_id);

        // Dated today or earlier (or a reason only): the contract ends now. A
        // future date keeps it running until deactivate:contract that night (R2-3).
        $this->form->is_active = Contract::terminationEndsNow($this->form->terminated_at, $this->form->termination_reason_id)
            ? false
            : (bool) $this->contract->is_active;

        // A terminated or trial contract never rolls over.
        // ContractObserver::saving() enforces this on every write; mirroring
        // it here keeps the form state honest for whatever is rendered after
        // the save.
        if ($isTerminated || Contract::isTrialType($this->form->contract_type_id)) {
            $this->form->auto_renew = false;
        }
    }

    /** The termination fields belong to the section that owns them. */
    protected function sectionOfField(): array
    {
        return array_merge($this->baseSectionOfField(), [
            'terminated_at' => 'termination',
            'leave_notice_at' => 'termination',
            'termination_reason_id' => 'termination',
            'reason_of_termination' => 'termination',
            'auto_renew' => 'termination',
        ]);
    }

    /**
     * An edit keeps the term it already runs from.
     *
     * Without this, switching contract type on a contract that started in March
     * would advertise — and on submit apply — a term beginning next month.
     */
    protected function contractTermAnchor(): ?string
    {
        return $this->form->start_date;
    }

    private function notifyIfFirstContract(): void
    {
        // To the department on the first day (NewColleagueWelcome), once.
        app(NewColleagueWelcome::class)->forContract($this->contract);
    }

    private function guardAutoRenewPayload(array $payload): void
    {
        if (! array_key_exists('autoRenew', $payload)) {
            return;
        }

        abort_unless(auth()->user()->can('manageAutoRenew', $this->contract), 403);
    }
}
