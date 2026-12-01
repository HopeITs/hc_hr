<?php

namespace App\Notifications;

use App\Models\RecruitmentRequest;
use App\Models\RecruitmentRequestNotifiedParty;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A request was submitted (or resubmitted) in a city whose accounts, or HR
 * Syria, should know about it (M3). For information only: nothing waits on
 * the reader, who may open the request and add a note but decides nothing.
 *
 * Like RecruitmentApprovalAwaiting, the mail carries the request number and a
 * link and nothing else; sent synchronously through RecruitmentNotifiedParties,
 * which catches and logs.
 */
class RecruitmentRequestForInformation extends Notification
{
    use Queueable;

    public function __construct(
        public RecruitmentRequest $request,
        public string $party = RecruitmentRequestNotifiedParty::ACCOUNTANT,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('recruitment-notes.mail.information_subject', ['number' => $this->request->request_number]))
            ->line(__('recruitment-notes.mail.information_line', ['number' => $this->request->request_number]))
            ->action(__('recruitment-notes.mail.open'), $this->url())
            ->line(__('recruitment-notes.mail.information_only'));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $number = $this->request->request_number;

        return [
            'title' => [
                'en' => 'A recruitment request for your information',
                'ar' => 'طلب توظيف للاطّلاع',
            ],
            'body' => [
                'en' => "Request {$number} was submitted. Nothing waits on you; you may read it and add a note.",
                'ar' => "أُرسل الطلب {$number}. لا يُنتظر منك قرار، ويمكنك الاطّلاع عليه وإضافة ملاحظة.",
            ],
            'party' => $this->party,
            'url' => $this->url(),
        ];
    }

    private function url(): string
    {
        return route('recruitment.requests.show', $this->request->getKey());
    }
}
