<?php

namespace App\Notifications;

use App\Models\Employee;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * A colleague who shares their "About me" added an interest the recipient
 * also has. Sent only to people who switched "tell me about matches" on, by
 * AboutMeMatchNotifier, and at most one a day each.
 */
class InterestMatched extends Notification
{
    use Queueable;

    /**
     * @param  array<int, int>  $interestIds  the interests in common, newly added by $employee
     * @param  array{en: string, ar: string}  $labels  their names, already in both languages
     */
    public function __construct(public Employee $employee, public array $interestIds, public array $labels) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $name = ['en' => $this->employee->nameForLocale('en'), 'ar' => $this->employee->nameForLocale('ar')];

        return [
            'title' => [
                'en' => __('about-me.notify.title', ['name' => $name['en']], 'en'),
                'ar' => __('about-me.notify.title', ['name' => $name['ar']], 'ar'),
            ],
            'body' => [
                'en' => __('about-me.notify.body', ['interests' => $this->labels['en']], 'en'),
                'ar' => __('about-me.notify.body', ['interests' => $this->labels['ar']], 'ar'),
            ],
            'url' => route('employees.show', $this->employee->username),
            'subject' => ['type' => 'employee_about_me', 'id' => $this->employee->id, 'action' => null],
        ];
    }
}
