{{--
    Section 5 — editing only. A contract cannot already have ended early at the
    moment it is written, so the create screen does not render this at all.

    Optional throughout: the section never blocks the ones before it and never
    holds up the save when its optional fields are empty.
--}}
<x-contract.section
    name="termination"
    index="4"
    :title="__('general.composer.termination')"
    summary="terminationSummary"
>
    {{-- Said once, plainly, because recording a date here deactivates the
         contract — and that consequence should not be discovered after saving. --}}
    <p class="mt-4 flex gap-2 rounded-control border border-line-soft border-s-4 border-s-ink
              bg-soft px-3 py-2 text-small leading-relaxed text-ink">
        <svg class="mt-0.5 size-4 shrink-0 text-ink" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
            <path d="M10 1.5a8.5 8.5 0 100 17 8.5 8.5 0 000-17zM9 5.5h2v6H9v-6zm0 7.5h2v2H9v-2z"/>
        </svg>
        <span>@lang('general.composer.termination-hint')</span>
    </p>

    <div class="mt-4 grid gap-x-6 gap-y-4 md:grid-cols-2">
        @if($canManageAutoRenew)
            @include('livewire.contract.composer._auto-renew')
        @endif

        <div>
            <x-forms.input-label for="composer_terminated_at">@lang('general.terminated-at')</x-forms.input-label>
            {{-- Mirrors validateTerms(): a contract cannot end before it began. --}}
            <x-forms.date-input
                id="composer_terminated_at"
                x-model="terminatedAt"
                x-bind:min="startDate"
            />
            <x-error-span>{{ $errors->first('form.terminated_at') }}</x-error-span>
        </div>

        <div>
            <x-forms.input-label for="composer_leave_notice_at">@lang('contracts.attributes.leave_notice_at')</x-forms.input-label>
            <x-forms.date-input
                id="composer_leave_notice_at"
                x-model="leaveNoticeAt"
                x-bind:min="startDate"
                x-bind:max="terminatedAt || endDate"
                aria-describedby="composer_leave_notice_hint"
            />
            <p id="composer_leave_notice_hint" class="mt-1 text-small text-ink">@lang('contracts.leave-notice-hint')</p>
            <x-error-span>{{ $errors->first('form.leave_notice_at') }}</x-error-span>
        </div>

        <div>
            <x-forms.input-label for="composer_termination_reason">
                @lang('general.reason-of-termination')
            </x-forms.input-label>
            <x-forms.combobox
                id="composer_termination_reason"
                clearable
                options="terminationReasons"
                model="terminationReasonId"
            />
            <x-error-span>{{ $errors->first('form.termination_reason_id') }}</x-error-span>
        </div>

        <div class="md:col-span-2">
            <x-forms.input-label for="composer_reason_of_termination">
                @lang('general.reason-of-termination') — @lang('general.note')
            </x-forms.input-label>
            <x-forms.textarea
                id="composer_reason_of_termination"
                rows="3"
                x-model="reasonOfTermination"
                placeholder="{{ __('general.optional') }}"
            />
            <x-error-span>{{ $errors->first('form.reason_of_termination') }}</x-error-span>
        </div>
    </div>

    {{-- Only offered once there is something to undo. --}}
    <div x-cloak x-show="isTerminated || reasonOfTermination || leaveNoticeAt" class="mt-4">
        <x-button variant="outline" size="sm" :loading="false" x-on:click="clearTermination()">
            <svg class="size-3.5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path d="M6 6l8 8M14 6l-8 8" stroke-linecap="round"/>
            </svg>
            @lang('general.composer.clear-termination')
        </x-button>
    </div>
</x-contract.section>
