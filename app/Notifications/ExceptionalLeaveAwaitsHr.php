<?php

namespace App\Notifications;

use App\Models\LeaveRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * T1: the direct manager approved an exceptional December leave. HR is asked
 * to approve or reject it; the employee learns it now waits on HR.
 */
class ExceptionalLeaveAwaitsHr extends Notification
{
    use Queueable;

    public function __construct(
        public LeaveRequest $leaveRequest,
        public string $recipientType = 'hr', // hr | employee
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $leaveRequest = $this->leaveRequest;
        $leaveType = $leaveRequest->leaveBalance->leaveType;

        if ($this->recipientType === 'employee') {
            return [
                'title' => [
                    'en' => 'Manager approved — waiting for HR',
                    'ar' => 'وافق المدير — بانتظار الموارد البشرية',
                ],
                'body' => [
                    'en' => "Your manager approved your exceptional December leave ({$leaveType->name_en}). It now waits for HR's approval.",
                    'ar' => "وافق مديرك على إجازة كانون الأول الاستثنائية ({$leaveType->name_ar})، وهي الآن بانتظار موافقة الموارد البشرية.",
                ],
                'url' => route('leaves.index', ['leave' => $leaveRequest->id]),
                'subject' => ['type' => 'leave_request', 'id' => $leaveRequest->id, 'action' => null],
            ];
        }

        $employee = $leaveRequest->leaveBalance->contract->employee;

        return [
            'title' => [
                'en' => 'Exceptional December leave needs your approval',
                'ar' => 'إجازة كانون الأول استثنائية بانتظار موافقتك',
            ],
            'body' => [
                'en' => "The manager approved an exceptional December leave ({$leaveType->name_en}) for {$employee->nameForLocale('en')}. Approve or reject it.",
                'ar' => "وافق المدير على إجازة كانون الأول استثنائية ({$leaveType->name_ar}) للموظف: {$employee->nameForLocale('ar')}. وافق عليها أو ارفضها.",
            ],
            'url' => route('leaves.all', ['leave' => $leaveRequest->id, 'mode' => 'decision']),
            'subject' => ['type' => 'leave_request', 'id' => $leaveRequest->id, 'action' => 'decide'],
        ];
    }
}
