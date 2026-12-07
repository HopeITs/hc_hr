<?php

namespace App\Notifications;

use App\Models\LeaveRequest;
use App\Notifications\Contracts\CopiedToLeaveCover;
use App\Services\ManagerAbsence;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class NewLeaveRequest extends Notification implements CopiedToLeaveCover
{
    use Queueable;

    /** @var list<array{employee_id: int, name: string, status: string, from: string, to: string}>|null read once per notice */
    private ?array $coverDuties = null;

    /**
     * Create a new notification instance.
     */
    public function __construct(public LeaveRequest $leaveRequest)
    {
        //
    }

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
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->line('The introduction to the notification.')
            ->action('Notification Action', url('/'))
            ->line('Thank you for using our application!');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $leaveRequest = $this->leaveRequest;
        $employee = $leaveRequest->leaveBalance->contract->employee;

        $leaveType = $leaveRequest->leaveBalance->leaveType;
        $employeeNameEn = $employee->nameForLocale('en');
        $employeeNameAr = $employee->nameForLocale('ar');

        return [
            'title' => [
                'en' => 'New Leave Request',
                'ar' => 'طلب إجازة جديد',
            ],

            'body' => [
                'en' => "{$leaveType->name_en} leave request from {$employeeNameEn}".$this->coverNote('en'),
                'ar' => "طلب إجازة ({$leaveType->name_ar}) من {$employeeNameAr}".$this->coverNote('ar'),
            ],

            // A direct manager may decide without the All leaves page
            // (DEC-05 revision 2): they open the request in the work inbox.
            'url' => $notifiable instanceof \App\Models\User && ! $notifiable->hasActivePermission('leaves.view-all')
                ? route('inbox', ['open' => "leave:{$leaveRequest->id}:decide"])
                : route('leaves.all', [
                    'leave' => $leaveRequest->id,
                    'mode' => 'decision',
                ]),
            'subject' => ['type' => 'leave_request', 'id' => $leaveRequest->id, 'action' => 'decide'],
        ];
    }

    /** The manager's own notice: their alternative gets a copy while they are on leave. */
    public function copiesToLeaveCover(object $notifiable): bool
    {
        return $notifiable instanceof \App\Models\User
            && $notifiable->employee_id !== null
            && app(\App\Services\LeaveDecisionAuthority::class)->directManagers($this->leaveRequest)->contains('id', $notifiable->employee_id)
            // Not a copy of their own request to the alternative who sent it.
            && app(ManagerAbsence::class)->coverFor($notifiable->profile)?->id !== (int) $this->leaveRequest->leaveBalance?->contract?->employee_id;
    }

    /**
     * The requester is the named alternative of someone away on these dates:
     * the decider is told, never refused (decided 2026-12-02).
     */
    private function coverNote(string $locale): string
    {
        $this->coverDuties ??= app(ManagerAbsence::class)->coverDuties($this->leaveRequest);

        if ($this->coverDuties === []) {
            return '';
        }

        return '. '.__('leaves.cover-duty.notice', [
            // Each language its own spelling of the names, never the one read first.
            'names' => \App\Models\Employee::query()->whereKey(collect($this->coverDuties)->pluck('employee_id')->unique()->all())
                ->get()->map(fn (\App\Models\Employee $e) => $e->nameForLocale($locale))->implode($locale === 'ar' ? '، ' : ', '),
        ], $locale);
    }
}
