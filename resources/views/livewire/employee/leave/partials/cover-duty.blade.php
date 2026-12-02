{{--
    The requester is the named alternative of colleagues away on these dates
    (ManagerAbsence::coverDuties). Advisory only, like the team overlap: it
    never blocks the decision. $duties = [['name', 'status', 'from', 'to'], ...].
--}}
@if (! empty($duties))
    <div class="rounded-control border-s-4 border-ink bg-soft p-2" role="note" data-testid="cover-duty">
        <p class="flex items-center gap-1.5 text-small font-bold text-ink">
            <x-tag variant="soft">{{ __('leaves.cover-duty.badge') }}</x-tag>
            {{ __('leaves.cover-duty.title') }}
        </p>
        <ul class="mt-1 space-y-0.5 text-small text-ink">
            @foreach ($duties as $duty)
                <li>{{ __('leaves.cover-duty.line', [
                    'name' => $duty['name'],
                    'status' => __('team_calendar.status.'.$duty['status']),
                    'from' => \Carbon\Carbon::parse($duty['from'])->format('d-m'),
                    'to' => \Carbon\Carbon::parse($duty['to'])->format('d-m'),
                ]) }}</li>
            @endforeach
        </ul>
        <p class="mt-1 text-caption text-ink-2">{{ __('leaves.cover-duty.advisory') }}</p>
    </div>
@endif
