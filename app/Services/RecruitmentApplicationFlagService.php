<?php

namespace App\Services;

use App\Models\RecruitmentApplication;
use App\Models\RecruitmentApplicationFlag;
use App\Models\User;
use App\Notifications\RecruitmentAssessmentChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RecruitmentApplicationFlagService
{
    public function __construct(
        private readonly ActivityLogger $activity,
        private readonly RecruitmentEvaluationIndicators $indicators,
    ) {}

    public function create(User $actor, RecruitmentApplication $application, string $type, string $key, string $note): RecruitmentApplicationFlag
    {
        Gate::forUser($actor)->authorize('tag', $application);

        $indicator = $this->indicators->forApplication($application)->firstWhere('key', $key);
        $note = trim($note);

        if ($indicator === null || ! in_array($type, RecruitmentApplicationFlag::types(), true)) {
            throw ValidationException::withMessages(['flagIndicator' => __('recruitment-evaluation-indicators.invalid')]);
        }

        if ($note === '') {
            throw ValidationException::withMessages(['flagNote' => __('recruitment-automatic-selection.assessment_source_required')]);
        }

        if (mb_strlen($note) > 1000) {
            throw ValidationException::withMessages(['flagNote' => __('recruitment-applicant.flags.note_length')]);
        }

        return DB::transaction(function () use ($actor, $application, $type, $indicator, $note): RecruitmentApplicationFlag {
            $flag = RecruitmentApplicationFlag::query()->create([
                'application_id' => $application->getKey(),
                'type' => $type,
                'category' => 'evaluation_indicator',
                'reason' => 'evaluation_indicator',
                'indicator_snapshot' => [
                    'key' => $indicator->key,
                    'label_en' => $indicator->label_en,
                    'label_ar' => $indicator->label_ar,
                    'scope' => $indicator->scope,
                ],
                'note' => $note !== '' ? $note : null,
                'created_by_user_id' => $actor->getKey(),
            ]);

            $this->activity->log('recruitment_flag.created', subject: $application, causer: $actor, properties: [
                'flag_id' => $flag->getKey(), 'type' => $type, 'indicator' => $indicator->key,
            ], logName: 'recruitment-flags');

            $before = $application->status;
            DB::afterCommit(function () use ($application, $actor, $before, $note, $flag): void {
                app(RecruitmentAutomaticSelectionService::class)->checkAfterFlag($application, $actor);
                RecruitmentAssessmentChanged::sendToReviewers($actor, $application, 'flag_added', $before, $note, $flag->indicator_snapshot);
            });

            return $flag;
        });
    }

    public function discard(User $actor, RecruitmentApplicationFlag $flag): void
    {
        Gate::forUser($actor)->authorize('tag', $flag->application);

        DB::transaction(function () use ($actor, $flag): void {
            $flag->delete();
            $this->activity->log('recruitment_flag.discarded', subject: $flag->application, causer: $actor, properties: [
                'flag_id' => $flag->getKey(), 'type' => $flag->type, 'category' => $flag->category, 'reason' => $flag->reason,
            ], logName: 'recruitment-flags');
        });
    }
}
