<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class RecruitmentAutomaticSelectionNotice extends Notification
{
    public function __construct(
        private readonly string $outcome,
        private readonly string $url,
        private readonly string $names = '',
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => [
                'en' => trans('recruitment-automatic-selection.title', [], 'en'),
                'ar' => trans('recruitment-automatic-selection.title', [], 'ar'),
            ],
            'body' => [
                'en' => trans('recruitment-automatic-selection.'.$this->outcome, ['names' => $this->names], 'en'),
                'ar' => trans('recruitment-automatic-selection.'.$this->outcome, ['names' => $this->names], 'ar'),
            ],
            'url' => $this->url,
        ];
    }
}
