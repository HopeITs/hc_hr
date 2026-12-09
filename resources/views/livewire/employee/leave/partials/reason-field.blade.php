{{--
    The reason of a leave request, in both dialogs (My Leaves and All Leaves).
    Annual and unpaid leave: a reason from the fixed list (App\Enums\LeaveReason),
    with details required for "other" and for a leave starting soon. Every other
    type is its own reason, so a short note is written as before.
--}}
@php
    $presets = $form->usesPresetReasons();
    $detailsRequired = $presets && $form->reasonDetailsRequired();
    $detailsHint = ! $presets ? null : match (true) {
        $form->reason_category === \App\Enums\LeaveReason::Other->value => __('leaves.reasons.details-hint-other'),
        $detailsRequired => __('leaves.reasons.details-hint-soon'),
        default => __('leaves.reasons.details-hint-optional'),
    };
@endphp

@if($presets)
    <fieldset class="md:col-span-2" wire:key="leave-reason-presets">
        <legend class="mb-1.5 text-body font-bold text-ink">
            {{ __('leaves.reasons.legend') }}
            <span class="text-primary ltr:ml-1 rtl:mr-1" aria-hidden="true">*</span>
            <span class="sr-only">({{ __('general.a11y.required-field') }})</span>
        </legend>
        {{-- Columns follow the dialog's own width, not the screen's: two on a phone, then as many
             10rem chips as fit (the longest label, with its check mark, needs about that). --}}
        <div class="grid grid-cols-2 gap-2 sm:grid-cols-[repeat(auto-fill,minmax(10rem,1fr))]">
            @foreach(\App\Enums\LeaveReason::options() as $value => $label)
                @php $selected = (string) $form->reason_category === $value; @endphp
                <label class="relative block cursor-pointer" wire:key="leave-reason-{{ $value }}">
                    <input type="radio" class="peer sr-only" name="form.reason_category" id="leave-reason-{{ $value }}"
                           value="{{ $value }}" wire:model.live="form.reason_category" @checked($selected)>
                    <span class="hc-choice flex h-full min-h-11 items-center justify-between gap-1.5 px-2.5 py-2">
                        <span class="text-small font-medium leading-snug text-ink">{{ $label }}</span>
                        @if($selected)
                            <x-ic name="check-circle" class="size-4 shrink-0 text-ink" />
                        @endif
                    </span>
                </label>
            @endforeach
        </div>
        <x-error-span>{{ $errors->first('form.reason_category') }}</x-error-span>
    </fieldset>

    <div class="md:col-span-2" wire:key="leave-reason-details-{{ $detailsRequired ? 'required' : 'optional' }}">
        <x-forms.input-label for="reason" :required="$detailsRequired">
            {{ $detailsRequired ? __('leaves.reasons.details') : __('leaves.reasons.details-optional') }}
        </x-forms.input-label>
        <x-forms.input id="reason" wire:model="form.reason" :required="$detailsRequired" aria-describedby="reason-hint"/>
        <p id="reason-hint" class="mt-1 text-small text-ink-2">{{ $detailsHint }}</p>
        <x-error-span>{{ $errors->first('form.reason') }}</x-error-span>
    </div>
@else
    <div class="md:col-span-2" wire:key="leave-reason-free">
        <x-forms.input-label for="reason" required>{{ __('general.reason') }}</x-forms.input-label>
        <x-forms.input id="reason" wire:model="form.reason" required examples="examples.leave_reason"
            :hint="__('examples.hints.leave_reason')" :hint-always="false"/>
        <x-error-span>{{ $errors->first('form.reason') }}</x-error-span>
    </div>
@endif
