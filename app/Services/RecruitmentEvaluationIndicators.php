<?php

namespace App\Services;

use App\Models\Position;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentEvaluationIndicator;
use App\Support\NoApplicationPosts;
use Illuminate\Database\Eloquent\Collection;

class RecruitmentEvaluationIndicators
{
    /** @return Collection<int, RecruitmentEvaluationIndicator> */
    public function forPosition(Position $position): Collection
    {
        $position->loadMissing('jobLevel');
        $scopes = ['general'];

        if (in_array((int) $position->jobLevel?->grade, config('recruitment.requester_job_level_grades'), true)) {
            $scopes[] = 'leadership';
        }

        if ($position->program_id === null && $position->department_id !== null) {
            $scopes[] = 'department';
        }

        // M5 defines the list and how titles compare (diacritics included).
        if (NoApplicationPosts::includes($position)) {
            $scopes[] = 'position_title';
        }

        return RecruitmentEvaluationIndicator::query()
            ->where('is_active', true)
            ->where(function ($query) use ($scopes, $position): void {
                $query->whereIn('scope', $scopes);

                if ($position->program_id !== null) {
                    $query->orWhere(fn ($programme) => $programme
                        ->where('scope', 'programme')
                        ->where('program_id', $position->program_id));
                }
            })
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, RecruitmentEvaluationIndicator> */
    public function forApplication(RecruitmentApplication $application): Collection
    {
        $application->loadMissing('vacancy.position');
        $position = $application->vacancy?->position;

        return $position === null ? new Collection : $this->forPosition($position);
    }
}
