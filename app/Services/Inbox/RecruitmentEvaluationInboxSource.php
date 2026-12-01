<?php

namespace App\Services\Inbox;

use App\Enums\RecruitmentInterviewStatus;
use App\Models\RecruitmentInterview;
use App\Models\User;
use App\Services\RecruitmentInterviewSchedulingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class RecruitmentEvaluationInboxSource
{
    public function visibleTo(User $user): bool
    {
        return RecruitmentInterviewSchedulingService::isActiveUser($user)
            && $this->pending($user)->exists();
    }

    /** @return array{0: Collection<int, array<string, mixed>>, 1: int} */
    public function collect(User $user, int $limit): array
    {
        if (! RecruitmentInterviewSchedulingService::isActiveUser($user)) {
            return [collect(), 0];
        }

        $query = $this->pending($user);
        $rows = (clone $query)->with('application.applicant')
            ->orderBy('outcome_recorded_at')->orderBy('id')->limit($limit)->get()
            ->map(function (RecruitmentInterview $interview) use ($user): array {
                $label = __('recruitment-applicant.evaluations.needed');
                $candidate = $interview->application?->applicant?->full_name ?? $label;

                return [
                    'key' => "recruitment-evaluation:{$interview->id}:journey",
                    'source' => 'recruitment-evaluation',
                    'action' => 'journey',
                    'id' => $interview->id,
                    'subject' => $user->profile,
                    'label' => $label,
                    'item' => $candidate,
                    'steps' => [['key' => 'evaluation', 'label' => $candidate, 'state' => JourneyInboxSource::STATE_TODO]],
                    'open_label' => __('recruitment-applicant.evaluations.open'),
                    'url' => route('recruitment.interviews.show', ['interviewId' => $interview->id]).'#my-evaluation',
                    'city' => null,
                    'waiting_since' => $interview->outcome_recorded_at ?? $interview->scheduled_at,
                    'due' => null,
                    'late' => false,
                    'urgent' => false,
                    'version' => null,
                    'bulk' => false,
                ];
            });

        return [$rows, $query->count()];
    }

    private function pending(User $user): Builder
    {
        $cutoff = config('recruitment.evaluations.auto_close_days');

        return RecruitmentInterview::query()
            ->where('status', RecruitmentInterviewStatus::Completed)
            ->whereNull('evaluations_closed_at')
            ->when($cutoff !== null, fn (Builder $query) => $query->where(fn (Builder $open) => $open->whereNull('outcome_recorded_at')->orWhere('outcome_recorded_at', '>=', now()->subDays((int) $cutoff))))
            ->whereHas('currentParticipants', fn (Builder $participants) => $participants
                ->where('user_id', $user->getKey())
                ->whereIn('role', (array) config('recruitment.evaluations.reviewer_roles', [])))
            ->whereDoesntHave('evaluations', fn (Builder $evaluations) => $evaluations->where('reviewer_user_id', $user->getKey()));
    }
}
