@php
    $employee = $this->employee;
    $position = $this->position;
    $manager = $position?->directManager;
    $managerEmployee = $manager?->activeContracts?->first()?->employee;
    $reports = $this->directReports;
@endphp

{{-- Alpine owns the drawer: every card dispatches the browser event
     'open-profile', which opens the drawer on the spot and asks the server for
     that employee. The server's copy only renders once its employeeId matches
     the one just requested — until then a spinner shows, so the previous
     employee is never left on screen under a new click.

     A profile the viewer may not see (unknown, former, or no longer visible
     after a role switch) answers openProfile() with a plain 404, or drops an
     open drawer with 'profile-unavailable'. Both close the drawer with the
     same generic message and nothing about the record (access-policy.md §4.4). --}}
<div x-data="{
        show: false,
        requestedId: null,
        get ready() {
            return this.requestedId !== null && this.$wire.employeeId === this.requestedId;
        },
        init() {
            this.$wire.$intercept('openProfile', ({ onError }) => {
                onError(({ response, preventDefault }) => {
                    if (response?.status !== 404) {
                        return;
                    }

                    preventDefault();
                    this.unavailable();
                });
            });
        },
        open(employeeId) {
            this.requestedId = Number(employeeId);
            this.show = true;

            if (! this.ready) {
                this.$wire.openProfile(this.requestedId);
            }
        },
        unavailable() {
            this.show = false;
            this.requestedId = null;
            window.dispatchEvent(new CustomEvent('toast', {
                detail: { type: 'info', message: @js(__('general.no-available-data')) },
            }));
        },
     }"
     x-cloak
     x-show="show"
     x-effect="document.body.classList.toggle('overflow-hidden', show)"
     x-on:open-profile.window="open($event.detail.employeeId)"
     x-on:profile-unavailable.window="unavailable()"
     x-on:chat-start.window="show = false"
     x-on:livewire:navigating.window="show = false; document.body.classList.remove('overflow-hidden')"
     x-on:keydown.escape.window="show = false"
     class="fixed inset-0 z-50">

    {{-- Backdrop --}}
    <div class="absolute inset-0 bg-backdrop backdrop-blur-[1px]"
         x-show="show" x-transition.opacity
         x-on:click="show = false"></div>

    {{-- Panel: right drawer on desktop, bottom sheet on mobile --}}
    <div class="absolute inset-x-0 bottom-0 flex max-h-[92dvh] min-h-0 flex-col rounded-t-3xl bg-card shadow-e3
                sm:inset-y-0 sm:end-0 sm:start-auto sm:h-dvh sm:max-h-none sm:w-[28rem] sm:rounded-none"
         x-show="show"
         x-on:wheel.stop
         x-on:touchmove.stop
         x-transition:enter="transition ease-out duration-200"
         x-transition:enter-start="translate-y-full sm:translate-y-0 sm:translate-x-full sm:rtl:-translate-x-full"
         x-transition:enter-end="translate-y-0 sm:translate-x-0"
         x-transition:leave="transition ease-in duration-150"
         x-transition:leave-start="translate-y-0 sm:translate-x-0"
         x-transition:leave-end="translate-y-full sm:translate-y-0 sm:translate-x-full sm:rtl:-translate-x-full">

        @if($employee)
        <div class="flex min-h-0 flex-1 flex-col" x-show="ready">
            {{-- Header --}}
            <div class="relative px-6 pt-6 pb-4 overflow-hidden text-on-ink shrink-0 bg-gradient-to-b from-ink to-ink-2">

                <button type="button" x-on:click="show = false" aria-label="{{ __('access.close') }}"
                        class="absolute z-20 flex items-center justify-center transition rounded-surface end-3 top-3 size-11 text-on-ink/80 hover:bg-on-ink/10 hover:text-on-ink">
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" d="M6 6l12 12M18 6L6 18"/>
                    </svg>
                </button>

                <div class="relative flex flex-col items-center text-center">
                    <img src="{{ $employee->avatar_url }}" alt="{{ $employee->name }}"
                         class="object-cover rounded-full shadow-e3 size-20 ring-4 ring-on-ink/30 sm:size-24">
                    <h2 class="mt-3 text-h4 font-extrabold tracking-tight">{{ $employee->name }}</h2>
                    @if($position)
                        <p class="mt-1 text-body font-semibold text-on-ink/80">{{ $position->title }}</p>
                    @endif
                    @if($employee->is_board_member)
                        <x-tag class="mt-2" icon="star" :label="__('general.board-member')" />
                    @endif
                </div>
            </div>

            {{-- Body --}}
            <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain scroll-smooth px-4 py-4 [scrollbar-gutter:stable] sm:px-6">
                <div class="pb-4 space-y-4">
                {{-- Org placement --}}
                @if($position)
                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                        @foreach([
                            ['label' => trans_choice('general.program', 1), 'value' => $position->program?->name],
                            ['label' => trans_choice('general.department', 1), 'value' => $position->department?->name],
                            ['label' => trans_choice('general.center', 1), 'value' => $position->center?->name],
                            ['label' => trans_choice('general.city', 1), 'value' => $position->city?->name ?? $employee->city?->name],
                        ] as $item)
                            <div class="px-3 py-2 border border-line-soft rounded-surface bg-soft">
                                <div class="text-small font-bold uppercase tracking-wide text-ink-3">{{ $item['label'] }}</div>
                                <div class="mt-1 truncate text-body font-semibold text-ink">{{ $item['value'] ?? __('general.not-specified') }}</div>
                            </div>
                        @endforeach
                    </div>
                @endif

                {{-- Contact --}}
                @php($contacts = collect([
                    ['icon' => 'phone', 'value' => $employee->work_phone, 'url' => filled($employee->work_phone) ? 'tel:'.$employee->work_phone : null],
                    // New message to the employee with their direct manager on CC.
                    ['icon' => 'mail', 'value' => $employee->work_email, 'url' => $employee->mailtoUrl($managerEmployee?->work_email), 'cc' => $managerEmployee?->work_email],
                    // Work WhatsApp / Telegram: opened straight from the number (Telegram's field holds a phone number).
                    ['icon' => 'whatsapp', 'value' => $employee->whatsapp_work, 'url' => ($wa = app(\App\Services\MessageTemplateRenderer::class)->whatsappNumber($employee)) ? 'https://wa.me/'.$wa : null, 'external' => true],
                    ['icon' => 'telegram', 'value' => $employee->telegram_work, 'url' => ($tg = app(\App\Services\MessageTemplateRenderer::class)->telegramNumber($employee)) ? 'https://t.me/+'.$tg : null, 'external' => true],
                ])->filter(fn ($c) => filled($c['value']) && filled($c['url'])))
                @if($contacts->isNotEmpty() || \App\Services\Chat\ChatDirectory::canMessage(auth()->user(), $employee->id))
                    <div>
                        <h3 class="mb-2 text-small font-bold tracking-wide uppercase text-ink-3">@lang('general.contact')</h3>
                        <div class="space-y-2">
                            <x-chat.message-button :employee="$employee" variant="row" />
                            @foreach($contacts as $contact)
                                <a href="{{ $contact['url'] }}"
                                   @if(! empty($contact['external'])) target="_blank" rel="noopener" @endif
                                   @if(! empty($contact['cc']) && strcasecmp($contact['cc'], $contact['value']) !== 0)
                                       title="{{ __('general.email-cc-manager', ['name' => $managerEmployee->name]) }}"
                                   @endif
                                   class="flex items-center gap-2 rounded-surface border border-line-soft px-3 py-2 text-body font-medium text-ink transition hover:border-line hover:bg-hover">
                                    <span class="flex items-center justify-center rounded-surface size-7 shrink-0 bg-soft text-ink-2">
                                        @if($contact['icon'] === 'mail')
                                            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>
                                        @elseif(in_array($contact['icon'], ['whatsapp', 'telegram'], true))
                                            <x-dynamic-component :component="'icons.'.$contact['icon']" class="size-4" />
                                        @else
                                            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M2 5a2 2 0 0 1 2-2h2l2 5-2 1a12 12 0 0 0 5 5l1-2 5 2v2a2 2 0 0 1-2 2A16 16 0 0 1 2 5Z"/></svg>
                                        @endif
                                    </span>
                                    <span class="truncate" dir="ltr">{{ $contact['value'] }}</span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif

                {{-- Manager --}}
                @if($managerEmployee)
                    <div>
                        <h3 class="mb-2 text-small font-bold tracking-wide uppercase text-ink-3">@lang('general.direct-manager')</h3>
                        <button type="button" wire:click="$dispatch('open-profile', { employeeId: {{ $managerEmployee->id }} })"
                                class="flex items-center w-full gap-3 px-3 py-2 transition border border-line-soft rounded-surface text-start hover:border-line hover:bg-hover">
                            <img src="{{ $managerEmployee->avatar_url }}" alt="" class="object-cover rounded-full size-9">
                            <div class="min-w-0">
                                <div class="text-body font-bold truncate text-ink">{{ $managerEmployee->name }}</div>
                                <div class="text-small truncate text-ink-3">{{ $manager->title }}</div>
                            </div>
                        </button>
                    </div>
                @endif

                {{-- Direct reports --}}
                @if($reports->isNotEmpty())
                    <div>
                        <h3 class="flex items-center gap-2 mb-2 text-small font-bold tracking-wide uppercase text-ink-3">
                            @lang('general.direct-reports')
                            <span class="rounded-full bg-surface px-2 py-1 text-caption font-bold text-ink-2">{{ \App\Models\Position::headcount($reports) }}</span>
                        </h3>
                        {{-- Choose who to write to: a list (the ones for this team's place and project first) or these people directly. --}}
                        <div class="mb-2 normal-case tracking-normal">
                            @php($teamEmails = $reports->flatMap(fn ($r) => $r->activeContracts->pluck('employee'))->filter()->unique('id')->pluck('work_email')->filter()->all())
                            <x-mail-list-menu :up="true" :label="__('general.email-team')" :suggested="\App\Models\MailList::suggestionsFor($position?->city_id ?? $position?->center?->city_id, $position?->program_id, $position?->department_id)"
                                              :people="$teamEmails" :people-label="__('general.email-team-directly')" />
                        </div>
                        <div class="space-y-2">
                            @foreach($reports as $report)
                                @forelse($report->activeContracts->pluck('employee')->filter()->unique('id') as $rEmployee)
                                    <button type="button" wire:click="$dispatch('open-profile', { employeeId: {{ $rEmployee->id }} })"
                                            class="flex items-center w-full gap-3 px-3 py-2 transition border border-line-soft rounded-surface text-start hover:border-line hover:bg-hover">
                                        <img src="{{ $rEmployee->avatar_url }}" alt="" class="object-cover rounded-full size-9">
                                        <div class="min-w-0">
                                            <div class="text-body font-bold truncate text-ink">{{ $rEmployee->name }}</div>
                                            <div class="text-small truncate text-ink-3">{{ $report->title }}</div>
                                        </div>
                                    </button>
                                @empty
                                    <div class="flex items-center gap-3 px-3 py-2 border border-line-soft border-dashed rounded-surface text-ink-3">
                                        <span class="flex items-center justify-center border border-line border-dashed rounded-full size-9"><x-icons.user class="size-4"/></span>
                                        <div class="min-w-0">
                                            <div class="text-body font-semibold truncate">@lang('general.vacant-position')</div>
                                            <div class="text-small truncate">{{ $report->title }}</div>
                                        </div>
                                        @if(auth()->user()?->hasActivePermission('recruitment-requests.manage'))
                                            <a href="{{ route('recruitment.requests.create', ['type' => \App\Enums\RecruitmentRequestType::FillVacancy, 'position_id' => $report->id]) }}"
                                               class="ms-auto shrink-0 text-small font-semibold text-ink underline hover:text-primary">@lang('general.request-hire')</a>
                                        @endif
                                    </div>
                                @endforelse
                            @endforeach
                        </div>
                    </div>
                @endif

                </div>
            </div>

            {{-- Footer actions stay visible while the details scroll. --}}
            <div class="shrink-0 space-y-2 border-t border-line-soft bg-card/95 px-4 py-4 shadow-e2 backdrop-blur sm:px-6">
                <div class="flex justify-center">
                    <x-message-template-menu :employee="$employee" />
                </div>
                @if($position && auth()->user()?->hasActivePermission('positions.update'))
                    <x-button full variant="outline" :href="route('positions.edit', ['position' => $position->id])">
                        @lang('general.open-position')
                    </x-button>
                @endif
                @if(filled($employee->username))
                    <x-button full :href="route('employees.show', ['employee' => $employee->username])">
                        @lang('general.view-full-profile')
                        <svg class="size-4 rtl:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6"/></svg>
                    </x-button>
                @endif
            </div>
        </div>
        @endif

        {{-- Shown while the requested employee is still loading. --}}
        <div class="flex items-center justify-center flex-1 p-8" x-show="! ready">
            <x-icons.spinner class="size-6 animate-spin text-ink-2" />
        </div>
    </div>
</div>
