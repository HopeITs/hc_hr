<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class RecruitmentAutomaticSelectionNotice extends Notification
{
    public function __construct(
        private readonly string $outcome,
        private readonly string $url,
        private readonly string $names = '',
        // The tie-break round, for the tie outcomes (their text names it).
        private readonly ?int $round = null,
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
                'en' => trans('recruitment-automatic-selection.'.$this->outcome, $this->params(), 'en'),
                'ar' => trans('recruitment-automatic-selection.'.$this->outcome, $this->params(), 'ar'),
            ],
            'url' => $this->url,
        ] + ($this->round === null ? [] : ['round' => $this->round]);
    }

    /** @return array<string, string|int> */
    private function params(): array
    {
        return ['names' => $this->names, 'round' => $this->round ?? 1];
    }
}
