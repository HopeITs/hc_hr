<?php

namespace App\Services;

use App\Enums\RecruitmentInterviewStatus as Status;
use App\Models\RecruitmentInterview;
use App\Models\User;
use App\Models\Vacancy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * M7: when automatic selection writes a tie, every tied application gets one
 * draft interview for that round — status AwaitingScheduling, no date, no
 * place, no panel, and nothing sent to anyone. HR schedules it later through
 * RecruitmentInterviewSchedulingService::scheduleDraft(), and only then do
 * the invitations go out.
 *
 * Called from RecruitmentAutomaticSelectionService::run(), inside its
 * transaction, after it locked every application of the vacancy and the
 * vacancy itself: numbering and the exists-check are safe under those locks.
 * The unique key (application_id, tie_break_after_interview_id) is the
 * backstop for any path that does not hold them.
 *
 * The application's status is not touched: a draft is not open, so the
 * candidate stays Interviewed / Finalist and M7's eligibility is unchanged.
 * A draft's id is above the round's baseline, so it counts as that round's
 * interview — and as it is never Completed, it keeps the round pending until
 * HR schedules it and it is held.
 */
class RecruitmentTieBreakInterviewService
{
    public function __construct(private readonly ActivityLogger $activity) {}

    /**
     * @param  array{seats?: int, round?: int, candidates?: array<int|string, int|null>}  $tie  the tie as written to the vacancy
     * @return Collection<int, RecruitmentInterview> the drafts created now (none for a candidate that already has one)
     */
    public function createDrafts(Vacancy $vacancy, array $tie, User $actor): Collection
    {
        $round = (int) ($tie['round'] ?? 1);
        $created = collect();

        foreach ((array) ($tie['candidates'] ?? []) as $applicationId => $baselineId) {
            $applicationId = (int) $applicationId;
            if ($baselineId === null) {
                continue;
            }

            $exists = RecruitmentInterview::query()
                ->where('application_id', $applicationId)
                ->where('tie_break_after_interview_id', $baselineId)
                ->exists();
            if ($exists) {
                continue;
            }

            try {
                $draft = RecruitmentInterview::query()->forceCreate([
                    'application_id' => $applicationId,
                    'interview_number' => RecruitmentInterview::nextNumberFor($applicationId),
                    'interview_type' => null,
                    'objective' => null,
                    'status' => Status::AwaitingScheduling,
                    'scheduled_at' => null,
                    'ends_at' => null,
                    'timezone' => null,
                    'location_type' => null,
                    'location_value' => null,
                    'meeting_url' => null,
                    'slot_set_at' => null,
                    'tie_break_round' => $round,
                    'tie_break_after_interview_id' => (int) $baselineId,
                    'created_by_user_id' => $actor->getKey(),
                    'updated_by_user_id' => $actor->getKey(),
                ]);
            } catch (UniqueConstraintViolationException $exception) {
                // Only the tie-break key means "already created"; a clash on the
                // interview number (or anything else) is a real error.
                if (! $this->isTieBreakKey($exception)) {
                    throw $exception;
                }

                continue;
            }

            $this->activity->log(
                'recruitment_interview.drafted',
                subject: $draft,
                causer: $actor,
                properties: [
                    'application_id' => $applicationId,
                    'vacancy_id' => $vacancy->getKey(),
                    'interview_number' => $draft->interview_number,
                    'tie_break_round' => $round,
                    'tie_break_after_interview_id' => (int) $baselineId,
                    'role' => $actor->myRole(),
                ],
                logName: RecruitmentInterviewSchedulingService::AUDIT_LOG,
            );

            $created->push($draft);
        }

        return $created;
    }

    private function isTieBreakKey(UniqueConstraintViolationException $exception): bool
    {
        $message = $exception->getMessage();

        // MySQL names the index; SQLite names the columns.
        return str_contains($message, 'ri_tie_break_uq')
            || str_contains($message, 'tie_break_after_interview_id');
    }
}
