{{--
    A request's status for the table's Status column and the phone cards:
    icon + words + fill shape (LeaveRequestStatus::tone()), never colour.
    Receives $item (LeaveRequest).
--}}
@php($compactClass = ($compact ?? false) ? 'w-24 justify-center gap-1 px-1.5 py-0.5 text-caption leading-tight' : null)

@if ($item->isOverdue())
    <x-tag variant="late" :label="__('leaves.status.overdue')" :class="$compactClass" />
@elseif ($item->awaitsHrApproval())
    {{-- T1: the manager approved an exceptional leave; it still waits on HR. --}}
    {{-- At least the compact width, but never cut: "Awaiting HR" is longer than "Pending". --}}
    <x-status tone="attn" icon="clock" :label="__('leaves.status.awaiting-hr')"
              :class="$compactClass ? str_replace('w-24', 'min-w-24 whitespace-nowrap', $compactClass) : null"
              :title="__('leaves.status.awaiting-hr-long')" data-testid="status-awaiting-hr" />
@else
    <x-status :status="\App\Enums\LeaveRequestStatus::of($item->status)" :class="$compactClass" />
@endif
