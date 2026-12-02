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

            if ($vacancy->automatic_selection_decided_at !== null) {
                if ($revised && $vacancy->applications()->whereHas('decisions', fn ($query) => $query
                    ->where('reason_code', RecruitmentApplicationStatusService::REASON_AUTOMATIC_SELECTION))->exists()) {
                    $this->notify($application, 'revised');
                }

                return;
            }

            if ($vacancy->status !== Vacancy::OPEN || $vacancy->closed_at !== null) {
                return;
            }

            $interviews = RecruitmentInterview::query()
                ->whereIn('application_id', $applications->modelKeys())
                ->with(['requiredParticipants', 'currentParticipants', 'evaluations' => fn ($query) => $query->active()])
                ->orderBy('id')->lockForUpdate()->get();

            if ($interviews->contains(fn (RecruitmentInterview $item): bool => InterviewStatus::isOpen($item->status))) {
                return;
            }

            $completed = $interviews->where('status', InterviewStatus::Completed);
            foreach ($completed as $item) {
                $submitted = $item->evaluations->pluck('reviewer_user_id');
                $required = $item->requiredParticipants->pluck('attendee_user_id');
                if ($required->isEmpty()) {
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
            $candidates = $applications->load('applicant')->whereIn('id', $completed->pluck('application_id'))
                ->whereIn('status', [ApplicationStatus::Interviewed, ApplicationStatus::Finalist])
                ->filter(fn (RecruitmentApplication $candidate): bool => $candidate->applicant?->anonymized_at === null)
                ->map(fn (RecruitmentApplication $candidate): array => [
                    'application' => $candidate,
                    'totals' => $this->evaluations->indicatorTotals($candidate),
                ]);

            if ($seats < 1 || ! $candidates->contains(fn (array $candidate): bool => $candidate['totals']['green_count'] > 0
                || $candidate['totals']['red_count'] > 0)) {
                return;
            }

            $eligible = $candidates->reject(fn (array $candidate): bool => $candidate['totals']['red_in_general'])
                ->sortByDesc('totals.green_count')->values();
            $winners = $eligible->take($seats);
            $tied = collect();
            if ($eligible->count() > $seats && $eligible[$seats - 1]['totals']['green_count'] === $eligible[$seats]['totals']['green_count']) {
                $cut = $eligible[$seats]['totals']['green_count'];
                $winners = $eligible->filter(fn (array $candidate): bool => $candidate['totals']['green_count'] > $cut);
                $tied = $eligible->where('totals.green_count', $cut)->pluck('application');
            }

            $vacancy->forceFill(['automatic_selection_decided_at' => now()])->save();
            foreach ($winners as $winner) {
                $this->statuses->applyAutomaticSelection($actor, $winner['application'], $winner['totals']);
                $this->notify($winner['application'], 'selected', vacancy: $vacancy);
            }

            if ($tied->isNotEmpty()) {
                $this->notify($tied->first(), 'tie', $tied->pluck('applicant.full_name')->implode(', '));
            } elseif ($eligible->isEmpty()) {
                $this->notify($candidates->first()['application'], 'ineligible');
            }
        }, attempts: 3);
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
