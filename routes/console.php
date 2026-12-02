<?php

use App\Console\Commands\ApplyContractAmendments;
use App\Console\Commands\ApplyDueRecruitmentRequests;
use App\Console\Commands\AutoShortlistRecruitmentCampaigns;
use App\Console\Commands\CheckContractAmendments;
use App\Console\Commands\DeactivateContract;
use App\Console\Commands\DeactivateDepartedEmployees;
use App\Console\Commands\DispatchDueNotifications;
use App\Console\Commands\EnsureNextBoardMeeting;
use App\Console\Commands\ExpireRecruitmentJobOffers;
use App\Console\Commands\NotifyBirthdayConflicts;
use App\Console\Commands\NotifyCriticalPositions;
use App\Console\Commands\ProcessContractAutoRenewals;
use App\Console\Commands\PrunePushData;
use App\Console\Commands\PruneTaskAttempts;
use App\Console\Commands\QueueMailListStarters;
use App\Console\Commands\RedispatchRecruitmentRejectionNotices;
use App\Console\Commands\RemindMissingLeavingReasons;
use App\Console\Commands\ScanRecruitmentFiles;
use App\Console\Commands\SendAttendanceReminders;
use App\Console\Commands\SendBoardMeetingReminders;
use App\Console\Commands\SendContractExpirationWarnings;
use App\Console\Commands\SendLeaveDecisionReminders;
use App\Console\Commands\SendLeaveReviewDigest;
use App\Console\Commands\SendOrientationReminders;
use App\Console\Commands\SendRecruitmentInterviewReminders;
use App\Console\Commands\StartProbationReviews;
use App\Console\Commands\SweepRecruitmentRetention;
use App\Console\Commands\SyncRecruitmentCampaignStates;
use App\Console\Commands\TrackRenewalJourneys;
use App\Models\InAppFeedback;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Trials entering their last third get a review before tonight's contract sweeps (21:25, 21:30, 21:35).
Schedule::command(StartProbationReviews::class)->dailyAt('21:20');
// People who left over a month ago with no termination reason: HR of the city, once a month.
Schedule::command(RemindMissingLeavingReasons::class)->monthlyOn(1, '08:30');
// Critical positions with no holder: HR of the city and the direct manager (once per episode).
Schedule::command(NotifyCriticalPositions::class)->dailyAt('07:40')->withoutOverlapping();
// Before deactivation and auto-renewal, so a renewal inherits the amended terms.
Schedule::command(ApplyContractAmendments::class)->dailyAt('21:25');
// Weekly: an amendment deleted outside the app leaves the history broken; this logs it.
Schedule::command(CheckContractAmendments::class)->weeklyOn(0, '06:00');
// Weekly: a bulk import or raw query can leave a seat counter off or a position over max_emp; this logs it (exits 1).
Schedule::command('positions:recount-seats', ['--check' => true])->weeklyOn(0, '06:05')->withoutOverlapping();
Schedule::command(DeactivateContract::class)->dailyAt('21:30');
Schedule::command(SendContractExpirationWarnings::class)->dailyAt('08:00');
// DEC-05 revision 2 (G-C-1): one reminder per pending leave request.
Schedule::command(SendLeaveDecisionReminders::class)->dailyAt('08:05');
// T3: Sunday morning, city HR hears how many decisions still wait for "Seen by HR" and the oldest's age.
Schedule::command(SendLeaveReviewDigest::class)->weeklyOn(0, '08:10');
// Attendance: in the first days of a month, remind managers to approve and HR to lock last month.
Schedule::command(SendAttendanceReminders::class)->dailyAt('08:15');
// Board: the next meeting is opened at its usual slot, and the board is reminded the day before (once).
// Every meeting day, after the meeting: announce the next one ("next Thursday at 12"). The daily run is the safety net.
Schedule::command(EnsureNextBoardMeeting::class)->weeklyOn((int) config('board.weekday', 4), (string) config('board.announce_time', '14:00'));
Schedule::command(EnsureNextBoardMeeting::class)->dailyAt('07:30');
Schedule::command(SendBoardMeetingReminders::class)->dailyAt('08:18');
// D4-I: one reminder to city HR per overdue orientation session.
Schedule::command(SendOrientationReminders::class)->dailyAt('08:10');
// Track 7: weekly reminders to the owner of an overdue account, electronics, card or manager-session step.
Schedule::command(App\Console\Commands\SendOnboardingStepReminders::class)->dailyAt('08:12');
// A recruitment hire's account opens on the morning their contract starts, with a temporary password for HR to hand over.
Schedule::command(App\Console\Commands\OpenHireAccounts::class)->dailyAt('07:00')->withoutOverlapping();
// P6: "welcome X to the team" goes to the department on the first day, not when the contract is saved.
Schedule::command(App\Console\Commands\SendNewColleagueWelcomes::class)->dailyAt('08:14');
// People whose contract just started join the mail lists their rules match (pending, for the control panel).
Schedule::command(QueueMailListStarters::class)->dailyAt('08:20');
// Meeting 19/11 (track 3): a birthday on a weekend or holiday in the coming days asks the volunteer, once, to pick another day.
Schedule::command(NotifyBirthdayConflicts::class)->dailyAt('08:25');
// R2-2: the renewal is made on the source's last night, dated the next day, so
// it is running when its first day begins; deactivate:contract closes the source
// the following night. A contract ending 31 December is renewed on 31 December.
Schedule::command(ProcessContractAutoRenewals::class)->dailyAt('21:35');
// Renewal journey: start at 30 days before the end, settle after tonight's renewals.
Schedule::command(TrackRenewalJourneys::class)->dailyAt('21:45');
// DEC-09 increment 2: after the contract sweep and the auto-renewals, so a
// contract that just rolled over already has its successor. Deactivates a
// volunteer whose last contract ended config('journeys.exit_grace_days') ago,
// and warns city HR once when it ends.
Schedule::command(DeactivateDepartedEmployees::class)->dailyAt('21:50')->withoutOverlapping();
// After the contract runs: the employee and manager roles follow the org chart, and raised
// roles without a running contract are suspended (OrgRoleSync, decided 2026-11-24).
Schedule::command(App\Console\Commands\SyncOrgRoles::class)->dailyAt('21:55')->withoutOverlapping();
// Last of the evening runs: people, contracts, roles and positions that still
// disagree are logged and HR Syria is told when the list changed (T8).
Schedule::command(App\Console\Commands\CheckEmployeeIntegrity::class, ['--check' => true])->dailyAt('22:00')->withoutOverlapping();
// The weekly deactivate:employee sweep is no longer scheduled (product owner,
// 2026-10-30): it deactivated anyone without a *currently* active contract,
// cutting the exit grace period short and stopping people whose contract
// starts later. employees:deactivate-departed (21:50) is the one automatic
// deactivation now. The command stays available to run by hand.
// Early, so a reduction effective today is carried out before the contract
// sweeps that read `exist_emp` run in the evening.
Schedule::command(ApplyDueRecruitmentRequests::class)->dailyAt('00:30');
// Keep scheduled starts and ends reflected in the stored campaign status.
// Public access still rechecks the clock on every request.
Schedule::command(SyncRecruitmentCampaignStates::class)->everyMinute()->withoutOverlapping();
// M4: closed and expired campaigns shortlist their best-matching CVs; this
// retries the ones still waiting for CVs to be read (24 h at most).
Schedule::command(AutoShortlistRecruitmentCampaigns::class)->everyFifteenMinutes()->withoutOverlapping();
// Safety net for the antivirus: anything still in quarantine (a queue that
// was down, clamd unreachable through every retry) is queued again.
Schedule::command(ScanRecruitmentFiles::class)->everyFifteenMinutes()->withoutOverlapping();
// Phase 2 Task 7: candidate interview reminders (offsets in
// config/recruitment.php), plus a retry for interview emails a down queue held.
Schedule::command(SendRecruitmentInterviewReminders::class)->everyFiveMinutes()->withoutOverlapping();
// Phase 2 Task 9: job offers past their answer date expire (the vacancy is left as it is).
Schedule::command(ExpireRecruitmentJobOffers::class)->everyFifteenMinutes()->withoutOverlapping();
// Rejection emails committed as queued whose job never reached the queue.
Schedule::command(RedispatchRecruitmentRejectionNotices::class)->everyFiveMinutes()->withoutOverlapping();
// Phase 2 Task 11: keep applicant retention dates current and carry out
// erasure requests. Automatic time-based anonymization stays off until
// RECRUITMENT_RETENTION_ENFORCE is set (config/recruitment-privacy.php).
Schedule::command(SweepRecruitmentRetention::class)->dailyAt('02:15')->withoutOverlapping();
// X2-I / DEC-10: task-attempt telemetry is deleted after 90 days.
Schedule::command(PruneTaskAttempts::class)->dailyAt('03:10');
// D3 / DEC-08: in-app feedback is deleted after one year (InAppFeedback::prunable()).
Schedule::command('model:prune', ['--model' => [InAppFeedback::class]])->dailyAt('03:20');
// Notification preferences: push / email held back by quiet hours, working days or a digest.
Schedule::command(DispatchDueNotifications::class)->everyMinute()->withoutOverlapping();
// Expired or long-unseen push devices, and outbox rows finished over 30 days ago.
Schedule::command(PrunePushData::class)->dailyAt('03:30');
Schedule::call(function () {
    Log::info('الكرون جوب يعمل بنجاح!');
})->daily();
// The queue worker, for hosting without Supervisor: every minute a worker
// drains the queue and exits. Last in the file so the commands above are
// never held up behind it. The lock outlives the slowest job
// (AnalyzeRecruitmentCv, 300s timeout), so two workers never overlap.
Schedule::command('queue:work --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping(10);
