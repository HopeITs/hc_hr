<?php

namespace App\Notifications;

use App\Models\Employee;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * A copy, for information, of something that waited on a colleague while they
 * are on leave and named this person their alternative (CopyToLeaveCover).
 *
 * It carries the original's words and no link: the original page belongs to
 * the manager or HR, and the alternative decides nothing (decided 2026-12-02).
 */
class LeaveCoverCopy extends Notification
{
    use Queueable;

    /** @param array<string, mixed> $original the original's database payload */
    public function __construct(public Employee $absent, public array $original) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => [
                'en' => 'While '.$this->absent->nameForLocale('en').' is away: '.$this->text('title', 'en'),
                'ar' => 'خلال إجازة '.$this->absent->nameForLocale('ar').': '.$this->text('title', 'ar'),
            ],
            // The original speaks to the manager ("waiting on you"): say it was sent to them.
            'body' => [
                'en' => 'Sent to '.$this->absent->nameForLocale('en').': '.$this->text('body', 'en').' For your information: HR decides in their place.',
                'ar' => 'أُرسل إلى '.$this->absent->nameForLocale('ar').': '.$this->text('body', 'ar').' للعلم: القرار لـ HR خلال الإجازة.',
            ],
            'url' => null,
            'subject' => ['type' => 'leave_cover', 'id' => $this->absent->id, 'action' => null],
        ];
    }

    private function text(string $key, string $locale): string
    {
        $value = $this->original[$key] ?? '';

        return is_array($value) ? (string) ($value[$locale] ?? reset($value) ?: '') : (string) $value;
    }
}
