<?php

namespace App\Livewire\Recruitment\Applicants;

use App\Livewire\Concerns\WithFeedback;
use App\Models\HiringCampaign;
use App\Models\RecruitmentApplicant;
use App\Models\RecruitmentApplication;
use App\Services\RecruitmentApplicationFilters;
use App\Services\RecruitmentFinalistService;
use App\Services\RecruitmentInterviewEvaluationService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

class Index extends Component
{
    use WithFeedback;

    public ?string $activeStatus = null;

    #[Url(as: 'campaign')]
    public int|string|null $activeCampaignId = null;

    #[Url(as: 'governorate')]
    public int|string|null $campaignGovernorate = null;

    /** 'preferred' | 'alternative' | 'unvoted' | null (null = no group filter) */
    public ?string $activeEndorsementGroup = null;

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

    public function filterByEndorsementGroup(?string $group = null): void
    {
        $this->activeEndorsementGroup = $group;
    }

    public function filterByEvaluationRecommendation(?string $recommendation = null): void
    {
        $this->activeEvaluationRecommendation = $recommendation;
    }

    public function updatedCampaignGovernorate(RecruitmentApplicationFilters $filters): void
    {
        $user = auth()->user();

        if ($this->campaignGovernorateOptions !== [] && filled($this->campaignGovernorate) && filled($this->activeCampaignId)
            && ! array_key_exists($this->activeCampaignId, $filters->campaignOptions($user, $this->campaignGovernorate))) {
            $this->activeCampaignId = null;
            $this->activeEndorsementGroup = null;
            $this->activeEvaluationRecommendation = null;
        }
    }

    /** @return array<int, string> */
    #[Computed]
    public function campaignGovernorateOptions(): array
    {
        $user = auth()->user();
        $options = app(RecruitmentApplicationFilters::class)->cityOptions($user);

        return $user->activeRoleIs('HR-SYR') || count($options) > 1 ? $options : [];
    }

    /** M5: a candidate was added; the stage counts are read again on render. */
    #[On('recruitment-decisions-changed')]
    public function refreshCounts(): void {}

    public function finalizeSingleCandidate(RecruitmentFinalistService $finalists): void
    {
        $campaign = HiringCampaign::query()
            ->visibleTo(auth()->user())
            ->findOrFail($this->activeCampaignId);

        try {
            $finalists->selectSingle(auth()->user(), $campaign);
        } catch (ValidationException $exception) {
            $this->toast($exception->validator->errors()->first(), 'error');

            return;
        }

        $this->dispatch('recruitment-decisions-changed');
        $this->toast(__('recruitment-applicant.finalists.single_selected'));
    }

    public function render(RecruitmentApplicationFilters $filters, RecruitmentInterviewEvaluationService $evaluations)
    {
        Gate::authorize('viewAny', RecruitmentApplicant::class);

        $user = auth()->user();
        $campaignGovernorateOptions = $this->campaignGovernorateOptions;
        $campaignGovernorate = $campaignGovernorateOptions !== [] ? $this->campaignGovernorate : null;
        $campaignOptions = $filters->campaignOptions($user, $campaignGovernorate);

        $countQuery = RecruitmentApplication::query()->profileVisibleTo($user);
        $filters->campaign($countQuery, $this->activeCampaignId);
        $filters->city($countQuery, $campaignGovernorate);

        $allCount = (clone $countQuery)
            ->distinct()
            ->count('applicant_id');

        $counts = $countQuery
            ->selectRaw('status, count(distinct applicant_id) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        // Endorsement group counts — only when a campaign is selected.
        $endorsementCounts = null;
        $evaluationCounts = null;
        $finalistCount = null;
        $finalistCvScans = collect();
        $mayFinalize = $user->hasActivePermission('recruitment-applicants.accept');
        // M5: "Add candidate", for a campaign with no application stage only.
        $addCandidateCampaignId = null;
        if ($this->activeCampaignId) {
            $selected = HiringCampaign::query()->visibleTo($user)->find($this->activeCampaignId);
            if ($selected?->isNoApplication() && Gate::allows('addCandidate', $selected)) {
                $addCandidateCampaignId = (int) $selected->getKey();
            }
        }
        if ($this->activeCampaignId) {
            $rows = RecruitmentApplication::query()
                ->profileVisibleTo($user)
                ->where('campaign_id', $this->activeCampaignId)
                ->with('endorsements:id,application_id,voter_role')
                ->get(['id']);

            $endorsementCounts = [
                'preferred' => $rows->filter(fn (RecruitmentApplication $application): bool => $application->endorsements->pluck('voter_role')->unique()->count() >= 2)->count(),
                'alternative' => $rows->filter(fn (RecruitmentApplication $application): bool => $application->endorsements->pluck('voter_role')->unique()->count() === 1)->count(),
                'unvoted' => $rows->filter(fn (RecruitmentApplication $application): bool => $application->endorsements->pluck('voter_role')->unique()->count() === 0)->count(),
            ];

            $finalists = RecruitmentApplication::query()
                ->profileVisibleTo($user)
                ->where('campaign_id', $this->activeCampaignId)
                ->where('status', \App\Enums\RecruitmentApplicationStatus::Finalist);
            $finalistCount = $finalists->count();
            if ($finalistCount === 1 && $mayFinalize) {
                $finalistCvScans = $finalists->first()?->cvFiles()->whereNull('archived_at')->distinct()->pluck('scan_status') ?? collect();
            }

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
            'campaignOptions' => $campaignOptions,
            'campaignGovernorate' => $campaignGovernorate,
            'campaignGovernorateOptions' => $campaignGovernorateOptions,
            'campaignPlaceholder' => __(match (true) {
                blank($campaignGovernorate) => 'recruitment-applicant.filters.all_campaigns',
                $campaignOptions === [] => 'recruitment-applicant.filters.no_campaigns_in_governorate',
                default => 'recruitment-applicant.filters.all_campaigns_in_governorate',
            }),
            'endorsementCounts' => $endorsementCounts,
            'evaluationCounts' => $evaluationCounts,
            'mayViewEvaluationDashboard' => $user->hasActivePermission('recruitment-applicants.view-evaluations'),
            'finalistCount' => $finalistCount,
            'mayFinalize' => $mayFinalize,
            'finalistCvScans' => $finalistCvScans,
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
