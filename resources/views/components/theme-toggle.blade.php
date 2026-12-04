@props(['menu' => false, 'bar' => false])

{{-- Light / dark switch. Remembered on this device (localStorage "hopehr-theme"); until the
     person picks one, the page follows the system. partials/head.blade.php applies the
     stored choice before first paint. The name says what a press does ("Dark mode" while
     light, "Light mode" while dark), so it carries no aria-pressed: a pressed state on top
     of a name that flips would read as the opposite twice.
     `menu` renders it as an account-menu row (phones), `bar` as one of the top bar's icons
     (the island beside the bell), otherwise as a 44px button. --}}
<button type="button"
    @if ($menu) role="menuitem" @endif
    x-data="{
        dark: false,
        init() {
            const t = document.documentElement.dataset.theme;
            this.dark = t ? t === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
        },
        toggle() {
            this.dark = ! this.dark;
            const t = this.dark ? 'dark' : 'light';
            try { localStorage.setItem('hopehr-theme', t); } catch (e) {}
            document.documentElement.dataset.theme = t;
            window.dispatchEvent(new CustomEvent('hopehr-theme', { detail: t }));
        },
    }"
    x-on:hopehr-theme.window="dark = $event.detail === 'dark'"
    x-on:click="toggle()"
    @if ($menu)
        {{ $attributes->class('flex w-full min-h-11 items-center gap-3 px-3 py-2 text-start text-body font-medium text-ink transition rounded-surface hover:bg-hover') }}
    @else
        aria-label="{{ __('theme.dark') }}" title="{{ __('theme.dark') }}"
        :aria-label="dark ? @js(__('theme.light')) : @js(__('theme.dark'))" :title="dark ? @js(__('theme.light')) : @js(__('theme.dark'))"
        @if ($bar)
            {{ $attributes->class('inline-flex size-11 sm:size-9 shrink-0 items-center justify-center rounded-[14px] text-ink-3 transition hover:bg-card hover:text-ink hover:shadow-e1') }}
        @else
            {{ $attributes->class('inline-grid size-11 shrink-0 place-items-center rounded-control text-ink-2 transition hover:bg-hover hover:text-ink') }}
        @endif
    @endif
>
    {{-- Moon while light (switches to dark), sun while dark. --}}
    <svg x-show="! dark" class="{{ $bar ? 'size-[17px]' : 'size-5' }} shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M20.5 14.5A8.5 8.5 0 0 1 9.5 3.5a8.5 8.5 0 1 0 11 11z" />
    </svg>
    <svg x-show="dark" x-cloak class="{{ $bar ? 'size-[17px]' : 'size-5' }} shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <circle cx="12" cy="12" r="4" />
        <path d="M12 2.5v2M12 19.5v2M4.6 4.6l1.4 1.4M18 18l1.4 1.4M2.5 12h2M19.5 12h2M4.6 19.4 6 18M18 6l1.4-1.4" />
    </svg>
    @if ($menu)
        <span x-text="dark ? @js(__('theme.light')) : @js(__('theme.dark'))">{{ __('theme.dark') }}</span>
    @endif
</button>
