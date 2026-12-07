<?php

namespace App\Notifications\Contracts;

/**
 * Work that waits on a person as a manager: while they are on an accepted
 * leave, the colleague they named as alternative gets a copy, for information
 * only (App\Listeners\CopyToLeaveCover). The decision stays with the manager,
 * or with HR on their behalf.
 *
 * Only work notices carry this. Anything about pay, security or the person
 * themselves is never copied to somebody else.
 */
interface CopiedToLeaveCover
{
    /** Is this copy for $notifiable's alternative? (e.g. the manager's notice, not HR's copy of it) */
    public function copiesToLeaveCover(object $notifiable): bool;
}
