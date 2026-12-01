<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class RecruitmentCandidateStageChanged extends Notification
{
    public function __construct(
        private readonly string $stage,
        private readonly string $url,
    ) {}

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
            'title' => ['en' => 'Candidate stage updated', 'ar' => 'تحديث مرحلة المرشح'],
            'body' => [
                'en' => trans('recruitment-applicant.decisions.stage_notice.'.$this->stage, [], 'en'),
                'ar' => trans('recruitment-applicant.decisions.stage_notice.'.$this->stage, [], 'ar'),
            ],
            'url' => $this->url,
        ];
    }
}
