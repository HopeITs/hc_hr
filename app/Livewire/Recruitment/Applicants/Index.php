<?php

namespace App\Livewire\Recruitment\Applicants;

use App\Models\HiringCampaign;
use App\Models\RecruitmentApplicant;
use App\Models\RecruitmentApplication;
use App\Services\RecruitmentApplicationFilters;
use App\Services\RecruitmentInterviewEvaluationService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

class Index extends Component
{
    public ?string $activeStatus = null;

    #[Url(as: 'campaign')]
    public int|string|null $activeCampaignId = null;

    /** 'green' | 'red' | 'general_red' | 'none' | null */
    public ?string $activeEvaluationRecommendation = null;

    public bool $showIndicatorDetails = false;

    #[Locked]
    public ?int $indicatorApplicationId = null;

    #[Locked]
    public ?string $indicatorCategory = null;

    #[On('show-applicant-indicators')]
    public function openIndicatorDetails(int $applicationId, string $category): void
    {
        abort_unless(in_array($category, ['green', 'red', 'general_red'], true), 404);
        $application = $this->indicatorApplication($applicationId);

        $this->indicatorApplicationId = $application->getKey();
        $this->indicatorCategory = $category;
        $this->showIndicatorDetails = true;
    }

    public function filterByStatus(?string $status = null): void
    {
        $this->activeStatus = $status;
    }

    public function filterByEvaluationRecommendation(?string $recommendation = null): void
    {
        $this->activeEvaluationRecommendation = $recommendation;
    }

    /** M5: a candidate was added; the stage counts are read again on render. */
    #[On('recruitment-decisions-changed')]
    public function refreshCounts(): void {}

    public function render(RecruitmentApplicationFilters $filters, RecruitmentInterviewEvaluationService $evaluations)
    {
        Gate::authorize('viewAny', RecruitmentApplicant::class);

        $user = auth()->user();

        $countQuery = RecruitmentApplication::query()->profileVisibleTo($user);
        $filters->campaign($countQuery, $this->activeCampaignId);

        $allCount = (clone $countQuery)
            ->distinct()
            ->count('applicant_id');

        $counts = $countQuery
            ->selectRaw('status, count(distinct applicant_id) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $evaluationCounts = null;
        // M5: "Add candidate", for a campaign with no application stage only.
        $addCandidateCampaignId = null;
        if ($this->activeCampaignId) {
            $selected = HiringCampaign::query()->visibleTo($user)->find($this->activeCampaignId);
            if ($selected?->isNoApplication() && Gate::allows('addCandidate', $selected)) {
                $addCandidateCampaignId = (int) $selected->getKey();
            }
        }
        if ($this->activeCampaignId) {
            if ($user->hasActivePermission('recruitment-applicants.view-evaluations')) {
                $evaluationCounts = collect($filters->evaluationRecommendationOptions())
                    ->mapWithKeys(function (string $label, string $recommendation) use ($filters, $user): array {
                        $query = RecruitmentApplication::query()->profileVisibleTo($user);
                        $filters->campaign($query, $this->activeCampaignId);
                        $filters->evaluationRecommendation($query, $recommendation);

                        return [$recommendation => $query->count()];
                    });
            }
        }

        $indicatorApplication = $this->showIndicatorDetails && $this->indicatorApplicationId !== null
            ? $this->indicatorApplication($this->indicatorApplicationId)
            : null;

        return view('livewire.recruitment.applicants.index', [
            'indicatorApplication' => $indicatorApplication,
            'indicatorDetails' => $indicatorApplication
                ? $evaluations->indicatorSummary($indicatorApplication, $user, $this->indicatorCategory)
                : [],
            'counts' => $counts,
            'allCount' => $allCount,
            'campaignOptions' => $filters->campaignOptions($user),
            'evaluationCounts' => $evaluationCounts,
            'mayViewEvaluationDashboard' => $user->hasActivePermission('recruitment-applicants.view-evaluations'),
            'addCandidateCampaignId' => $addCandidateCampaignId,
        ]);
    }

    private function indicatorApplication(int $id): RecruitmentApplication
    {
        $user = auth()->user();
        abort_unless($user->hasActivePermission('recruitment-applicants.view-evaluations'), 403);

        $application = RecruitmentApplication::query()->profileVisibleTo($user)->with('applicant')->findOrFail($id);
        Gate::authorize('view', $application);

        return $application;
    }
}
