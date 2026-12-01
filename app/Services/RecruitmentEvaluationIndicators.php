<?php

namespace App\Services;

use App\Models\Position;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentEvaluationIndicator;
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

        $titles = array_map(
            $this->normalizeTitle(...),
            config('recruitment.no_application_position_titles', ['Center Keeper', 'مدبرة مركز']),
        );

        if (array_intersect($titles, [
            $this->normalizeTitle($position->title_en),
            $this->normalizeTitle($position->title_ar),
        ]) !== []) {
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

    private function normalizeTitle(?string $title): string
    {
        return mb_strtolower(trim((string) $title));
    }
}
