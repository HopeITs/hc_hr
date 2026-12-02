{{-- M4: the vacancy's keywords. Every CV of the campaign is scored against
     them, so the list is short on purpose (recruitment.cv.max_keywords).
     Enter or a comma adds one; the server trims, de-duplicates and enforces
     the limits again. At least one is required: the automatic shortlist
     ranks by them. --}}
@php
    $field = 'skills';
    $max = (int) config('recruitment.cv.max_keywords', 10);
    $maxLength = (int) config('recruitment.cv.keyword_max_length', 60);
    $isLocked = in_array($field, $lockedFields ?? [], true);
    $isChangeRequested = ! $isLocked && in_array($field, $requestedFields ?? [], true);
    $itemError = collect($errors->getMessages())
        ->filter(fn ($messages, $key) => str_starts_with($key, 'data.skills.'))
        ->flatten()
        ->first();
    $hasError = $errors->has('data.skills') || $itemError !== null;
@endphp
<div wire:key="field-{{ $field }}"
    {{-- Read and written through $wire rather than $entangle: a form whose
         data has no `skills` key yet (a new request, a draft saved before
         keywords existed) cannot be entangled with. --}}
    x-data="{
        draft: '',
        max: {{ $max }},
        maxLength: {{ $maxLength }},
        get list() { const value = this.$wire.data?.skills; return Array.isArray(value) ? value : []; },
        save(next) { this.$wire.$set('data.skills', next.length ? next : null, false); },
        add() {
            const parts = this.draft.split(/[,،\n]/).map(p => p.trim().replace(/\s+/g, ' ')).filter(Boolean);
            const next = [...this.list];
            for (const part of parts) {
                if (next.length >= this.max) break;
                if (! next.some(k => k.toLowerCase() === part.toLowerCase())) next.push(part.slice(0, this.maxLength));
            }
            if (next.length !== this.list.length) this.save(next);
            this.draft = '';
        },
        remove(i) { const next = [...this.list]; next.splice(i, 1); this.save(next); },
    }"
    @class([
        'min-w-0 rounded-control transition',
        'border-s-2 border-primary ps-3' => $isChangeRequested,
    ])>
    <div class="mb-1 flex flex-wrap items-center gap-2">
        <x-forms.input-label for="skills" :required="true">{{ __('recruitment.skills') }}</x-forms.input-label>
        @include('livewire.recruitment.requests.partials.field-state', ['isChangeRequested' => $isChangeRequested, 'isLocked' => false])
        <span class="ms-auto text-caption text-ink-3 num" aria-live="polite"
            x-text="@js(__('recruitment.form_ui.skills_count', ['count' => '__C__', 'max' => $max])).replace('__C__', list.length)"></span>
    </div>

    <ul class="mb-2 flex flex-wrap gap-2" x-show="list.length" aria-label="{{ __('recruitment.skills') }}">
        <template x-for="(keyword, i) in list" :key="keyword">
            <li class="inline-flex items-center gap-1 rounded-full bg-surface px-3 py-1 text-small text-ink">
                <span dir="auto" x-text="keyword"></span>
                @unless ($isLocked)
                    <button type="button" @click="remove(i)"
                        class="-me-1 inline-flex size-6 items-center justify-center rounded-full text-ink-2 hover:bg-hover hover:text-ink"
                        :aria-label="@js(__('recruitment.form_ui.skills_remove', ['keyword' => '__K__'])).replace('__K__', keyword)">
                        <span aria-hidden="true">×</span>
                    </button>
                @endunless
            </li>
        </template>
    </ul>

    @unless ($isLocked)
        <div class="flex gap-2" x-show="list.length < max">
            <x-forms.input id="skills" type="text" dir="auto" class="flex-1"
                x-model="draft"
                :maxlength="$maxLength"
                @keydown.enter.prevent="add()"
                @keydown.comma.prevent="add()"
                @blur="add()"
                :placeholder="__('recruitment.form_ui.skills_placeholder')"
                :aria-describedby="'skills-hint'.($hasError ? ' skills-error' : '')"
                aria-invalid="{{ $hasError ? 'true' : 'false' }}" />
            <x-button variant="outline" size="md" type="button" @click="add()">{{ __('recruitment.form_ui.skills_add') }}</x-button>
        </div>
    @endunless

    <p id="skills-hint" class="mt-1 text-small text-ink-2">{{ __('recruitment.form_ui.skills_help', ['max' => $max, 'length' => $maxLength]) }}</p>
    @include('livewire.recruitment.requests.partials.field-state', ['isChangeRequested' => false, 'isLocked' => $isLocked])
    @if ($errors->has('data.skills'))
        <x-forms.input-error field="data.skills" input-id="skills" />
    @elseif ($itemError !== null)
        <p id="skills-error" class="hc-err mt-1" role="alert" data-inline-error data-error-for="data.skills"><span class="sr-only">{{ __('general.a11y.error-prefix') }}</span> {{ $itemError }}</p>
    @endif
</div>
