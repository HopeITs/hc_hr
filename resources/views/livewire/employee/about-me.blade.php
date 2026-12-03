<div data-testid="about-me">
@if ($canSee)
    <x-profile-section data-section="about-me" :title="__('about-me.title')" :subtitle="$isSelf ? __('about-me.lead') : null" icon="icons.star">
        @if ($isSelf && ! $editing)
            <x-slot:action>
                <x-button variant="outline" size="sm" wire:click="edit" data-testid="edit-about-me">
                    <x-icons.edit class="h-3.5 w-3.5" /> <span>{{ __('general.edit') }}</span>
                    <span class="sr-only">{{ __('about-me.title') }}</span>
                </x-button>
            </x-slot:action>
        @endif

        @if ($editing)
            <form wire:submit="save" class="space-y-5" data-testid="about-me-form">
                <div>
                    <x-forms.input-label for="aboutMe">{{ __('about-me.fields.about') }}</x-forms.input-label>
                    <x-forms.textarea id="aboutMe" wire:model="aboutMe" rows="3" maxlength="600"
                        :placeholder="__('about-me.fields.about-placeholder')" />
                    <x-error-span>{{ $errors->first('aboutMe') }}</x-error-span>
                </div>

                <div class="grid items-end gap-4 sm:grid-cols-2">
                    <div>
                        <x-forms.input-label for="askMeAbout">{{ __('about-me.fields.ask') }}</x-forms.input-label>
                        <input id="askMeAbout" type="text" class="hc-field" wire:model="askMeAbout" maxlength="200"
                            placeholder="{{ __('about-me.fields.ask-placeholder') }}">
                        <x-error-span>{{ $errors->first('askMeAbout') }}</x-error-span>
                    </div>
                    <div>
                        <x-forms.input-label for="funFact">{{ __('about-me.fields.fun') }}</x-forms.input-label>
                        <input id="funFact" type="text" class="hc-field" wire:model="funFact" maxlength="200"
                            placeholder="{{ __('about-me.fields.fun-placeholder') }}">
                        <x-error-span>{{ $errors->first('funFact') }}</x-error-span>
                    </div>
                </div>

                <div>
                    <x-forms.input-label for="newTag">{{ __('about-me.fields.interests') }}</x-forms.input-label>
                    <div class="flex gap-2">
                        <input id="newTag" type="text" class="hc-field" wire:model="newTag" wire:keydown.enter.prevent="addTag"
                            maxlength="60" placeholder="{{ __('about-me.fields.interests-placeholder') }}" data-testid="about-me-new-tag">
                        <x-button type="button" variant="outline" wire:click="addTag">{{ __('about-me.add') }}</x-button>
                    </div>
                    <x-error-span>{{ $errors->first('newTag') }}</x-error-span>

                    <div class="mt-3 flex flex-wrap gap-2" data-testid="about-me-tags">
                        @foreach ($tags as $i => $tag)
                            <span class="inline-flex items-center gap-1 rounded-full bg-ink py-1.5 ps-3 pe-1.5 text-small font-bold text-on-ink" wire:key="tag-{{ $i }}-{{ md5($tag) }}">
                                {{ $tag }}
                                <button type="button" wire:click="removeTag({{ $i }})" class="grid size-5 place-items-center rounded-full hover:bg-ink-2"
                                    aria-label="{{ __('about-me.remove', ['tag' => $tag]) }}"><x-ic name="x" class="size-3" /></button>
                            </span>
                        @endforeach
                    </div>

                    <p class="mb-2 mt-4 text-small font-semibold text-ink-2">{{ __('about-me.suggestions') }}</p>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($suggestions as $suggestion)
                            @php($picked = collect($tags)->contains(fn ($tag) => \App\Models\Interest::normalize($tag) === \App\Models\Interest::normalize($suggestion->label)))
                            <button type="button" wire:click="toggleSuggestion({{ $suggestion->id }})" wire:key="sg-{{ $suggestion->id }}"
                                aria-pressed="{{ $picked ? 'true' : 'false' }}"
                                @class([
                                    'rounded-full px-3 py-1.5 text-small font-semibold transition',
                                    'bg-surface text-ink-2 hover:bg-hover' => ! $picked,
                                    'border border-ink bg-card text-ink' => $picked,
                                ])>{{ $suggestion->label }}</button>
                        @endforeach
                    </div>
                </div>

                <div class="space-y-3 rounded-surface bg-soft p-4">
                    <label class="flex items-start gap-3">
                        <input type="checkbox" wire:model="shared" class="mt-1 size-4" data-testid="about-me-shared">
                        <span>
                            <span class="block font-semibold text-ink">{{ __('about-me.fields.shared') }}</span>
                            <span class="block text-small text-ink-2">{{ __('about-me.fields.shared-hint') }}</span>
                        </span>
                    </label>
                    <label class="flex items-start gap-3">
                        <input type="checkbox" wire:model="notifyMatches" class="mt-1 size-4" data-testid="about-me-notify">
                        <span>
                            <span class="block font-semibold text-ink">{{ __('about-me.fields.notify') }}</span>
                            <span class="block text-small text-ink-2">{{ __('about-me.fields.notify-hint') }}</span>
                        </span>
                    </label>
                </div>

                <div class="flex flex-wrap gap-2">
                    <x-button type="submit" variant="primary" data-testid="save-about-me">{{ __('general.save') }}</x-button>
                    <x-button type="button" variant="quiet" wire:click="cancel">{{ __('general.cancel') }}</x-button>
                </div>
            </form>
        @else

            @if ($isSelf)
                <p class="mb-4 flex items-center gap-2 text-small text-ink-2" data-testid="about-me-sharing">
                    <x-ic :name="$employee->about_shared ? 'eye' : 'shield'" class="size-4" />
                    {{ $employee->about_shared ? __('about-me.sharing.on') : __('about-me.sharing.off') }}
                </p>
            @elseif (! $employee->about_shared)
                <p class="mb-4 text-small text-ink-2">{{ __('about-me.sharing.hr-only') }}</p>
            @endif

            @if ($isEmpty)
                <p class="text-body text-ink-2" data-testid="about-me-empty">
                    {{ $isSelf ? __('about-me.empty-self') : __('about-me.empty-other') }}
                </p>
            @else
                <div class="space-y-4">
                    @if ($employee->about_me)
                        <p class="whitespace-pre-line text-body text-ink">{{ $employee->about_me }}</p>
                    @endif

                    @if ($employee->ask_me_about || $employee->fun_fact)
                        <dl class="grid gap-3 sm:grid-cols-2">
                            @if ($employee->ask_me_about)
                                <div class="rounded-surface bg-soft p-3">
                                    <dt class="text-small text-ink-2">{{ __('about-me.fields.ask') }}</dt>
                                    <dd class="mt-1 font-semibold text-ink">{{ $employee->ask_me_about }}</dd>
                                </div>
                            @endif
                            @if ($employee->fun_fact)
                                <div class="rounded-surface bg-soft p-3">
                                    <dt class="text-small text-ink-2">{{ __('about-me.fields.fun') }}</dt>
                                    <dd class="mt-1 font-semibold text-ink">{{ $employee->fun_fact }}</dd>
                                </div>
                            @endif
                        </dl>
                    @endif

                    @if ($interests->isNotEmpty())
                        <div>
                            <p class="mb-2 text-small font-semibold text-ink-2">{{ __('about-me.fields.interests') }}</p>
                            <div class="flex flex-wrap gap-2" data-testid="about-me-interests">
                                @foreach ($interests as $interest)
                                    <a href="{{ route('employees.interests', $interest) }}" wire:navigate wire:key="int-{{ $interest->id }}"
                                        @class([
                                            'rounded-full px-3 py-1.5 text-small font-semibold transition',
                                            'border border-ink bg-card text-ink' => in_array($interest->id, $inCommon, true),
                                            'bg-surface text-ink-2 hover:bg-hover' => ! in_array($interest->id, $inCommon, true),
                                        ])>{{ $interest->label }}</a>
                                @endforeach
                            </div>
                            @if (count($inCommon) > 0)
                                <p class="mt-3 text-small font-semibold text-ink" data-testid="about-me-in-common">
                                    {{ trans_choice('about-me.in-common', count($inCommon), ['count' => count($inCommon)]) }}
                                </p>
                            @endif
                        </div>
                    @endif
                </div>
            @endif

            @if ($isSelf && ! $editing)
                <div class="mt-5 border-t border-line-soft pt-4" data-testid="about-me-colleagues">
                    @if ($colleagues->isEmpty())
                        <p class="text-small text-ink-2">{{ $interests->isEmpty() ? __('about-me.colleagues.add-first') : __('about-me.colleagues.none') }}</p>
                    @else
                        <p class="mb-3 text-small font-semibold text-ink-2">{{ __('about-me.colleagues.title') }}</p>
                        <ul class="grid gap-2 sm:grid-cols-2">
                            @foreach ($colleagues as $row)
                                <li wire:key="co-{{ $row['employee']->id }}">
                                    <a href="{{ route('employees.show', $row['employee']->username) }}" wire:navigate
                                        class="block rounded-surface bg-soft p-3 hover:bg-hover">
                                        <span class="block font-semibold text-ink">{{ $row['employee']->name }}</span>
                                        <span class="block text-small text-ink-2">{{ $row['shared']->map->label->implode(' · ') }}</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <a href="{{ route('employees.interests') }}" wire:navigate class="mt-3 inline-block text-small font-semibold text-ink underline">{{ __('about-me.browse.link') }}</a>
                </div>
            @endif
        @endif
    </x-profile-section>
@endif
</div>
