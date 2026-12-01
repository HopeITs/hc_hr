{{-- A suggestion, never a decision: nothing changes until HR accepts it. --}}
@php
    $shapes = [
        'shortlist' => 'border border-ink bg-ink text-on-ink',
        'review' => 'border border-ink text-ink',
        'reject' => 'border border-dashed border-ink-3 text-ink-2',
    ];
    $score = $screening->score === null ? null : max(0, min(100, (int) $screening->score));
    $appliedBy = $screening->appliedBy;
@endphp

@if ($screening->isCompleted() || $screening->status === \App\Models\RecruitmentAiScreening::FAILED)
    <details class="mt-4 rounded-control border border-line-soft p-4 text-sm" open>
        <summary class="cursor-pointer font-semibold text-ink">
            {{ __('recruitment-applicant.ai_screening.title') }}
            @if ($screening->screened_at)
                <span class="ms-1 text-small font-normal text-ink-2">&middot; {{ $screening->screened_at->format('Y-m-d H:i') }}</span>
            @endif
        </summary>

        <p class="mt-2 text-small text-ink-2">{{ __('recruitment-applicant.ai_screening.disclaimer') }}</p>

        @if (! $screening->isCompleted())
            <p class="mt-3 rounded-control bg-soft p-3 text-ink-2">{{ __('recruitment-applicant.ai_screening.failed') }}</p>
        @else
            <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2">
                @if ($score !== null)
                    <div>
                        <p class="text-caption text-ink-2">{{ __('recruitment-applicant.ai_screening.score_label') }}</p>
                        <p class="num text-lg font-bold text-ink">{{ __('recruitment-applicant.ai_screening.score', ['score' => $score]) }}</p>
                        <span aria-hidden="true" class="mt-1 block h-1 w-24 overflow-hidden rounded-full bg-surface">
                            <span class="block h-1 rounded-full bg-ink" style="width: {{ $score }}%"></span>
                        </span>
                    </div>
                @endif

                @if (isset($shapes[$screening->suggestion]))
                    <x-recruitment.pill :tone="$shapes[$screening->suggestion]">
                        {{ __('recruitment-applicant.ai_screening.suggestion_label', ['suggestion' => __('recruitment-applicant.ai_screening.suggestions.'.$screening->suggestion)]) }}
                    </x-recruitment.pill>
                @endif
            </div>

            @if (filled($screening->summary))
                <p class="mt-3 text-ink">{{ $screening->summary }}</p>
            @endif

            @if ($screening->suggestion === \App\Models\RecruitmentAiScreening::SUGGEST_REJECT && filled($screening->reason_code))
                <p class="mt-3 text-ink-2">
                    <span class="font-medium text-ink">{{ __('recruitment-applicant.ai_screening.suggested_reason') }}:</span>
                    {{ __('recruitment-applicant.decisions.rejection_reasons.'.$screening->reason_code) }}
                </p>
            @endif

            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                @foreach (['strengths' => $screening->strengths_json, 'gaps' => $screening->gaps_json] as $key => $items)
                    @if (! empty($items))
                        <div>
                            <p class="font-medium text-ink">{{ __('recruitment-applicant.ai_screening.'.$key) }}</p>
                            <ul class="mt-1 list-disc space-y-1 ps-5 text-ink-2">
                                @foreach ($items as $item)
                                    @if (is_scalar($item))
                                        <li>{{ $item }}</li>
                                    @endif
                                @endforeach
                            </ul>
                        </div>
                    @endif
                @endforeach
            </div>

            @if ($screening->isApplied())
                <p class="mt-4 text-small text-ink-2">
                    {{ __('recruitment-applicant.ai_screening.applied', [
                        'name' => $appliedBy?->profile?->name ?? $appliedBy?->name ?? '—',
                        'date' => $screening->applied_at->format('Y-m-d'),
                    ]) }}
                </p>
            @endif
        @endif
    </details>
@endif
