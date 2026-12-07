@if($column->isSortable())
    <a href="#"
       class="flex items-center gap-1 px-3 py-2.5 text-th font-bold text-ink-2 whitespace-nowrap hover:text-ink"
       wire:click.prevent="sort('{{ $column->code() }}')">
        <span>{{ $column->label() }}</span>
        @if(! $this->isReordering())
            @if($this->sortColumn === $column->code())
                @if($this->sortDirection === 'asc')
                    <!-- Icon "chevron-up" (outline) from https://heroicons.com -->
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-4">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 15.75l7.5-7.5 7.5 7.5" />
                    </svg>
                @else
                    <!-- Icon "chevron-down" (outline) from https://heroicons.com -->
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-4">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                    </svg>
                @endif
            @else
                <!-- Icon "chevron-up-down" (outline) from https://heroicons.com -->
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-4 opacity-50">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 15 12 18.75 15.75 15m-7.5-6L12 5.25 15.75 9" />
                </svg>
            @endif
        @endif
    </a>
@elseif($hint = $column->getMeta('headerHint'))
    @php($hintId = 'column-hint-'.$this->getId().'-'.$column->code())
    <span class="flex items-center gap-1 px-3 py-2.5 text-th font-bold text-ink-2 whitespace-nowrap">
        <span>{{ $column->label() }}</span>
        <button type="button" aria-label="{{ $column->label() }}" aria-describedby="{{ $hintId }}"
                data-tooltip-target="{{ $hintId }}" data-tooltip-placement="bottom"
                class="inline-flex size-6 shrink-0 cursor-help items-center justify-center rounded-full text-secondary-medium hover:text-ink focus-visible:outline-2 focus-visible:outline-offset-2">
            <flux:icon.question-mark-circle variant="mini" class="size-4" aria-hidden="true" />
        </button>
        <span id="{{ $hintId }}" role="tooltip"
              class="invisible absolute z-30 inline-block w-max max-w-56 whitespace-normal rounded-control bg-neutral-900 px-2.5 py-1.5 text-caption font-normal text-white opacity-0 shadow-e1 transition-opacity">
            {{ $hint }}
        </span>
    </span>
@else
    <span class="flex px-3 py-2.5 text-th font-bold text-ink-2 whitespace-nowrap">{{ $column->label() }}</span>
@endif
