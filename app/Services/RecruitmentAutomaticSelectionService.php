<?php

namespace App\Services;

use App\Enums\RecruitmentApplicationStatus as ApplicationStatus;
use App\Enums\RecruitmentInterviewStatus as InterviewStatus;
use App\Enums\WorkflowStepKey;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentInterview;
use App\Models\User;
use App\Models\Vacancy;
use App\Notifications\RecruitmentAutomaticSelectionNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RecruitmentAutomaticSelectionService
{
    public function __construct(
        private readonly RecruitmentApplicationStatusService $statuses,
        private readonly RecruitmentInterviewEvaluationService $evaluations,
        private readonly RecruitmentApproverResolver $approvers,
    ) {}

    public function check(RecruitmentInterview $interview, User $actor, bool $revised = false): void
    {
        $application = $interview->application;
        if ($application?->vacancy_id === null) {
            return;
        }

        DB::transaction(function () use ($application, $actor, $revised): void {
            // Match the offer and hiring services' application-before-vacancy lock order.
            $applications = RecruitmentApplication::query()->where('vacancy_id', $application->vacancy_id)
                ->orderBy('id')->lockForUpdate()->get();
            $vacancy = Vacancy::query()->lockForUpdate()->find($application->vacancy_id);
            if ($vacancy === null) {
                return;
            }

            if ($vacancy->automatic_selection_decided_at !== null && $revised) {
                if ($vacancy->applications()->whereHas('decisions', fn ($query) => $query
                    ->where('reason_code', RecruitmentApplicationStatusService::REASON_AUTOMATIC_SELECTION))->exists()) {
                    $this->notify($application, 'revised');
                }
            }

            $tieRound = $vacancy->automatic_selection_tie;
            $tie = $tieRound['candidates'] ?? null;
            if (($vacancy->automatic_selection_decided_at !== null && $tie === null)
                || $vacancy->status !== Vacancy::OPEN || $vacancy->closed_at !== null) {
                return;
            }

            $interviews = RecruitmentInterview::query()
                ->whereIn('application_id', $applications->modelKeys())
                ->with(['requiredParticipants', 'currentParticipants', 'evaluations' => fn ($query) => $query->active()])
                ->orderBy('id')->lockForUpdate()->get();

            if ($tie !== null) {
                $interviews = $interviews->filter(fn (RecruitmentInterview $item): bool => isset($tie[$item->application_id])
                    && $item->id > $tie[$item->application_id]);
            }

            if ($interviews->contains(fn (RecruitmentInterview $item): bool => InterviewStatus::isOpen($item->status))) {
                return;
            }

            $completed = $interviews->where('status', InterviewStatus::Completed);
            $eligibleApplications = $applications->load('applicant')
                ->whereIn('status', [ApplicationStatus::Interviewed, ApplicationStatus::Finalist])
                ->filter(fn (RecruitmentApplication $candidate): bool => $candidate->applicant?->anonymized_at === null);

            if ($tie !== null) {
                $eligibleApplications = $eligibleApplications->whereIn('id', array_keys($tie));
                $panelRoles = (array) config('recruitment.evaluations.reviewer_roles', []);
                $completed = $completed->filter(fn (RecruitmentInterview $item): bool => $item->currentParticipants
                    ->whereIn('role', $panelRoles)->count() >= 2)
                    ->groupBy('application_id')->map(fn ($rounds) => $rounds->first());
                $noShows = $interviews->where('status', InterviewStatus::NoShow)->pluck('application_id');
                if ($eligibleApplications->pluck('id')->diff($completed->pluck('application_id'))->diff($noShows)->isNotEmpty()) {
                    return;
                }
            }

            foreach ($completed as $item) {
                $submitted = $item->evaluations->pluck('reviewer_user_id');
                $required = $item->requiredParticipants->pluck('attendee_user_id');
                if ($tie !== null || $required->isEmpty()) {
                    $required = $item->currentParticipants
                        ->whereIn('role', (array) config('recruitment.evaluations.reviewer_roles', []))
                        ->pluck('user_id');
                }

                if ($required->diff($submitted)->isNotEmpty()) {
                    return;
                }
            }

            $reserved = $applications->whereIn('status', [
                ApplicationStatus::Selected, ApplicationStatus::OfferSent, ApplicationStatus::OfferAccepted,
            ])->count();
            $seats = $vacancy->needed_count - $vacancy->filled_count - $reserved;
            if ($tie !== null) {
                $seats = min($seats, $tieRound['seats']);
            }
            $candidates = $eligibleApplications->whereIn('id', $completed->pluck('application_id'))
                ->map(fn (RecruitmentApplication $candidate): array => [
                    'application' => $candidate,
                    'totals' => $tie === null ? $this->evaluations->indicatorTotals($candidate)
                        : $this->roundTotals($completed->get($candidate->id)),
                ]);

            if ($seats < 1 || ($tie === null && ! $candidates->contains(fn (array $candidate): bool => $candidate['totals']['green_count'] > 0
                || $candidate['totals']['red_count'] > 0))) {
                return;
            }

            $eligible = $candidates->filter(fn (array $candidate): bool => ! $candidate['totals']['red_in_general']
                && ($tie === null || $candidate['totals']['green_count'] + $candidate['totals']['red_count'] > 0))
                ->map(fn (array $candidate): array => $candidate + [
                    'score' => $candidate['totals']['green_count'] / ($candidate['totals']['reviewer_count'] ?? 1),
                ])->sortByDesc('score')->values();
            $winners = $eligible->take($seats);
            $tied = collect();
            if ($eligible->count() > $seats && $eligible[$seats - 1]['score'] == $eligible[$seats]['score']) {
                $cut = $eligible[$seats]['score'];
                $winners = $eligible->where('score', '>', $cut);
                $tied = $eligible->where('score', $cut)->pluck('application');
            }

            $vacancy->forceFill([
                'automatic_selection_decided_at' => $vacancy->automatic_selection_decided_at ?? now(),
                'automatic_selection_tie' => $tied->isNotEmpty()
                    ? [
                        'seats' => $seats - $winners->count(),
                        'candidates' => $tied->mapWithKeys(fn (RecruitmentApplication $candidate): array => [
                            $candidate->id => $interviews->where('application_id', $candidate->id)->max('id'),
                        ])->all(),
                    ]
                    : null,
            ])->save();
            foreach ($winners as $winner) {
                $this->statuses->applyAutomaticSelection($actor, $winner['application'], $winner['totals']);
                $this->notify($winner['application'], 'selected', vacancy: $vacancy);
            }

            if ($tied->isNotEmpty()) {
                $this->notify($tied->first(), $tie === null ? 'tie' : 'tie_unresolved', $tied->pluck('applicant.full_name')->implode(', '));
            } elseif ($eligible->isEmpty()) {
                $this->notify($candidates->first()['application'] ?? $application, $tie === null ? 'ineligible' : 'round_ineligible');
            }
        }, attempts: 3);
    }

    /** @return array{green_count: int, red_count: int, red_in_general: bool, reviewer_count: int} */
    private function roundTotals(RecruitmentInterview $interview): array
    {
        $panel = $interview->currentParticipants
            ->whereIn('role', (array) config('recruitment.evaluations.reviewer_roles', []))
            ->pluck('user_id');
        $marks = $interview->evaluations->whereIn('reviewer_user_id', $panel)
            ->flatMap(fn ($evaluation): array => array_values($evaluation->indicator_answers ?? []));

        return [
            'green_count' => $marks->where('mark', 'green')->count(),
            'red_count' => $marks->where('mark', 'red')->count(),
            'red_in_general' => $marks->where('mark', 'red')->where('scope', 'general')->isNotEmpty(),
            'reviewer_count' => $panel->count(),
        ];
    }

    private function notify(RecruitmentApplication $application, string $outcome, string $names = '', ?Vacancy $vacancy = null): void
    {
        $url = route('recruitment.applicants.show', ['applicantId' => $application->applicant_id]).'#application-'.$application->id;
        $notice = new RecruitmentAutomaticSelectionNotice($outcome, $url, $names);
        $recipients = User::query()->whereHas('roles', fn ($query) => $query->where('name', 'like', 'HR-%'))
            ->get()->filter(fn (User $user): bool => $user->activeRoleIs('HR')
                && RecruitmentInterviewSchedulingService::isActiveUser($user)
                && Gate::forUser($user)->allows('view', $application)
                && Gate::forUser($user)->allows('changeStatus', $application));

        $request = $vacancy?->createdFromRequest;
        $requester = $request?->actualRequester ?? $request?->requester;
        if ($requester !== null) {
            $managers = $this->approvers->confirmationCandidates($requester, WorkflowStepKey::ManagerApproval);
            if ($managers->count() === 1 && ! $recipients->contains($managers->first())) {
                $recipients->push($managers->first());
            }
        }

        foreach ($recipients as $recipient) {
            $recipient->notify(clone $notice);
        }
    }
}
