<?php

namespace App\Console\Commands;

use App\Services\NewColleagueWelcome;
use Illuminate\Console\Command;

/** Welcomes, on their first day, the new employees whose contract was saved before it started. */
class SendNewColleagueWelcomes extends Command
{
    protected $signature = 'employees:send-welcomes';

    protected $description = 'Tell colleagues about new employees whose first contract starts today';

    public function handle(NewColleagueWelcome $welcomes): int
    {
        $this->info('Welcomed '.$welcomes->sendDue().' new employee(s).');

        return self::SUCCESS;
    }
}
