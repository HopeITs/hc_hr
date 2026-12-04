<?php

namespace App\Notifications;

use App\Models\LeaveRequest;
use App\Notifications\Concerns\DescribesLeavePeriod;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * A leave was accepted with this colleague as its alternative: they are told
 * whose leave they cover and when. Sent on acceptance, or when an edit of the
 * accepted leave names them or moves its period ($periodChanged); never while
 * the request is pending, so nobody plans around a leave that may be refused.
 *
 * Purely informational: no leave_request subject and no link, because the
 * alternative may not open the request itself (LeaveRequestPolicy::view), and
 * a subject they cannot see would mark the notice "unavailable".
 */
class LeaveAlternativeAssigned extends Notification
{
    use DescribesLeavePeriod, Queueable;

    public function __construct(
        public LeaveRequest $leaveRequest,
        // An edit of the accepted leave moved the period they already cover.
        public bool $periodChanged = false,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $key = $this->periodChanged ? 'moved' : 'assigned';

        return [
            'title' => [
                'en' => __("leaves.alternative-notice.{$key}.title", [], 'en'),
                'ar' => __("leaves.alternative-notice.{$key}.title", [], 'ar'),
            ],
            'body' => [
                'en' => $this->body($key, 'en'),
                'ar' => $this->body($key, 'ar'),
            ],
        ];
    }

    private function body(string $key, string $locale): string
    {
        return __("leaves.alternative-notice.{$key}.body", [
            'name' => $this->leaveRequest->leaveBalance->contract->employee->nameForLocale($locale),
            'period' => $this->leavePeriod($this->leaveRequest, $locale),
        ], $locale);
    }
}
