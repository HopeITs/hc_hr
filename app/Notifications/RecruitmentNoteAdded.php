<?php

namespace App\Notifications;

use App\Models\RecruitmentRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Somebody added a note to a request (M3). Goes to the requester and the
 * approver the request is waiting on, never to the note's author.
 *
 * The note itself stays inside the system: the mail names the request and who
 * wrote, and links to it.
 */
class RecruitmentNoteAdded extends Notification
{
    use Queueable;

    public function __construct(
        public RecruitmentRequest $request,
        public string $authorName,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('recruitment-notes.mail.note_subject', ['number' => $this->request->request_number]))
            ->line(__('recruitment-notes.mail.note_line', [
                'number' => $this->request->request_number,
                'name' => $this->authorName,
            ]))
            ->action(__('recruitment-notes.mail.open'), $this->url());
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $number = $this->request->request_number;

        return [
            'title' => [
                'en' => 'A note on a recruitment request',
                'ar' => 'ملاحظة على طلب توظيف',
            ],
            'body' => [
                'en' => "{$this->authorName} added a note to request {$number}.",
                'ar' => "أضاف {$this->authorName} ملاحظة على الطلب {$number}.",
            ],
            'url' => $this->url(),
        ];
    }

    private function url(): string
    {
        return route('recruitment.requests.show', $this->request->getKey());
    }
}
