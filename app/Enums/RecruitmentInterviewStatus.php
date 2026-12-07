<?php

namespace App\Enums;

/**
 * Where an interview stands (Phase 2 Task 7).
 *
 * Scheduled and Rescheduled are the two open states: the interview is still
 * going to happen, reminders go out, and it can be moved or cancelled.
 * AwaitingScheduling is an M7 tie-break draft: created by automatic
 * selection with no slot, place or panel, and nothing sent. It is not open —
 * no reminder, no slot clash, it does not hold the application in
 * InterviewScheduled — and it can only be scheduled or cancelled.
 * Cancelled, Completed and NoShow are final — an interview is never deleted,
 * and one that ended is never reopened; a new interview is scheduled instead.
 */
final class RecruitmentInterviewStatus
{
    public const Scheduled = 'scheduled';

    public const Rescheduled = 'rescheduled';

    public const Cancelled = 'cancelled';

    public const Completed = 'completed';

    public const NoShow = 'no_show';

    public const AwaitingScheduling = 'awaiting_scheduling';

    /** @var array<string, array<int, string>> */
    private const TRANSITIONS = [
        self::AwaitingScheduling => [self::Scheduled, self::Cancelled],
        self::Scheduled => [self::Rescheduled, self::Cancelled, self::Completed, self::NoShow],
        self::Rescheduled => [self::Rescheduled, self::Cancelled, self::Completed, self::NoShow],
    ];

    /** @return array<int, string> */
    public static function values(): array
    {
        return [self::AwaitingScheduling, self::Scheduled, self::Rescheduled, self::Cancelled, self::Completed, self::NoShow];
    }

    /** @return array<int, string> */
    public static function open(): array
    {
        return [self::Scheduled, self::Rescheduled];
    }

    public static function isOpen(?string $status): bool
    {
        return in_array($status, self::open(), true);
    }

    public static function canMove(?string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /**
     * Tailwind classes for the status badge. Brand colours only: the two
     * open states carry the red (Rescheduled as an outline, so the pair
     * stays apart), and the final states step down the greys.
     */
    public static function classes(?string $status): string
    {
        return match ($status) {
            self::Scheduled => 'bg-primary text-white',
            self::Rescheduled => 'bg-white text-primary ring-1 ring-inset ring-primary',
            self::AwaitingScheduling => 'bg-card text-ink-2 ring-1 ring-inset ring-line',
            self::Completed => 'bg-secondary-dark text-white',
            self::NoShow => 'bg-neutral-100 text-secondary-dark',
            default => 'bg-neutral-100 text-secondary-medium',
        };
    }

    /** The same scheme as classes(), for a status dot or round marker. */
    public static function dotClasses(?string $status): string
    {
        return match ($status) {
            self::Scheduled => 'bg-primary',
            self::Rescheduled => 'bg-white ring-2 ring-inset ring-primary',
            self::AwaitingScheduling => 'bg-card ring-2 ring-inset ring-line',
            self::Completed => 'bg-secondary-dark',
            self::NoShow => 'bg-secondary-light',
            default => 'bg-secondary-soft',
        };
    }
}
