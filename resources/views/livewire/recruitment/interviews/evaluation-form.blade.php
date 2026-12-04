<div>
    @if ($canEvaluate)
        {{--
            Reviewers often write this on a phone straight after the interview.
            `dirty` guards what they typed: leaving the page or reloading the
            saved version asks first. Nothing is kept in browser storage, since
            an evaluation must not outlive the session on a shared device.
        --}}
        <section id="my-evaluation" class="scroll-mt-24 rounded-surface border border-secondary-soft bg-card p-6 shadow-e1"
                 x-data="{ dirty: false }"
                 x-on:recruitment-evaluations-changed.window="dirty = false"
                 x-on:recruitment-evaluation-reloaded.window="dirty = false"
                 x-on:beforeunload.window="if (dirty) { $event.preventDefault(); $event.returnValue = ''; }"
                 x-on:livewire:navigate.document="if (dirty && ! $event.detail?.history && ! confirm(@js(__('recruitment-applicant.evaluations.unsaved_leave')))) $event.preventDefault()">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 id="my-evaluation-title" tabindex="-1" class="scroll-mt-24 text-h4 font-semibold">{{ __('recruitment-applicant.evaluations.my_title') }}</h2>
                    <p class="mt-1 text-sm text-secondary-medium">{{ __('recruitment-applicant.evaluations.my_hint') }}</p>
                </div>
                @if ($own?->isWithdrawn())
                    <x-recruitment.pill class="text-secondary-medium">{{ __('recruitment-applicant.evaluations.withdrawn') }}</x-recruitment.pill>
                @endif
            </div>

            {{-- Announced after a save, and a lasting answer to "did it go through?" --}}
            <p role="status" class="mt-3 text-sm text-secondary-dark empty:hidden">@if ($own && ! $own->isWithdrawn() && $closedReason === null){{ __('recruitment-applicant.evaluations.saved_on', ['date' => $own->updated_at?->copy()->setTimezone($timezone)->format('Y-m-d H:i')]) }}@endif</p>

            @error('evaluation')
                <div role="alert" class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-control border border-primary bg-card p-3 text-sm text-primary">
                    <span>{{ $message }}</span>
                    <button type="button" wire:click="reload" wire:confirm="{{ __('recruitment-applicant.evaluations.reload_confirm') }}"
                        class="min-h-11 cursor-pointer font-semibold underline underline-offset-4 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ink sm:min-h-0">{{ __('recruitment-applicant.evaluations.reload') }}</button>
                </div>
            @enderror

            @if ($own?->isWithdrawn())
                <p class="mt-4 text-sm text-secondary-medium">{{ __('recruitment-applicant.evaluations.errors.withdrawn') }}</p>
            @elseif ($closedReason !== null)
                <p class="mt-4 rounded-control bg-secondary-soft/30 p-3 text-sm text-secondary-medium">{{ __('recruitment-applicant.evaluations.errors.'.$closedReason) }}</p>
                @if ($own)
                    @include('livewire.recruitment.interviews.partials.evaluation-content', ['evaluation' => $own])
                @endif
            @elseif ($own && $own->indicator_answers === null)
                <p class="mt-4 text-sm text-ink-2">{{ __('recruitment-evaluation-indicators.legacy') }}</p>
                @include('livewire.recruitment.interviews.partials.evaluation-content', ['evaluation' => $own])
            @else
                <form wire:submit="{{ $expectedVersion === null ? 'save' : 'reviewRevision' }}" class="mt-4 space-y-4" x-on:input="dirty = true" x-on:change="dirty = true">
                    <x-forms.input-error field="indicatorAnswers" />
                    @foreach ($indicators as $indicator)
                        @php $field = 'indicatorAnswers.'.$indicator->key; @endphp
                        <fieldset wire:key="indicator-{{ $indicator->key }}" class="rounded-control border border-line-soft p-3">
                            <legend class="px-1 font-medium">{{ $indicator->label() }}</legend>
                            <div class="flex flex-wrap gap-3">
                                @foreach (['green', 'red', 'not_observed'] as $mark)
                                    <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-control border-2 border-line-soft bg-card px-3 py-1.5 transition hover:border-line has-[:checked]:border-ink has-[:checked]:bg-selection has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-focus">
                                        <input type="radio" name="{{ $field }}.mark" wire:model="{{ $field }}.mark" value="{{ $mark }}" class="peer sr-only forced-colors:not-sr-only">
                                        <span aria-hidden="true" class="size-4 shrink-0 rounded-full border border-ink-3 peer-checked:bg-[radial-gradient(circle,#fff_0_2px,#252629_2.5px)] forced-colors:hidden"></span>
                                        <x-status :tone="match ($mark) { 'green' => 'done', 'red' => 'attn', default => 'wait' }"
                                            :label="__('recruitment-evaluation-indicators.'.$mark)" />
                                    </label>
                                @endforeach
                            </div>
                            <x-forms.input-error :field="$field.'.mark'" />
                            <x-forms.input-label :for="$field.'.note'" :value="__('recruitment-evaluation-indicators.note')" />
                            <x-forms.textarea :id="$field.'.note'" wire:model="{{ $field }}.note" rows="2" maxlength="{{ $maxLength }}" />
                            <x-forms.input-error :field="$field.'.note'" :input-id="$field.'.note'" />
                        </fieldset>
                    @endforeach

                    @php $field = 'notes'; @endphp
                        {{-- The count appears only near the limit, where it helps. Not a live region: it would speak every keystroke. maxlength stops the overrun. --}}
                        <div wire:key="evaluation-field-{{ $field }}" x-data="{ length: {{ mb_strlen($this->{$field}) }} }" x-on:input="length = $event.target.value.length"
                             x-on:recruitment-evaluation-reloaded.window="$nextTick(() => length = $el.querySelector('textarea').value.length)">
                            <x-forms.input-label :for="'evaluation-'.$field" :value="__('recruitment-applicant.evaluations.'.$field)" />
                            <x-forms.textarea :id="'evaluation-'.$field" wire:model="{{ $field }}" rows="3" maxlength="{{ $maxLength }}" />
                            <p x-cloak x-show="length > {{ (int) floor($maxLength * 0.8) }}" class="mt-1 text-small text-secondary-medium"
                               x-text="@js(__('recruitment-applicant.evaluations.length', ['count' => '__count__', 'max' => $maxLength])).replace('__count__', length)"></p>
                            <x-forms.input-error :field="$field" :input-id="'evaluation-'.$field" />
                        </div>
                    <div class="flex justify-end">
                        <x-button type="submit" wire:target="save">
                            {{ $own ? __('recruitment-applicant.evaluations.update') : __('recruitment-applicant.evaluations.submit') }}
                        </x-button>
                    </div>
                </form>
                <x-modal.dialog id="confirm-evaluation-revision-{{ $interviewId }}"
                    :title="__('recruitment-automatic-selection.assessment_confirm_title')" wire:model.live="confirmRevision">
                    @if ($applicationStatus !== null)
                        <p>{{ __('recruitment-automatic-selection.assessment_confirm_status', [
                            'status' => __('recruitment-applicant.statuses.'.$applicationStatus),
                        ]) }}</p>
                    @endif
                    <p class="mt-2">{{ __('recruitment-automatic-selection.assessment_revision_impact') }}</p>
                    <div class="mt-4 flex justify-end">
                        <x-button type="button" wire:click="save" wire:target="save">{{ __('recruitment-applicant.evaluations.update') }}</x-button>
                    </div>
                </x-modal.dialog>
            @endif

            @if ($own && $own->revisions->count() > 1)
                <details class="mt-4 text-sm">
                    <summary class="cursor-pointer font-medium">{{ __('recruitment-applicant.evaluations.history') }} ({{ $own->revisions->count() }})</summary>
                    @include('livewire.recruitment.interviews.partials.evaluation-history', ['revisions' => $own->revisions])
                </details>
            @endif
        </section>
    @endif
</div>
