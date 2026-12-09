@php
    use Mcamara\LaravelLocalization\Facades\LaravelLocalization;

    $isRtl = app()->getLocale() === 'ar';
    $user = auth()->user();
    $activeRole = role_label($user->active_role_name) ?: __('None');
    $switchTo = $isRtl ? 'en' : 'ar';
    $localized = LaravelLocalization::getLocalizedURL($switchTo, null, [], true);
    $curr = app()->getLocale();
    $enUrl = LaravelLocalization::getLocalizedURL('en', null, [], true);
    $arUrl = LaravelLocalization::getLocalizedURL('ar', null, [], true);
    $guideLabel = $isRtl ? 'دليل الاستخدام' : 'User guide';
    $homepageLabel = $isRtl ? 'الموقع الرئيسي' : 'Main website';
    $guideUrl = 'https://docs.google.com/document/d/1AcrvWNBzoD-bTem3Gy_35EtDgwD-SXST/edit?usp=sharing&ouid=105248334092459549739&rtpof=true&sd=true';
    $homepageUrl = 'https://hcsyria.org/home';
    $homepageHost = 'hcsyria.org';
    $menuItem = 'flex w-full min-h-11 items-center gap-3 px-3 py-2 text-start text-body font-medium text-ink transition rounded-surface hover:bg-hover';
@endphp

<nav id="app-navbar" dir="{{ $isRtl ? 'rtl' : 'ltr' }}"
    style="padding-top: env(safe-area-inset-top, 0px)"
    class="fixed inset-x-0 top-0 z-30 w-screen bg-base md:w-full border-b border-line-soft">

    {{--
        Everything below `sm` is tightened purely to buy horizontal room. The row
        is `justify-end`, so when its content is wider than the viewport the
        overflow spills off the *start* edge — and the hamburger is the first
        item, so it was the thing that silently went off-screen (x:-51 at 375px).
        At 420px the row needed 397px inside a 380px box. sm and up is untouched.
    --}}
    {{-- md+: a fixed 72px row, matched by the sidebar's logo row (sidebar.blade.php). --}}
    <div class="px-2 py-[11px] sm:px-3 lg:px-4 lg:ps-3 md:py-0 md:h-18 md:flex md:items-center">
        <div class="w-full flex items-center justify-end gap-1.5 sm:gap-3 md:pe-0 sm:pe-4">
            <button wire:click="$dispatch('sidebar.toggle')" type="button"
                class="grid size-11 place-items-center md:size-auto sm:p-2 shrink-0 transition bg-transparent border border-transparent cursor-pointer md:hidden me-auto text-heading text-ink-2 hover:text-ink rounded-base">
                <span class="sr-only">{{ __('general.a11y.open-sidebar') }}</span>
                <svg class="w-6 h-6" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                    fill="none" viewBox="0 0 24 24">
                    <path stroke="currentColor" stroke-linecap="round" stroke-width="2" d="M5 7h14M5 12h14M5 17h10" />
                </svg>
            </button>
            {{-- C2: search pages and people, and start a task: its Commands group has the New
                 actions. The New button was taken off the bar (2026-11-03); the phone's + and
                 the dashboard's shortcuts still offer them. --}}
            <livewire:layout.global-search />

            {{-- Language: only the other one, as a single button. --}}
            <a href="{{ $curr === 'ar' ? $enUrl : $arUrl }}" data-switch-locale
                class="inline-flex items-center justify-center h-11 sm:h-9 min-w-11 sm:min-w-9 px-2 shrink-0 rounded-[14px] text-body font-semibold leading-none text-ink-2 transition hover:bg-hover hover:text-ink"
                aria-label="{{ $curr === 'ar' ? 'English' : 'العربية' }}">{{ $curr === 'ar' ? 'EN' : 'AR' }}</a>

            {{-- Island 2: the few icons used often; the rest are in the account menu. --}}
            <div class="flex items-center shrink-0 gap-0.5 rounded-[18px] bg-soft p-0.5 sm:p-1">
                {{-- D3. Not on phones: one more 44px button pushed the menu button off the
                     screen at 375px (M1). There it is in the account menu, and the "?"
                     beside each difficult field opens the same panel. --}}
                <x-help.button/>
                <x-tour.button/>

                @if (config('chat.enabled'))
                    <livewire:chat.header-button />
                @endif

                {{-- Ready-made announcements (App\Livewire\Messages\AnnouncementComposer). --}}
                @if ($user?->hasActivePermission('message-templates.use'))
                    <button type="button" x-on:click="Livewire.dispatch('announcement-compose')"
                            aria-label="{{ __('messages.announcements.title') }}" title="{{ __('messages.announcements.title') }}"
                            class="relative inline-flex items-center justify-center transition rounded-[14px] cursor-pointer size-11 sm:size-9 text-ink-2 hover:bg-card hover:text-ink hover:shadow-e1"
                            data-testid="announcement-header-button">
                        <svg class="size-[17px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>
                    </button>
                @endif

                {{-- Light / dark and the organisation's website. Not on phones, for the same
                     reason as help: there they are rows of the account menu. --}}
                <x-theme-toggle bar class="max-sm:hidden" data-theme-bar />

                <a href="{{ $homepageUrl }}" target="_blank" rel="noopener" data-homepage-link
                    title="{{ $homepageHost }}" aria-label="{{ $homepageLabel }} ({{ $homepageHost }})"
                    class="max-sm:hidden relative inline-flex items-center justify-center transition rounded-[14px] size-11 sm:size-9 text-ink-3 hover:bg-card hover:text-ink hover:shadow-e1">
                    <svg class="size-[17px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20"/>
                    </svg>
                </a>

                <x-layouts.app.notification />
            </div>

            @auth
            <div x-data="roleDropdown()" x-init="$store.dir = { rtl: @js($isRtl) }" class="relative shrink-0 ms-0 sm:ms-3" @keydown.escape.window="open=false" x-on:hc-workspace-opened.window="open = false; rolesOpen = false" x-on:hc-workspace-frame-click.window="open = false; rolesOpen = false">

                    {{-- Named for what it opens, not only whose it is ("Account menu: Lana Abdo"). --}}
                    <button @click="toggle()" :aria-expanded="open" aria-haspopup="menu"
                        aria-label="{{ __('general.a11y.account-menu', ['name' => $user->profile?->name ?: $user->email]) }}"
                        class="inline-flex items-center justify-center transition rounded-full size-11 sm:size-10">
                        <img class="object-cover border rounded-full size-10 shrink-0 border-line"
                            src="{{ $user->profile?->avatar_url }}" alt="" />

                    </button>

                    <div x-cloak x-show="open" x-transition.duration.160ms.origin.bottom @click.outside="open=false"
                        class="z-50 absolute end-0 top-full mt-2 w-[280px] max-h-[calc(100dvh-5.5rem)] overflow-y-auto overscroll-contain rounded-surface border border-line-soft bg-card shadow-e3"
                        role="menu">

                        <div class="relative px-4 pt-4 pb-4">
                            <div class="relative flex items-center gap-3">
                                <span class="inline-flex items-center justify-center overflow-hidden rounded-full size-14 shrink-0">
                                    <img class="object-cover border rounded-full size-12 border-line"
                                        src="{{ $user->profile?->avatar_url }}" alt="">
                                </span>

                                <div class="min-w-0">
                                    <div class="text-body font-semibold text-ink truncate">
                                        {{ $user->profile?->name }}
                                    </div>
                                    <div class="text-small text-ink-2 truncate">{{ $user->email }}</div>
                                    <div class="text-small text-ink-2 truncate">{{ role_label($user->myRole()) }}</div>
                                </div>
                            </div>
                        </div>

                        <div class="h-px bg-line-soft"></div>

                        <div class="px-2 py-2">
                            <a href="{{ route('my-profile') }}" wire:navigate role="menuitem" class="{{ $menuItem }}">
                                <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                    <circle cx="12" cy="8" r="4" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 20c0-4 4-6 8-6s8 2 8 6" />
                                </svg>
                                <span>@lang('general.my-profile')</span>
                            </a>

                            {{-- The account's settings (password; the app has its own row below, notifications
                                 are the gear in the bell's panel). --}}
                            <a href="{{ route('settings.password') }}" wire:navigate role="menuitem" data-settings-link class="{{ $menuItem }}">
                                <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="12" r="3" />
                                    <path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z" />
                                </svg>
                                <span>@lang('general.profile.settings')</span>
                            </a>

                            {{-- "Install the app" (pwa-install.js): hidden when this already is the installed app. --}}
                            <a href="{{ route('settings.app') }}" wire:navigate data-install-app-link
                                x-data="pwaInstall" x-show="!installed" role="menuitem" class="{{ $menuItem }}">
                                <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                    stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <rect x="6" y="2.5" width="12" height="19" rx="2.5" />
                                    <path d="M12 7v7M9 11l3 3 3-3M10.5 18.5h3" />
                                </svg>
                                <span>@lang('pwa.menu')</span>
                            </a>

                            {{-- Phones only: the bar has no room for these icons there. --}}
                            <x-theme-toggle menu class="sm:hidden" />
                        </div>

                        <div class="h-px bg-line-soft"></div>

                        <div class="px-2 py-2">
                            {{-- D3, phones only: the header's help button does not fit there. Same panel, no request. --}}
                            <button type="button" role="menuitem" data-help-menu-item
                                x-on:click="open = false; $dispatch('help-open')"
                                class="{{ $menuItem }} sm:hidden">
                                <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                    stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="12" r="9" /><path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6v.4M12 17h.01" />
                                </svg>
                                <span>@lang('help.panel.open')</span>
                            </button>

                            <a href="{{ $guideUrl }}" target="_blank" rel="noopener" role="menuitem" class="{{ $menuItem }}">
                                <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v15H6.5A2.5 2.5 0 0 0 4 20.5z" /><path d="M4 20.5A2.5 2.5 0 0 0 6.5 23H20v-5" />
                                </svg>
                                <span>{{ $guideLabel }}</span>
                                <x-ic name="external" class="ms-auto size-3.5 text-ink-3" />
                            </a>

                            {{-- D3: opens the feedback dialog over the current page; nothing navigates. --}}
                            <button type="button" role="menuitem" data-feedback-open
                                x-on:click="open = false; Livewire.dispatch('open-feedback')"
                                class="{{ $menuItem }}">
                                <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                    stroke-width="1.8" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z" />
                                    <path stroke-linecap="round" d="M8.5 10.5h7M8.5 13.5h4.5" />
                                </svg>
                                <span>@lang('feedback.menu')</span>
                            </button>

                            {{-- Phones only: from `sm` it is the globe in the bar. --}}
                            <a href="{{ $homepageUrl }}" target="_blank" rel="noopener" role="menuitem" class="{{ $menuItem }} sm:hidden">
                                <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                    <circle cx="12" cy="12" r="10" /><path d="M2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20" />
                                </svg>
                                <span>{{ $homepageLabel }}</span>
                                <x-ic name="external" class="ms-auto size-3.5 text-ink-3" />
                            </a>
                        </div>

                        {{-- The roles are listed at once: the current one marked, a press on another makes it active. --}}
                        @if ($user->hasMultipleRoles())
                            <div class="h-px bg-line-soft"></div>

                            <div class="px-2 py-2" data-role-list>
                                <div class="px-3 pt-1 pb-1 text-caption font-semibold text-ink-3">{{ __('Switch role') }}</div>
                                <livewire:auth.role-switcher :onlySwitchables="true" :showCurrent="true" :wire:key="'role-switcher-pill'"/>
                            </div>
                        @endif

                        <div class="h-px bg-line-soft"></div>

                        <div class="px-2 py-2">
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" role="menuitem" class="{{ $menuItem }} font-semibold">
                                    <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                        <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4" />
                                        <path d="M10 17l5-5-5-5" />
                                        <path d="M15 12H3" />
                                    </svg>
                                    <span>@lang('auth.logout')</span>
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            @endauth
        </div>
    </div>
</nav>

<script nonce="{{ Vite::cspNonce() }}">
    function roleDropdown() {
        return {
            open: false,
            rolesOpen: false,
            activeRole: @js($activeRole),
            toggle() {
                this.open = !this.open;
            },
        }
    }
</script>
