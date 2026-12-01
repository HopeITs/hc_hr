<?php

namespace App\Notifications;

use App\Models\RecruitmentRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * A request was submitted in a city where nobody holds an active position in
 * the finance department, so no accountant could be told (M3). HR is asked to
 * fix the chart, the way MissingRecruitmentApprover asks about approvers.
 */
class RecruitmentAccountantMissing extends Notification
{
    use Queueable;

    public function __construct(public RecruitmentRequest $request) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $number = $this->request->request_number;

        return [
            'title' => [
                'en' => 'No accountant to inform',
                'ar' => 'لا يوجد محاسب لإعلامه',
            ],
            'body' => [
                'en' => "Nobody holds an active finance position in the city of request {$number}, so no accountant was told. Please check the positions.",
                'ar' => "لا أحد يشغل منصباً فعّالاً في القسم المالي في مدينة الطلب {$number}، فلم يُعلَم أي محاسب. يرجى مراجعة المناصب.",
            ],
            'url' => route('recruitment.requests.show', $this->request->getKey()),
        ];
    }
}
