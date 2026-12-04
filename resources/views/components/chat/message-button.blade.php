{{--
    "Message": opens a private chat with this person as a tab of the chat dock,
    from wherever they are shown (profile, drawers, lists, cards, search).

      <x-chat.message-button :employee="$employee" />
      <x-chat.message-button :employee-id="$id" :name="$name" variant="icon" />

    variant: button (outline button with words) | row (a contact line, as in the
             drawers) | icon (44px round icon) | inline (a small bare icon, beside
             other small contact icons) | link (small underlined words)

    Drawn only when the chat is on, the person can receive messages (active,
    with an account: ChatDirectory::messageableEmployees, one query a request)
    and is not the viewer. The click is handled by resources/js/chat.js
    (data-chat-with → 'chat-start' → Chat\Dock::startWithEmployee), which
    checks the same rules again, so it works in a table cell, a card that is
    itself clickable, or a page with no Livewire component of its own.
--}}
@props(['employee' => null, 'employeeId' => null, 'name' => null, 'variant' => 'button'])

@php
    $employeeId = (int) ($employeeId ?? $employee?->getKey());
    $name ??= $employee?->name ?? '';
    $shown = \App\Services\Chat\ChatDirectory::canMessage(auth()->user(), $employeeId);
    $label = __('chat.ui.message_person');
    $named = __('chat.ui.message_person_named', ['name' => $name]);
@endphp

@if ($shown)
    @switch($variant)
        @case('row')
            <button type="button" data-chat-with="{{ $employeeId }}" data-testid="chat-message-button"
                    aria-label="{{ $named }}"
                    {{ $attributes->merge(['class' => 'flex w-full items-center gap-2 rounded-surface border border-line-soft px-3 py-2 text-start text-body font-medium text-ink transition hover:border-line hover:bg-hover']) }}>
                <span class="flex size-7 shrink-0 items-center justify-center rounded-surface bg-soft text-ink-2"><x-ic name="chat" class="size-4" /></span>
                <span class="truncate">{{ __('chat.ui.message_in_chat') }}</span>
            </button>
            @break
        @case('icon')
            <button type="button" data-chat-with="{{ $employeeId }}" data-testid="chat-message-button"
                    title="{{ $named }}" aria-label="{{ $named }}"
                    {{ $attributes->merge(['class' => 'inline-flex size-11 shrink-0 items-center justify-center rounded-full text-ink-3 transition hover:bg-hover hover:text-ink']) }}>
                <x-ic name="chat" class="size-5" />
            </button>
            @break
        @case('inline')
            <button type="button" data-chat-with="{{ $employeeId }}" data-testid="chat-message-button"
                    title="{{ $named }}" aria-label="{{ $named }}"
                    {{ $attributes->merge(['class' => 'inline-flex items-center text-ink-3 transition hover:text-ink']) }}>
                <x-ic name="chat" class="size-3.5" />
            </button>
            @break
        @case('link')
            <button type="button" data-chat-with="{{ $employeeId }}" data-testid="chat-message-button"
                    aria-label="{{ $named }}"
                    {{ $attributes->merge(['class' => 'inline-flex min-h-8 items-center text-caption font-semibold text-ink-2 underline underline-offset-2 hover:text-ink']) }}>{{ $label }}</button>
            @break
        @default
            <x-button variant="outline" size="sm" :loading="false" data-chat-with="{{ $employeeId }}" data-testid="chat-message-button"
                      :title="$named" :aria-label="$named" {{ $attributes }}>
                <x-ic name="chat" class="size-4" /> <span class="hidden min-[701px]:inline">{{ $label }}</span>
            </x-button>
    @endswitch
@endif
