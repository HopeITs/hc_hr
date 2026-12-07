<?php

namespace App\Notifications;

use App\Models\LeaveRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * The colleague named as the alternative of an accepted leave is told so
 * (decided 2026-12-02). Before, only the requester heard who covers.
 *
 * Covering means being kept informed (CopyToLeaveCover), never deciding: what
 * waits on the absent manager is decided by HR in their place.
 */
class NamedAsLeaveCover extends Notification
{
    use Queueable;

    public function __construct(public LeaveRequest $leaveRequest) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $employee = $this->leaveRequest->leaveBalance->contract->employee;
        $from = $this->leaveRequest->start_at?->toDateString();
        $to = $this->leaveRequest->end_at?->toDateString();

        return [
            'title' => [
                'en' => 'You are covering for a colleague on leave',
                'ar' => 'أنت البديل لزميل في إجازة',
            ],
            'body' => [
                'en' => "{$employee->nameForLocale('en')} is on leave from {$from} to {$to} and named you as their alternative. "
                    .'You will be told what waits on them; HR decides in their place.',
                'ar' => "{$employee->nameForLocale('ar')} في إجازة من {$from} إلى {$to} واختارك بديلاً. "
                    .'ستصلك نسخة مما ينتظر القرار خلال الإجازة، والقرار فيه لـ HR.',
            ],
            'url' => null,
            // Not the leave request itself: the alternative may not open it, and the
            // notifications page hides a notice whose subject the reader cannot see.
            'subject' => ['type' => 'leave_cover', 'id' => $employee->id, 'action' => null],
        ];
    }
}
