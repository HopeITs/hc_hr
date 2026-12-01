{{--
    $field, $label (lang key), $options [value => label], optional $live,
    $required (defaults on, like every field here).
--}}
@php
    $isLocked = in_array($field, $lockedFields ?? [], true);
    $isChangeRequested = ! $isLocked && in_array($field, $requestedFields ?? [], true);
    $hasError = $errors->has('data.'.$field);
    $model = 'data.'.$field;
@endphp
<div wire:key="field-{{ $field }}" @class([
    'min-w-0 rounded-control transition',
    'border-s-2 border-primary ps-3' => $isChangeRequested,
])>
    <x-forms.radio-group :legend="__('recruitment.'.$label)" :required="$required ?? true" :error="'data.'.$field">
        @foreach ($options as $value => $option)
            <x-forms.radio-input :id="$field.'-'.$value" :name="'data_'.$field" :value="$value"
                :wire:model.live="($live ?? false) ? $model : null"
                :wire:model="($live ?? false) ? null : $model"
                :checked="(string) ($data[$field] ?? '') === (string) $value"
                :disabled="$isLocked" :aria-invalid="$hasError ? 'true' : null">
                {{ $option }}
            </x-forms.radio-input>
        @endforeach
    </x-forms.radio-group>
    @include('livewire.recruitment.requests.partials.field-state', ['isChangeRequested' => $isChangeRequested, 'isLocked' => $isLocked])
</div>
