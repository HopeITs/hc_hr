<div class="mt-4 rounded-control border border-neutral-200 bg-card p-4">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h4 class="text-sm font-semibold">{{ __('recruitment-applicant.flags.title') }}</h4>
            <p class="mt-1 text-small text-secondary-medium">{{ __('recruitment-applicant.flags.hint') }}</p>
        </div>
    </div>

    @if ($flags->isNotEmpty())
        <ul class="mt-3 space-y-2">
            @foreach ($flags as $flag)
                <li wire:key="application-flag-{{ $flag->id }}" class="flex flex-wrap items-start justify-between gap-3 rounded-control border border-neutral-200 p-3 text-sm">
                    <div class="min-w-0">
                        <x-status :tone="$flag->type === 'red' ? 'attn' : 'done'" :label="$flag->typeLabel()" />
                        @if ($snapshot = $flag->indicator_snapshot)
                            <span class="ms-2 font-semibold">{{ $snapshot[app()->getLocale() === 'ar' ? 'label_ar' : 'label_en'] }}</span>
                        @else
                            <span class="ms-2 font-semibold">{{ $flag->categoryLabel() }}: {{ $flag->reasonLabel() }}</span>
                        @endif
                        @if ($flag->note)
                            <p class="mt-1 whitespace-pre-line text-secondary-medium">{{ $flag->note }}</p>
                        @endif
                        <p class="mt-1 text-small text-secondary-medium">{{ $flag->creator?->profile?->name ?? $flag->creator?->name ?? '—' }} · {{ $flag->created_at?->format('Y-m-d') }}</p>
                    </div>
                    @if ($mayFlag)
                        <button type="button" wire:click="discardFlag({{ $flag->id }})" wire:confirm="{{ __('recruitment-applicant.flags.discard_confirm') }}" class="cursor-pointer text-small font-semibold text-primary hover:underline">{{ __('recruitment-applicant.flags.discard') }}</button>
                    @endif
                </li>
            @endforeach
        </ul>
    @else
        <p class="mt-3 text-sm text-secondary-medium">{{ __('recruitment-applicant.flags.none') }}</p>
    @endif

    @if ($mayFlag)
        <form wire:submit="reviewFlag" class="mt-4 grid gap-3 border-t border-neutral-200 pt-4 md:grid-cols-2">
            <div>
                <x-forms.input-label for="flagType" required>{{ __('recruitment-applicant.flags.type') }}</x-forms.input-label>
                <select id="flagType" wire:model.live="type" class="mt-1 hc-field text-sm">
                    @foreach (\App\Models\RecruitmentApplicationFlag::types() as $option)
                        <option value="{{ $option }}">{{ __('recruitment-applicant.flags.types.'.$option) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <x-forms.input-label for="flagIndicator" required>{{ __('recruitment-evaluation-indicators.title') }}</x-forms.input-label>
                <select id="flagIndicator" wire:model="indicatorKey" class="mt-1 hc-field text-sm">
                    <option value="">{{ __('recruitment-evaluation-indicators.select') }}</option>
                    @foreach ($indicators as $indicator)
                        <option value="{{ $indicator->key }}">{{ $indicator->label() }}</option>
                    @endforeach
                </select>
                <x-forms.input-error field="flagIndicator" input-id="flagIndicator" />
            </div>
            <div>
                <x-forms.input-label for="flagNote" required>{{ __('recruitment-automatic-selection.assessment_source_label') }}</x-forms.input-label>
                <textarea id="flagNote" wire:model="note" required maxlength="1000" rows="2" class="mt-1 hc-field text-sm"></textarea>
                <x-forms.input-error field="flagNote" input-id="flagNote" />
            </div>
            <div class="md:col-span-2">
                <x-button type="submit" wire:loading.attr="disabled" wire:target="reviewFlag,create" class="!w-auto">{{ __('recruitment-applicant.flags.add') }}</x-button>
            </div>
        </form>
        <x-modal.dialog id="confirm-assessment-flag-{{ $applicationId }}"
            :title="__('recruitment-automatic-selection.assessment_confirm_title')" wire:model.live="confirmFlag">
            <p>{{ __('recruitment-automatic-selection.assessment_confirm_status', [
                'status' => __('recruitment-applicant.statuses.'.$applicationStatus),
            ]) }}</p>
            <p class="mt-2">{{ __('recruitment-automatic-selection.assessment_confirm_impact') }}</p>
            <div class="mt-4 flex justify-end">
                <x-button type="button" wire:click="create" wire:loading.attr="disabled" wire:target="create">
                    {{ __('recruitment-automatic-selection.assessment_confirm_save') }}
                </x-button>
            </div>
        </x-modal.dialog>
    @endif
</div>
