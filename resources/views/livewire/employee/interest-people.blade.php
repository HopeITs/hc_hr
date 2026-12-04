<div class="mx-auto w-full max-w-4xl space-y-6">
    <x-page-header :title="$interest ? $interest->label : __('about-me.browse.title')"
        :lead="$interest ? trans_choice('about-me.browse.people', $people->count(), ['count' => $people->count()]) : __('about-me.browse.lead')" />

    @if ($interest)
        <a href="{{ route('employees.interests') }}" wire:navigate class="inline-block text-small font-semibold text-ink underline">{{ __('about-me.browse.all') }}</a>

        @if ($people->isEmpty())
            <x-card><p class="text-body text-ink-2">{{ __('about-me.browse.nobody') }}</p></x-card>
        @else
            <ul class="grid gap-3 sm:grid-cols-2" data-testid="interest-people">
                @foreach ($people as $person)
                    <li wire:key="p-{{ $person->id }}">
                        <a href="{{ route('employees.show', $person->username) }}" wire:navigate class="block rounded-surface border border-line-soft bg-card p-4 hover:bg-hover">
                            <span class="block font-semibold text-ink">{{ $person->name }}</span>
                            @if ($person->city)<span class="block text-small text-ink-2">{{ $person->city->name }}</span>@endif
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif

    <div>
        <p class="mb-3 text-small font-semibold text-ink-2">{{ __('about-me.browse.popular') }}</p>
        @if ($popular->isEmpty())
            <p class="text-body text-ink-2">{{ __('about-me.browse.empty') }}</p>
        @else
            <div class="flex flex-wrap gap-2" data-testid="popular-interests">
                @foreach ($popular as $item)
                    <a href="{{ route('employees.interests', $item) }}" wire:navigate wire:key="pop-{{ $item->id }}"
                        @class([
                            'rounded-full px-3 py-1.5 text-small font-semibold transition',
                            'border border-ink bg-card text-ink' => $interest?->id === $item->id,
                            'bg-surface text-ink-2 hover:bg-hover' => $interest?->id !== $item->id,
                        ])>{{ $item->label }} <span class="num text-caption">{{ $item->people_count }}</span></a>
                @endforeach
            </div>
        @endif
    </div>
</div>
