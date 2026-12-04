<?php

namespace App\Notifications;

use App\Models\LeaveRequest;
use App\Notifications\Concerns\DescribesLeavePeriod;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * The alternative of an accepted leave no longer covers it: the leave was
 * cancelled (HR-027), HR sent it back to the manager as pending (C3 G3), or
 * an edit of the accepted leave named someone else. Only someone told
 * LeaveAlternativeAssigned receives it, so it never retracts something they
 * did not hear.
 */
class LeaveAlternativeReleased extends Notification
{
    use DescribesLeavePeriod, Queueable;

    public const CANCELLED = 'cancelled';

    public const REOPENED = 'reopened';

    public const REPLACED = 'replaced';

    public function __construct(
        public LeaveRequest $leaveRequest,
        public string $reason = self::CANCELLED, // cancelled | reopened | replaced
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => [
                'en' => __('leaves.alternative-notice.released.title', [], 'en'),
                'ar' => __('leaves.alternative-notice.released.title', [], 'ar'),
            ],
            'body' => [
                'en' => $this->body('en'),
                'ar' => $this->body('ar'),
            ],
        ];
    }

    private function body(string $locale): string
    {
        return __('leaves.alternative-notice.released.'.$this->reason, [
            'name' => $this->leaveRequest->leaveBalance->contract->employee->nameForLocale($locale),
            'period' => $this->leavePeriod($this->leaveRequest, $locale),
        ], $locale);
    }
}
