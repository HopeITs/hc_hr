<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class RecruitmentApplicationReceived extends Notification
{
    public function __construct(public readonly int $applicantId) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => ['en' => 'New recruitment application', 'ar' => 'طلب توظيف جديد'],
            'body' => ['en' => 'A new application is ready to review.', 'ar' => 'وصل طلب تقديم جديد للمراجعة.'],
            'url' => route('recruitment.applicants.show', $this->applicantId),
        ];
    }
}
