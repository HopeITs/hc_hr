{{--
    Header search (C2): one box for pages, people and (prompt 10) commands, also
    opened with Ctrl/Cmd+K. A WAI-ARIA combobox: arrows move through the results,
    Enter opens the highlighted one, Escape closes. From xl (1280px) a small box that
    widens while in use; below it the box hides behind a search button and opens as a
    panel under the header (full width on phones).
    A command carries data-action; resources/js/commands.js runs it.
--}}
@php
    $other = app()->getLocale() === 'ar' ? 'en' : 'ar';
    $options = collect($pages)->map(fn ($page) => ['href' => route($page['route']), 'type' => 'page'])
        ->merge($people->map(fn ($person) => ['href' => route('employees.show', $person->username), 'type' => 'person']))
        ->merge(collect($commands)->map(fn ($command) => ['href' => $command['href'], 'type' => 'command']))
        ->merge(collect($groups)->flatten(1)->map(fn ($result) => ['href' => $result['href'], 'type' => $result['type']]))
        ->merge($ask ? [['href' => $ask['href'], 'type' => 'assistant']] : [])
        ->values();
@endphp
{{-- From xl up the search is a bar in the very centre of the top bar (centred on the
     screen). At rest it is 70% of its full width (31.5% of the screen, at most 40.6rem);
     while the search is open it widens back to the full 45%, at most
     58rem, growing evenly on both sides; only the width changes. Below xl it is an icon
     that opens the same field in a panel. --}}
<div class="relative shrink-0 xl:absolute xl:left-1/2 xl:top-1/2 xl:-translate-x-1/2 xl:-translate-y-1/2 xl:transition-[width] xl:duration-200 xl:ease-out motion-reduce:transition-none"
     :class="open ? 'xl:w-[min(45vw,58rem)]' : 'xl:w-[calc(min(31.5vw,40.6rem)_-_5px)]'"
     x-data="{
         open: false,
         mobile: false,
         active: -1,
         count() { return this.$refs.list ? this.$refs.list.querySelectorAll('[role=option]').length : 0; },
         move(step) {
             const n = this.count();
             if (!n) return;
             this.open = true;
             this.active = (this.active + step + n) % n;
             this.$refs.list.querySelectorAll('[role=option]')[this.active]?.scrollIntoView({ block: 'nearest' });
         },
         choose() {
             const option = this.$refs.list?.querySelectorAll('[role=option]')[this.active];
             if (!option) return;
             {{-- Prompt 10: a command acts in the page (resources/js/commands.js); a page or person opens. --}}
             if (option.dataset.action) {
                 this.close();
                 window.dispatchEvent(new CustomEvent('hopehr-command', { detail: { action: option.dataset.action, href: option.dataset.href ?? null, topic: option.dataset.topic ?? null, returns: 'returns' in option.dataset } }));
                 return;
             }
             const href = option.dataset.href;
             this.close();
             Livewire.navigate(href);
         },
         {{-- Prompt 9: an empty box shows recent pages and people, fetched the first time it opens. --}}
         recent() { if (!this.$wire.recents) this.$wire.showRecents(); },
         focus() { this.mobile = true; this.open = true; this.recent(); this.$nextTick(() => this.$refs.input.focus()); },
         close() { this.open = false; this.active = -1; this.mobile = false; },
     }"
     x-on:keydown.window.ctrl.k.prevent="focus()"
     x-on:keydown.window.meta.k.prevent="focus()"
     x-on:click.outside="close()"
     x-on:hc-workspace-opened.window="close()"
     x-on:chat-start.window="close()"
     x-on:hc-workspace-frame-click.window="close()"
     data-tour="header.search">

    {{-- Below xl: a button that opens the panel; the full box needs room the header lacks once the sidebar is beside it. --}}
    <button type="button" class="grid size-11 place-items-center rounded-[14px] text-ink-2 hover:text-ink xl:hidden"
            x-on:click="focus()" aria-label="{{ __('general.global-search.label') }}" data-testid="search-open">
        <x-icons.search class="size-5" />
    </button>

    <div class="max-xl:fixed max-sm:inset-x-2 sm:max-xl:end-4 sm:max-xl:w-[28rem] max-xl:top-[4.25rem] max-xl:z-50 max-xl:rounded-surface max-xl:bg-card max-xl:p-2 max-xl:shadow-e3"
         :class="mobile ? '' : 'max-xl:hidden'">
        <label for="global-search-input" class="sr-only">{{ __('general.global-search.label') }}</label>
        <div class="group relative">
            <span class="pointer-events-none absolute inset-y-0 start-4 flex items-center text-ink-3" aria-hidden="true">
                <x-icons.search class="size-4" />
            </span>
            {{-- wire:ignore.self: every attribute here is static, so a re-render
                 (recents, results) has nothing to change on the input. --}}
            <input id="global-search-input" x-ref="input" type="search" autocomplete="off" spellcheck="false"
                   wire:ignore.self
                   wire:model.live.debounce.300ms="q"
                   role="combobox" aria-autocomplete="list" aria-controls="global-search-list"
                   :aria-expanded="open.toString()"
                   :aria-activedescendant="active >= 0 ? 'global-search-option-' + active : null"
                   {{-- No word at rest (the icon says it); the hint shows once the box is clicked.
                        The name stays for screen readers. --}}
                   placeholder=""
                   aria-label="{{ __('general.global-search.short') }}"
                   class="peer h-[35px] w-full rounded-full border border-line bg-soft ps-10 pe-4 xl:pe-20 text-body text-ink placeholder:text-ink-3 focus:bg-card sm:h-[29px] xl:h-[35px]"
                   x-on:focusin="$el.placeholder = @js(__('general.global-search.placeholder'))"
                   x-on:focusout="$el.placeholder = ''"
                   x-on:focus="open = true; recent()"
                   x-on:input="open = true; active = -1"
                   x-on:keydown.arrow-down.prevent="move(1)"
                   x-on:keydown.arrow-up.prevent="move(-1)"
                   x-on:keydown.enter.prevent="active < 0 ? move(1) : null; choose()"
                   x-on:keydown.escape.prevent="$wire.q ? $wire.set('q', '') : close()" />
            <kbd class="pointer-events-none absolute inset-y-0 end-3 my-auto hidden h-6 items-center rounded-full border border-line px-2 text-caption text-ink-2 xl:flex" aria-hidden="true">Ctrl K</kbd>
        </div>

        <div x-show="open && ($wire.q.trim().length > 0 || $wire.recents)" x-cloak
             class="absolute start-0 top-full z-50 mt-2 w-[min(28rem,calc(100vw-2rem))] xl:w-full max-h-[min(70vh,28rem)] max-xl:w-auto overflow-y-auto rounded-surface border border-line-soft bg-card p-1.5 shadow-e3 max-xl:static max-xl:mt-2 max-xl:shadow-none">

            {{-- Polite status for screen readers and the visible state line. --}}
            <p class="px-3 py-2 text-small text-ink-2" role="status" aria-live="polite">
                <span wire:loading wire:target="q,showRecents">{{ __('general.global-search.loading') }}</span>
                <span wire:loading.remove wire:target="q,showRecents">
                    @if ($showingRecents && $options->isEmpty())
                        {{ __('navigation.recent.empty') }}
                    @elseif ($showingRecents)
                        {{ trans_choice('navigation.recent.count', $options->count(), ['count' => $options->count()]) }}
                    @elseif ($tooShort)
                        {{ __('general.global-search.too-short', ['count' => \App\Livewire\Layout\GlobalSearch::MIN_LENGTH]) }}
                    @elseif ($throttled)
                        {{ __('general.global-search.throttled') }}
                    @elseif ($failed)
                        {{ __('general.global-search.failed') }}
                    @elseif ($term !== '' && $options->isEmpty())
                        {{ __('general.global-search.empty', ['term' => $term]) }}
                    @elseif ($options->isNotEmpty())
                        {{ trans_choice('general.global-search.count', $options->count(), ['count' => $options->count()]) }}
                    @endif
                </span>
            </p>

            {{-- Narrow the search to one kind of result. --}}
            @if (count($chips))
                <div class="flex gap-1.5 overflow-x-auto px-3 pb-2" role="group" aria-label="{{ __('smart_search.filter') }}" data-testid="search-chips">
                    @foreach ($chips as $chip)
                        <button type="button" wire:click="setType('{{ $chip['key'] }}')" wire:key="chip-{{ $chip['key'] }}" aria-pressed="{{ $type === $chip['key'] ? 'true' : 'false' }}"
                                data-chip="{{ $chip['key'] }}"
                                class="shrink-0 rounded-full border px-3 py-1 text-caption font-semibold transition {{ $type === $chip['key'] ? 'border-ink bg-ink text-on-ink' : 'border-line bg-card text-ink hover:bg-hover' }}">{{ $chip['label'] }}</button>
                    @endforeach
                </div>
            @endif

            <ul id="global-search-list" x-ref="list" role="listbox" aria-label="{{ __('general.global-search.label') }}" wire:loading.class="opacity-60" wire:target="q,showRecents"
                x-on:mousedown.prevent>
                @php($i = 0)
                @if (count($pages))
                    <li role="presentation" class="px-3 pt-2 pb-1 text-caption font-semibold text-ink-2">{{ $showingRecents ? __('navigation.recent.pages') : __('general.global-search.pages') }}</li>
                    @foreach ($pages as $page)
                        <li id="global-search-option-{{ $i }}" role="option" data-href="{{ route($page['route']) }}" data-testid="{{ $showingRecents ? 'recent-page' : 'search-page' }}"
                            :aria-selected="(active === {{ $i }}).toString()"
                            :class="active === {{ $i }} ? 'bg-hover' : ''"
                            x-on:mouseenter="active = {{ $i }}"
                            x-on:click="active = {{ $i }}; choose()"
                            class="flex min-h-11 cursor-pointer items-center justify-between gap-3 rounded-control px-3 py-2">
                            <span class="font-semibold text-ink">{{ $page['label'] }}</span>
                            @if ($page['area'] !== '')
                                <span class="text-small text-ink-2">{{ $page['area'] }}</span>
                            @endif
                        </li>
                        @php($i++)
                    @endforeach
                @endif

                @if ($people->isNotEmpty())
                    <li role="presentation" class="px-3 pt-2 pb-1 text-caption font-semibold text-ink-2">{{ $showingRecents ? __('navigation.recent.people') : __('general.global-search.people') }}</li>
                    @foreach ($people as $person)
                        @php($position = $person->contracts->first()?->position)
                        <li id="global-search-option-{{ $i }}" role="option" data-href="{{ route('employees.show', $person->username) }}" data-testid="{{ $showingRecents ? 'recent-person' : 'search-person' }}"
                            :aria-selected="(active === {{ $i }}).toString()"
                            :class="active === {{ $i }} ? 'bg-hover' : ''"
                            x-on:mouseenter="active = {{ $i }}"
                            x-on:click="active = {{ $i }}; choose()"
                            class="flex min-h-11 cursor-pointer items-center gap-3 rounded-control px-3 py-2">
                            <span class="min-w-0">
                                <span class="block font-semibold text-ink">
                                    <x-presence :status="$presence[$person->id] ?? null" class="me-1" />
                                    <bdi>{{ $person->name }}</bdi>
                                    @if (! $person->is_active && $person->was_employed)
                                        <span class="ms-1 text-caption font-normal text-ink-2">({{ __('general.global-search.former') }})</span>
                                    @endif
                                    @if ($person->near_match ?? false)
                                        <span class="ms-1 text-caption font-normal text-ink-2" data-testid="near-match">({{ __('smart_search.near-match') }})</span>
                                    @endif
                                </span>
                                {{-- The other script's name, the position and the city tell namesakes apart. --}}
                                <span class="block text-small text-ink-2">
                                    <bdi>{{ trim($person->{'first_name_'.$other}.' '.$person->{'last_name_'.$other}) }}</bdi>
                                    @if ($position) · <bdi>{{ $position->{'title_'.app()->getLocale()} ?? $position->title_en }}</bdi>@endif
                                    @if ($person->city) · <bdi>{{ $person->city->name }}</bdi>@endif
                                </span>
                                @unless ($showingRecents)
                                    @include('livewire.layout.partials.search-actions', ['actions' => $person->search_actions ?? []])
                                @endunless
                            </span>
                        </li>
                        @php($i++)
                    @endforeach
                @endif

                {{-- Prompt 10: what the role may start, and commands for the page itself (CommandPalette). --}}
                @if (count($commands))
                    <li role="presentation" class="px-3 pt-2 pb-1 text-caption font-semibold text-ink-2">{{ __('navigation.commands.title') }}</li>
                    @foreach ($commands as $command)
                        <li id="global-search-option-{{ $i }}" role="option" data-testid="search-command" data-command="{{ $command['id'] }}"
                            data-action="{{ $command['action'] }}" @if ($command['href']) data-href="{{ $command['href'] }}" @endif @if ($command['returns']) data-returns @endif
                            :aria-selected="(active === {{ $i }}).toString()"
                            :class="active === {{ $i }} ? 'bg-hover' : ''"
                            x-on:mouseenter="active = {{ $i }}"
                            x-on:click="active = {{ $i }}; choose()"
                            class="flex min-h-11 cursor-pointer items-center justify-between gap-3 rounded-control px-3 py-2">
                            <span class="font-semibold text-ink">{{ $command['label'] }}</span>
                            @if ($command['hint'])
                                <span class="text-small text-ink-2" @if ($command['hint_lang']) lang="{{ $command['hint_lang'] }}" dir="{{ $command['hint_lang'] === 'ar' ? 'rtl' : 'ltr' }}" @endif>{{ $command['hint'] }}</span>
                            @endif
                        </li>
                        @php($i++)
                    @endforeach
                @endif

                {{-- Smart search: positions, contracts, leave, hiring, lists, folders, news (SmartSearch). --}}
                @foreach ($groups as $key => $results)
                    <li role="presentation" class="px-3 pt-2 pb-1 text-caption font-semibold text-ink-2" data-group="{{ $key }}">{{ __('smart_search.types.'.$key) }}</li>
                    @foreach ($results as $result)
                        <li id="global-search-option-{{ $i }}" role="option" data-href="{{ $result['href'] }}" data-testid="search-result" data-type="{{ $result['type'] }}"
                            @if (isset($result['action'])) data-action="{{ $result['action'] }}" data-topic="{{ $result['topic'] ?? '' }}" @endif
                            :aria-selected="(active === {{ $i }}).toString()"
                            :class="active === {{ $i }} ? 'bg-hover' : ''"
                            x-on:mouseenter="active = {{ $i }}"
                            x-on:click="active = {{ $i }}; choose()"
                            class="flex min-h-11 cursor-pointer items-center gap-3 rounded-control px-3 py-2">
                            <span class="min-w-0">
                                <span class="block font-semibold text-ink"><bdi>{{ $result['title'] }}</bdi></span>
                                @if ($result['subtitle'] !== '')
                                    <span class="block text-small text-ink-2"><bdi>@if (! empty($result['marks'])){!! \App\Support\Search\Highlight::html($result['subtitle'], $result['marks']) !!}@else{{ $result['subtitle'] }}@endif</bdi></span>
                                @endif
                                @include('livewire.layout.partials.search-actions', ['actions' => $result['actions']])
                            </span>
                        </li>
                        @php($i++)
                    @endforeach
                @endforeach

                {{-- Ask the assistant: only opens it with the question typed in; nothing is sent until Send. --}}
                @if ($ask)
                    <li role="presentation" class="px-3 pt-2 pb-1 text-caption font-semibold text-ink-2">{{ __('smart_search.ask') }}</li>
                    <li id="global-search-option-{{ $i }}" role="option" data-href="{{ $ask['href'] }}" data-testid="search-ask"
                        :aria-selected="(active === {{ $i }}).toString()"
                        :class="active === {{ $i }} ? 'bg-hover' : ''"
                        x-on:mouseenter="active = {{ $i }}"
                        x-on:click="active = {{ $i }}; choose()"
                        class="flex min-h-11 cursor-pointer items-center gap-3 rounded-control px-3 py-2">
                        <span class="min-w-0">
                            <span class="block font-semibold text-ink"><bdi>{{ $term }}</bdi></span>
                            <span class="block text-small text-ink-2">{{ __('smart_search.ask-hint') }}</span>
                        </span>
                    </li>
                    @php($i++)
                @endif
            </ul>
        </div>
    </div>
</div>
