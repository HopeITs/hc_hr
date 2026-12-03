@if ($mayRerunSelection)
    <section class="flex flex-wrap items-center justify-between gap-3 rounded-surface border border-secondary-soft bg-card p-5">
        <p class="text-body text-secondary-dark">{{ __('recruitment-automatic-selection.rerun_hint') }}</p>
        <button type="button" class="hc-btn hc-btn--primary"
            wire:loading.attr="disabled" wire:target="rerunAutomaticSelection"
            x-on:click="$dispatch('open-recruitment-confirmation', {
                scope: 'campaign-actions',
                action: 'rerunAutomaticSelection',
                title: @js(__('recruitment-automatic-selection.rerun_action')),
                message: @js(__('recruitment-automatic-selection.rerun_confirm')),
                confirmLabel: @js(__('recruitment-automatic-selection.rerun_action')),
            })">
            {{ __('recruitment-automatic-selection.rerun_action') }}
        </button>
    </section>
@endif

    <x-modal.dialog id="selection-rerun-result" :title="__('recruitment-automatic-selection.rerun_result_title')"
        wire:model.live="showRerunResult">
        @if ($rerunOutcome !== null)
            <p>{{ __('recruitment-automatic-selection.'.$rerunOutcome) }}</p>
        @endif
        @if ($rerunSelectedUrl !== null)
            <div class="mt-4 flex justify-end">
                <a href="{{ $rerunSelectedUrl }}" wire:navigate class="hc-btn hc-btn--primary">
                    {{ __('recruitment-automatic-selection.open_selected_candidate') }}
                </a>
            </div>
        @endif
    </x-modal.dialog>
