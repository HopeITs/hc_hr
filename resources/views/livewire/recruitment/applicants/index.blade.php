<x-slot:title>{{ __('recruitment-applicant.applicants') }}</x-slot:title>

@php
    use App\Enums\RecruitmentApplicationStatus;

    $focus = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ink';
    $panel = 'rounded-surface border border-neutral-200 bg-card shadow-e1';
    $eyebrow = 'text-caption font-semibold uppercase tracking-wider text-secondary-medium';
    $filterPanel = $panel.' flex min-w-0 flex-col gap-2 p-3';
    $clearFilter = 'inline-flex min-h-8 shrink-0 cursor-pointer items-center rounded-control px-2 text-small font-semibold text-secondary-dark hover:bg-selection '.$focus;
    $chip = fn (bool $on) => 'inline-flex min-h-8 cursor-pointer items-center gap-1 whitespace-nowrap rounded-control border px-2 text-small transition duration-150 motion-reduce:transition-none '.$focus.' '
        .($on ? 'border-neutral-300 bg-selection font-semibold text-secondary-dark' : 'border-neutral-200 bg-card text-secondary-dark hover:border-neutral-300');
    $chipCount = fn (bool $on) => 'inline-flex min-w-4 items-center justify-center rounded-full px-1 text-caption font-semibold tabular-nums '
        .($on ? 'bg-card text-secondary-dark' : 'bg-neutral-100 text-secondary-medium');

    // The pipeline, in the order an application moves through it.
    $pipeline = [
        RecruitmentApplicationStatus::Submitted,
        RecruitmentApplicationStatus::Shortlisted,
        RecruitmentApplicationStatus::InterviewScheduled,
        RecruitmentApplicationStatus::Interviewed,
        RecruitmentApplicationStatus::Finalist,
        RecruitmentApplicationStatus::Selected,
    ];
    $stageLabel = fn ($status) => $status === RecruitmentApplicationStatus::Finalist
        ? __('recruitment-applicant.statuses.finalist')
        : __('recruitment-applicant.statuses.'.$status);
@endphp

<div class="recruitment-applicants-page space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <livewire:layout.breadcrumbs :title="__('recruitment-applicant.applicants')" :crumbs="[['label' => __('recruitment.navigation_section')], ['label' => __('recruitment-applicant.applicants')]]" />
            {{-- Where focus returns after a bulk action; the visible title is the breadcrumb above. --}}
            <span id="applicants-title" tabindex="-1" class="sr-only scroll-mt-24">{{ __('recruitment-applicant.applicants') }}</span>
            <p class="mt-1 max-w-2xl text-small text-ink-2">{{ __('recruitment-applicant.applicants_intro') }}</p>
        </div>

        {{-- The campaign is the widest lens on the page, so it sits with the title rather than inside a filter card. --}}
        <div class="flex w-full flex-wrap gap-3 sm:w-auto">
            @if ($campaignGovernorateOptions !== [])
                <div class="min-w-0 flex-1 basis-full sm:w-44 sm:flex-none">
                    <label for="applicant-campaign-governorate" class="mb-1 block text-caption font-semibold text-secondary-dark">{{ __('recruitment-applicant.filters.city') }}</label>
                    <select id="applicant-campaign-governorate" wire:model.live="campaignGovernorate"
                            class="min-h-11 w-full cursor-pointer rounded-control border border-neutral-300 bg-card ps-3 pe-8 text-body text-neutral-900 shadow-e1 focus:border-ink focus:ring-ink sm:min-h-10">
                        <option value="">{{ __('recruitment-applicant.filters.all_governorates') }}</option>
                        @foreach ($campaignGovernorateOptions as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <div class="min-w-0 flex-1 basis-full sm:w-72 sm:flex-none">
                <label for="applicant-campaign-filter" class="mb-1 block text-caption font-semibold text-secondary-dark">{{ __('recruitment-applicant.filters.campaign') }}</label>
                <select id="applicant-campaign-filter" wire:model.live="activeCampaignId"
                        wire:key="applicant-campaign-filter-{{ $campaignGovernorate }}"
                        class="min-h-11 w-full cursor-pointer rounded-control border border-neutral-300 bg-card ps-3 pe-8 text-body text-neutral-900 shadow-e1 focus:border-ink focus:ring-ink sm:min-h-10">
                    <option value="">{{ $campaignPlaceholder }}</option>
                    @foreach ($campaignOptions as $campaignId => $campaignLabel)
                        <option value="{{ $campaignId }}">{{ $campaignLabel }}</option>
                    @endforeach
                </select>
            </div>
        </div>
    </div>

    @if ($addCandidateCampaignId)
        <livewire:recruitment.applicants.add-candidate :campaign-id="$addCandidateCampaignId" :key="'add-candidate-'.$addCandidateCampaignId" />
    @endif

    {{-- Review stage as a pipeline: each step is a filter and shows how many applicants are standing on it. --}}
    <section aria-labelledby="review-stage-title" class="{{ $panel }} p-5">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 id="review-stage-title" class="{{ $eyebrow }}">{{ __('recruitment-applicant.filters.review_stage') }}</h2>
            <p class="text-small text-secondary-medium">{{ __('recruitment-applicant.filters.review_stage_hint') }}</p>
        </div>

        <div role="group" aria-label="{{ __('recruitment-applicant.filters.review_stage') }}"
             class="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-4 xl:grid-cols-7">
            @php $allOn = $activeStatus === null; @endphp
            <button type="button" wire:click="filterByStatus(null)" aria-pressed="{{ $allOn ? 'true' : 'false' }}"
                    @class([
                        'group relative flex min-h-16 cursor-pointer flex-col items-start justify-between gap-1 rounded-control border px-3 py-2.5 text-start transition duration-150 motion-reduce:transition-none',
                        $focus,
                        'border-neutral-300 bg-selection' => $allOn,
                        'border-neutral-200 bg-card hover:border-neutral-300' => ! $allOn,
                    ])>
                <span class="text-h3 font-semibold tabular-nums text-neutral-900">{{ $allCount }}</span>
                <span class="text-small {{ $allOn ? 'font-semibold text-secondary-dark' : 'text-secondary-medium' }}">{{ __('recruitment-applicant.filters.all') }}</span>
            </button>

            @foreach ($pipeline as $status)
                @php
                    $isActive = $activeStatus === $status;
                    $count = (int) ($counts[$status] ?? 0);
                @endphp
                <button type="button" wire:click="filterByStatus(@js($status))" aria-pressed="{{ $isActive ? 'true' : 'false' }}"
                        wire:key="stage-{{ $status }}"
                        @class([
                            'group relative flex min-h-16 cursor-pointer flex-col items-start justify-between gap-1 rounded-control border px-3 py-2.5 text-start transition duration-150 motion-reduce:transition-none',
                            $focus,
                            'border-neutral-300 bg-selection' => $isActive,
                            'border-neutral-200 bg-card hover:border-neutral-300' => ! $isActive,
                        ])>
                    <span class="flex w-full items-center justify-between gap-2">
                        <span @class(['text-h3 font-semibold tabular-nums', 'text-neutral-900' => $count > 0, 'text-secondary-light' => $count === 0])>{{ $count }}</span>
                        @unless ($loop->last)
                            {{-- The arrow says "then": stages read as a flow, not as a set of unrelated tags. --}}
                            <flux:icon.chevron-right variant="micro" class="size-4 text-secondary-light rtl:rotate-180 max-xl:hidden" aria-hidden="true" />
                        @endunless
                    </span>
                    <span class="text-small {{ $isActive ? 'font-semibold text-secondary-dark' : 'text-secondary-medium' }}">{{ $stageLabel($status) }}</span>
                </button>
            @endforeach
        </div>
    </section>

    @if ($mayViewEvaluationDashboard && $evaluationCounts !== null)
        <section aria-labelledby="evaluation-title" class="{{ $filterPanel }}">
            <div>
                <div class="flex min-h-8 items-center justify-between gap-3">
                    <h2 id="evaluation-title" class="{{ $eyebrow }}">{{ __('recruitment-applicant.dashboard.title') }}</h2>
                    @if ($activeEvaluationRecommendation !== null)
                        <button type="button" wire:click="filterByEvaluationRecommendation(null)"
                                class="{{ $clearFilter }}">
                            {{ __('recruitment-applicant.dashboard.clear') }}
                        </button>
                    @endif
                </div>
                <p class="min-h-[2lh] text-small text-secondary-medium">{{ __('recruitment-applicant.dashboard.hint') }}</p>
            </div>
            <div class="mt-auto flex flex-wrap gap-1.5">
                @foreach ($evaluationCounts as $recommendation => $count)
                    @php
                        $isActive = $activeEvaluationRecommendation === $recommendation;
                    @endphp
                    <button type="button" wire:click="filterByEvaluationRecommendation(@js($recommendation))" aria-pressed="{{ $isActive ? 'true' : 'false' }}" class="{{ $chip($isActive) }}">
                        {{ __('recruitment-applicant.dashboard.short_labels.'.$recommendation) }}
                        <span class="{{ $chipCount($isActive) }}">{{ $count }}</span>
                    </button>
                @endforeach
            </div>
        </section>
    @endif

    <livewire:recruitment.applicants.bulk-tags />

    <livewire:recruitment.applicants.bulk-review-participants />

    <livewire:recruitment.applicants.bulk-reject />

    <div class="applicants-table">
        <livewire:recruitment.applicants.application-table
            :stage-status="$activeStatus"
            :campaign-filter="$activeCampaignId"
            :governorate-filter="$campaignGovernorate"
            :evaluation-recommendation="$activeEvaluationRecommendation"
        />
    </div>

    <livewire:recruitment.applicants.tag-manager />

    <x-modal.dialog id="applicant-indicator-details"
                    :title="$indicatorCategory ? __('recruitment-applicant.dashboard.'.$indicatorCategory) : __('recruitment-applicant.dashboard.evaluation_column')"
                    wire:model.live="showIndicatorDetails">
        @if ($indicatorApplication)
            <p class="mb-4 font-semibold text-ink"><bdi>{{ $indicatorApplication->applicant->full_name }}</bdi></p>

            <ul class="divide-y divide-line-soft">
                @forelse ($indicatorDetails as $key => $indicator)
                    <li wire:key="applicant-indicator-{{ $key }}" class="py-3">
                        <div class="flex items-start justify-between gap-3">
                            <span class="font-medium text-ink">{{ $indicator[app()->getLocale() === 'ar' ? 'label_ar' : 'label_en'] }}</span>
                            <span class="tabular-nums text-ink-2">{{ $indicator['green'] + $indicator['red'] }}</span>
                        </div>
                        @foreach ($indicator['notes'] as $note)
                            <p class="mt-1 whitespace-pre-line break-words text-small text-ink-2">{{ $note }}</p>
                        @endforeach
                    </li>
                @empty
                    <li class="text-small text-ink-2">{{ __('recruitment-applicant.dashboard.no_visible_indicator_details') }}</li>
                @endforelse
            </ul>
        @endif
    </x-modal.dialog>
</div>
