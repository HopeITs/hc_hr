@props(['node', 'open' => false])

{{--
    One position in the phone view of the org chart: a nested, expandable list
    (the canvas is hidden below md). `data-org-text` feeds the search box.
--}}
@php
    $unit = collect([$node['cityName'] ?? null, $node['programName'] ?? null])->filter()->implode(' · ');
    $text = collect([$node['title'], $unit, $node['department'] ?? null, ...array_column($node['holders'], 'name')])->filter()->implode(' ');
@endphp

<li>
    @if($node['children'])
        <details data-org-item data-org-text="{{ $text }}" @if($open) open @endif class="group">
            <summary class="oc-item cursor-pointer list-none">
                <span class="flex-1 min-w-0 space-y-1">
                    @include('components.partials.org-tree-holders', ['node' => $node, 'unit' => $unit])
                </span>
                <span class="oc-item__count">
                    <span class="num">{{ $node['directReports'] }}</span>
                    <svg class="transition-transform size-4 group-open:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m6 9 6 6 6-6"/></svg>
                </span>
            </summary>
            <ul class="mt-1 space-y-1 ms-4 border-s border-line ps-3">
                @foreach($node['children'] as $child)
                    <x-org-tree-item :node="$child" />
                @endforeach
            </ul>
        </details>
    @else
        <div data-org-item data-org-text="{{ $text }}" class="oc-item">
            <span class="flex-1 min-w-0 space-y-1">
                @include('components.partials.org-tree-holders', ['node' => $node, 'unit' => $unit])
            </span>
        </div>
    @endif
</li>
