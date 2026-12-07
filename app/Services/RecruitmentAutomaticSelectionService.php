<?php

namespace App\Services;

use App\Enums\RecruitmentApplicationStatus as ApplicationStatus;
use App\Enums\RecruitmentInterviewStatus as InterviewStatus;
use App\Enums\WorkflowStepKey;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentApplicationDecision;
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
        private readonly RecruitmentTieBreakInterviewService $tieBreaks,
    ) {}

    public function check(RecruitmentInterview $interview, User $actor, bool $revised = false): void
    {
        $application = $interview->application;
        if ($application?->vacancy_id === null) {
            return;
        }

        $this->run($application, $actor, $revised);
    }

    public function withdrawAndReplace(RecruitmentApplication $application, User $actor, string $reason): ?string
    {
        $outcome = $this->run($application, $actor, withdrawalReason: $reason);

        if ($outcome === 'replacement_pending_tie') {
            $round = Vacancy::query()->whereKey($application->vacancy_id)->first()?->automatic_selection_tie['round'] ?? 1;
            $this->notify($application, $outcome, round: (int) $round);
        }

        return $outcome;
    }

    /**
     * HR closed a refused offer (offer rejected -> rejected): the seat the
     * candidate held is free again, so one replacement is chosen for it by the
     * same rule, or HR is told why not. The closing decision is stamped once
     * handled, so a second call changes nothing.
     */
    public function replaceAfterRefusal(RecruitmentApplicationDecision $closing, User $actor): ?string
    {
        $application = $closing->application;
        if ($closing->from_status !== ApplicationStatus::OfferRejected || $closing->to_status !== ApplicationStatus::Rejected
            || $application?->vacancy_id === null || $closing->replacement_handled_at !== null) {
            return null;
        }

        $outcome = $this->run($application, $actor, refusal: $closing);

        if ($outcome === 'refusal_replacement_pending_tie') {
            $round = Vacancy::query()->whereKey($application->vacancy_id)->first()?->automatic_selection_tie['round'] ?? 1;
            $this->notify($application, $outcome, round: (int) $round);
        }

        return $outcome;
    }

    public function checkAfterFlag(RecruitmentApplication $application, User $actor): void
    {
        if ($application->vacancy_id !== null && $actor->activeRoleIs('HR')
            && Gate::forUser($actor)->allows('changeStatus', $application)) {
            $this->run($application, $actor, flagChanged: true);
        }
    }

    private function run(RecruitmentApplication $application, User $actor, bool $revised = false, ?string $withdrawalReason = null, bool $flagChanged = false, ?RecruitmentApplicationDecision $refusal = null): ?string
    {
        return DB::transaction(function () use ($application, $actor, $revised, $withdrawalReason, $flagChanged, $refusal): ?string {
            // A withdrawal before the offer, or a refusal HR has closed, releases one seat.
            $released = $withdrawalReason !== null || $refusal !== null;
            $label = fn (string $outcome): string => $refusal !== null ? 'refusal_'.$outcome : $outcome;

            // Match the offer and hiring services' application-before-vacancy lock order.
            $applications = RecruitmentApplication::query()->where('vacancy_id', $application->vacancy_id)
                ->orderBy('id')->lockForUpdate()->get();
            $vacancy = Vacancy::query()->lockForUpdate()->find($application->vacancy_id);
            if ($vacancy === null) {
                abort_if($released, 404);

                return null;
            }

            if ($flagChanged && ! in_array($applications->find($application->getKey())?->status, [
                ApplicationStatus::Interviewed, ApplicationStatus::Finalist, ApplicationStatus::Selected,
            ], true)) {
                return null;
            }

            if ($withdrawalReason !== null) {
                $withdrawn = $applications->find($application->getKey());
                abort_if($withdrawn === null, 404);
                $this->statuses->change($actor, $withdrawn, ApplicationStatus::Selected, ApplicationStatus::Withdrawn, $withdrawalReason);
                $withdrawn->refresh();
            }

            if ($refusal !== null) {
                $closing = RecruitmentApplicationDecision::query()->whereKey($refusal->getKey())->lockForUpdate()->first();
                if ($closing === null || $closing->replacement_handled_at !== null) {
                    return null;
                }

                $closing->forceFill(['replacement_handled_at' => now()])->save();
            }

            if ($vacancy->automatic_selection_decided_at !== null && $revised) {
                if ($vacancy->applications()->whereHas('decisions', fn ($query) => $query
                    ->where('reason_code', RecruitmentApplicationStatusService::REASON_AUTOMATIC_SELECTION))->exists()) {
                    $this->notify($application, 'revised');
                }
            }

            $tieRound = $vacancy->automatic_selection_tie;
            $tie = $tieRound['candidates'] ?? null;
            if (($vacancy->automatic_selection_decided_at !== null
                    && $tie === null && ! $released && ! $flagChanged)
                || $vacancy->status !== Vacancy::OPEN || $vacancy->closed_at !== null) {
                return null;
            }

            // An active tie-break round keeps its interview panel and scoring rules.
            $flagChanged = $flagChanged && $tie === null;

            if ($tie !== null && $released) {
                $tieRound['seats']++;
                $vacancy->forceFill(['automatic_selection_tie' => $tieRound])->save();
            }

            $interviews = RecruitmentInterview::query()
                ->whereIn('application_id', $applications->modelKeys())
                ->with(['requiredParticipants', 'currentParticipants', 'evaluations' => fn ($query) => $query->active()])
                ->orderBy('id')->lockForUpdate()->get();

            if ($tie !== null) {
                $interviews = $interviews->filter(fn (RecruitmentInterview $item): bool => isset($tie[$item->application_id])
                    && $item->id > $tie[$item->application_id]);
            }

            $replacing = $released && $tie === null;
            if (! $replacing && $interviews->contains(fn (RecruitmentInterview $item): bool => InterviewStatus::isOpen($item->status))) {
                return $released ? $label('replacement_pending_tie') : null;
            }

            $completed = $interviews->where('status', InterviewStatus::Completed);
            $reconsiderable = $flagChanged ? $applications->where('status', ApplicationStatus::Selected)
                ->filter(fn (RecruitmentApplication $candidate): bool => $this->statuses->canReplaceAutomaticSelection($candidate))
                ->keyBy('id')
                : collect();
            $eligibleApplications = $applications->load('applicant')
                ->filter(fn (RecruitmentApplication $candidate): bool => $reconsiderable->has($candidate->id)
                    || in_array($candidate->status, [ApplicationStatus::Interviewed, ApplicationStatus::Finalist], true))
                ->filter(fn (RecruitmentApplication $candidate): bool => $candidate->applicant?->anonymized_at === null);

            if ($replacing) {
                $openApplications = $interviews->filter(fn (RecruitmentInterview $item): bool => InterviewStatus::isOpen($item->status))
                    ->pluck('application_id');
                $eligibleApplications = $eligibleApplications->whereNotIn('id', $openApplications);
            }

            if ($tie !== null) {
                $eligibleApplications = $eligibleApplications->whereIn('id', array_keys($tie));
                $panelRoles = (array) config('recruitment.evaluations.reviewer_roles', []);
                $completed = $completed->filter(fn (RecruitmentInterview $item): bool => $item->currentParticipants
                    ->whereIn('role', $panelRoles)->count() >= 2)
                    ->groupBy('application_id')->map(fn ($rounds) => $rounds->first());
                $noShows = $interviews->where('status', InterviewStatus::NoShow)->pluck('application_id');
                if ($eligibleApplications->pluck('id')->diff($completed->pluck('application_id'))->diff($noShows)->isNotEmpty()) {
                    return $released ? $label('replacement_pending_tie') : null;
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
                    if (! $replacing) {
                        return $released ? $label('replacement_pending_tie') : null;
                    }

                    $eligibleApplications = $eligibleApplications->where('id', '!=', $item->application_id);
                }
            }

            // A refusal HR has not closed keeps its seat: a revised offer may still go out.
            $reserved = $applications->whereIn('status', [
                ApplicationStatus::Selected, ApplicationStatus::OfferSent, ApplicationStatus::OfferRejected, ApplicationStatus::OfferAccepted,
            ])->count() - $reconsiderable->count();
            $seats = $vacancy->needed_count - $vacancy->filled_count - $reserved;
            if ($tie !== null) {
                $seats = min($seats, $tieRound['seats']);
            } elseif ($replacing) {
                $seats = min($seats, 1);
            }
            $candidates = $eligibleApplications->whereIn('id', $completed->pluck('application_id'))
                ->map(fn (RecruitmentApplication $candidate): array => [
                    'application' => $candidate,
                    'totals' => $tie === null ? $this->evaluations->indicatorTotals($candidate)
                        : $this->roundTotals($candidate, $completed->get($candidate->id)),
                ]);

            if ($seats < 1 || ($tie === null && ! $replacing && ! $flagChanged && ! $candidates->contains(fn (array $candidate): bool => $candidate['totals']['green_count'] > 0
                || $candidate['totals']['red_count'] > 0))) {
                return null;
            }

            $eligible = $candidates->filter(fn (array $candidate): bool => ! $candidate['totals']['red_in_general']
                && (($tie === null && ! $replacing && ! $flagChanged) || $candidate['totals']['green_count'] + $candidate['totals']['red_count'] > 0))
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

            // A tie written over an earlier one is the next round; a first tie is round 1.
            $round = $tieRound === null ? 1 : (int) ($tieRound['round'] ?? 1) + 1;
            $newTie = $tied->isNotEmpty()
                ? [
                    'seats' => $seats - $winners->count(),
                    'round' => $round,
                    'candidates' => $tied->mapWithKeys(fn (RecruitmentApplication $candidate): array => [
                        $candidate->id => $interviews->where('application_id', $candidate->id)->max('id'),
                    ])->all(),
                ]
                : null;
            $vacancy->forceFill([
                'automatic_selection_decided_at' => $vacancy->automatic_selection_decided_at ?? now(),
                'automatic_selection_tie' => $newTie,
            ])->save();

            // One draft interview per tied candidate for this round, nothing sent:
            // HR schedules each one, and only then do the invitations go out.
            if ($newTie !== null) {
                $this->tieBreaks->createDrafts($vacancy, $newTie, $actor);
            }

            $winnerIds = $winners->pluck('application.id');
            foreach ($reconsiderable->whereNotIn('id', $winnerIds) as $candidate) {
                $this->statuses->releaseAutomaticSelection($actor, $candidate);
                $this->notify($candidate, 'flag_released');
            }

            foreach ($winners as $winner) {
                if ($winner['application']->status === ApplicationStatus::Selected) {
                    continue;
                }

                $this->statuses->applyAutomaticSelection($actor, $winner['application'], $winner['totals']);
                $this->notify($winner['application'], $flagChanged ? 'flag_selected' : ($released ? $label('replacement_selected') : 'selected'), vacancy: $vacancy);
            }

            if ($tied->isNotEmpty()) {
                $outcome = $flagChanged ? 'flag_tie' : ($replacing ? $label('replacement_tie') : ($tie === null ? 'tie' : 'tie_unresolved'));
                $this->notify($tied->first(), $outcome, $tied->pluck('applicant.full_name')->implode(', '), round: $round);

                return $released ? $label('replacement_tie') : null;
            } elseif ($eligible->isEmpty()) {
                $outcome = $flagChanged ? 'flag_unavailable' : ($replacing ? $label('replacement_unavailable') : ($tie === null ? 'ineligible' : 'round_ineligible'));
                $this->notify($replacing ? $application : ($candidates->first()['application'] ?? $application), $outcome);

                return $outcome;
            }

            return $released ? $label('replacement_selected') : null;
        }, attempts: 3);
    }

    /** @return array{green_count: int, red_count: int, red_in_general: bool, reviewer_count: int} */
    private function roundTotals(RecruitmentApplication $candidate, RecruitmentInterview $interview): array
    {
        $panel = $interview->currentParticipants
            ->whereIn('role', (array) config('recruitment.evaluations.reviewer_roles', []))
            ->pluck('user_id');
        $marks = $interview->evaluations->whereIn('reviewer_user_id', $panel)
            ->flatMap(fn ($evaluation): array => array_values($evaluation->indicator_answers ?? []));

        return [
            'green_count' => $marks->where('mark', 'green')->count(),
            'red_count' => $marks->where('mark', 'red')->count(),
            'red_in_general' => $this->evaluations->indicatorTotals($candidate)['red_in_general'],
            'reviewer_count' => $panel->count(),
        ];
    }

    private function notify(RecruitmentApplication $application, string $outcome, string $names = '', ?Vacancy $vacancy = null, ?int $round = null): void
    {
        $url = route('recruitment.applicants.show', ['applicantId' => $application->applicant_id]).'#application-'.$application->id;
        $notice = new RecruitmentAutomaticSelectionNotice($outcome, $url, $names, $round);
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
