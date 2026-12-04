<?php

namespace App\Notifications\Concerns;

use App\Models\LeaveRequest;

/**
 * "on 2026-12-07", "from 2026-12-07 to 2026-12-09", or "on 2026-12-07 from
 * 09:00 to 11:00": the period of a leave as a notice to a colleague reads it.
 */
trait DescribesLeavePeriod
{
    protected function leavePeriod(LeaveRequest $leaveRequest, string $locale): string
    {
        $start = $leaveRequest->start_at;
        $end = $leaveRequest->end_at ?? $start;

        if ($start === null) {
            return '';
        }

        if ($leaveRequest->type === 'hour') {
            return __('leaves.alternative-notice.period.hours', [
                'date' => $start->format('Y-m-d'),
                'from' => $start->format('H:i'),
                'to' => $end->format('H:i'),
            ], $locale);
        }

        if ($start->isSameDay($end)) {
            return __('leaves.alternative-notice.period.day', ['date' => $start->format('Y-m-d')], $locale);
        }

        return __('leaves.alternative-notice.period.days', [
            'from' => $start->format('Y-m-d'),
            'to' => $end->format('Y-m-d'),
        ], $locale);
    }
}
