<?php

namespace App\Listeners;

use App\Models\User;
use App\Notifications\Contracts\CopiedToLeaveCover;
use App\Notifications\LeaveCoverCopy;
use App\Services\ManagerAbsence;
use Illuminate\Notifications\Events\NotificationSending;
use Throwable;

/**
 * Work that waits on a manager who is on leave reaches the alternative they
 * named too, as a copy for information (decided 2026-12-02). Only notices
 * marked CopiedToLeaveCover travel, once each (on the database channel).
 *
 * The handler is copy(), not handle(): Laravel discovers handle*() methods in
 * app/Listeners on its own, and AppServiceProvider registers this one
 * explicitly, so a handle() would run twice.
 */
class CopyToLeaveCover
{
    public function __construct(private ManagerAbsence $absence) {}

    /** Never cancels the original: always null. */
    public function copy(NotificationSending $event): ?bool
    {
        $notification = $event->notification;
        $user = $event->notifiable;

        if ($event->channel !== 'database'
            || ! $notification instanceof CopiedToLeaveCover
            || ! $user instanceof User
            || $user->profile === null) {
            return null;
        }

        try {
            if (! $notification->copiesToLeaveCover($user)) {
                return null;
            }

            $cover = $this->absence->coverFor($user->profile)?->account;

            if ($cover !== null && $cover->id !== $user->id) {
                $original = method_exists($notification, 'toDatabase')
                    ? $notification->toDatabase($user)
                    : $notification->toArray($user);

                $cover->notify(new LeaveCoverCopy($user->profile, is_array($original) ? $original : []));
            }
        } catch (Throwable $e) {
            // A copy must never cost the manager the original.
            report($e);
        }

        return null;
    }
}
