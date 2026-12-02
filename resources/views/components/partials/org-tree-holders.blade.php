@foreach($node['holders'] as $holder)
    <button type="button" wire:click="$dispatch('open-profile', { employeeId: {{ $holder['employeeId'] }} })"
            aria-label="{{ __('general.view-profile-of', ['name' => $holder['name']]) }}"
            class="oc-card oc-card--row">
        <img class="oc-card__avatar" src="{{ $holder['avatar'] }}" alt="" loading="lazy">
        <span class="oc-card__text">
            <span class="oc-card__name">{{ $holder['name'] }}</span>
            <span class="oc-card__title">{{ $node['title'] }}</span>
            @if($unit)<span class="oc-card__unit">{{ $unit }}</span>@endif
        </span>
        @if($holder['isService'])
            <span class="oc-card__tag">{{ __('general.service-agreement-short') }}</span>
        @endif
        @if($node['isCritical'] ?? false)
            <span class="oc-card__tag">{{ __('critical-positions.critical') }}</span>
        @endif
    </button>
@endforeach
@if($node['vacancies'] > 0 || ! $node['holders'])
    <div class="oc-card oc-card--row oc-card--vacant">
        <span class="oc-card__avatar oc-card__avatar--empty" aria-hidden="true"></span>
        <span class="oc-card__text">
            <span class="oc-card__name">{{ $node['holders'] && $node['vacancies'] > 1 ? $node['vacancies'].' ' : '' }}{{ __('general.vacant-position') }}</span>
            <span class="oc-card__title">{{ $node['title'] }}</span>
            @if($unit)<span class="oc-card__unit">{{ $unit }}</span>@endif
        </span>
        @if($node['isCritical'] ?? false)
            <span class="oc-card__tag">{{ __('critical-positions.critical') }}</span>
        @endif
    </div>
@endif
