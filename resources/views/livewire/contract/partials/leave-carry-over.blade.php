{{--
    HR's answer after an interruption of more than 30 days (R10): bring the
    previous contract's unused annual leave across, or start from zero.
    Server-rendered (renewal dialog, hiring conversion); the contract composer
    has its own Alpine copy in composer/_assignment.

    @param array  $question  ['gapDays' => int, 'carryDays' => float]
    @param string $wireModel the Livewire property the answer is bound to
    @param string $name      the radio group's name
--}}
@php
    $formatDays = fn (float $days) => rtrim(rtrim(number_format($days, 2, '.', ''), '0'), '.');
    $carryLabel = __('contracts.leave-carry-over.carry', ['days' => $formatDays($question['carryDays'])]);
    $resetLabel = __('contracts.leave-carry-over.reset');
@endphp

<fieldset class="mt-4" role="radiogroup" aria-describedby="{{ $name }}_hint">
    <legend class="mb-1">
        <x-forms.input-label required>@lang('contracts.leave-carry-over.label')</x-forms.input-label>
    </legend>
    <p id="{{ $name }}_hint" class="mb-2 text-small text-ink-2">
        @lang('contracts.leave-carry-over.gap', ['gap' => $question['gapDays']])
    </p>

    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
        @foreach (['carry' => $carryLabel, 'reset' => $resetLabel] as $value => $label)
            <label class="cursor-pointer">
                <input type="radio" class="sr-only peer" name="{{ $name }}" value="{{ $value }}"
                    wire:model.live="{{ $wireModel }}" />
                <span
                    class="flex min-h-[2.625rem] items-center rounded-control border-2 border-line-soft bg-card
                           px-3 py-2 text-body text-ink shadow-e1 transition hover:border-ink-3
                           peer-checked:border-ink peer-checked:bg-surface
                           peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-focus">
                    <span class="font-semibold">{{ $label }}</span>
                </span>
            </label>
        @endforeach
    </div>

    <x-error-span>{{ $errors->first($wireModel) }}</x-error-span>
</fieldset>
