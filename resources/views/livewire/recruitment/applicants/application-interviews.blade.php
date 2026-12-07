@php use App\Enums\RecruitmentInterviewStatus; @endphp
<div class="mt-4 rounded-control border border-secondary-soft p-3 text-sm">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h4 class="font-semibold">{{ __('recruitment-applicant.interviews.title') }} ({{ $interviews->count() }})</h4>

        @if ($canSchedule && ! $hasDraft)
            <a href="{{ route('recruitment.interviews.create', ['applicationId' => $application->id]) }}" wire:navigate
               class="inline-flex items-center justify-center rounded-control border border-primary px-4 py-2 text-body font-semibold text-primary hover:bg-selection">
                {{ __('recruitment-applicant.interviews.schedule') }}
            </a>
        @endif
    </div>

    @if ($mayScheduleAtAll && ! $canSchedule)
        <p class="mt-2 text-small text-secondary-medium">
            {{ $isRejected ? __('recruitment-applicant.interviews.errors.application_rejected') : __('recruitment-applicant.interviews.errors.not_shortlisted') }}
        </p>
    @endif

    @if ($interviews->isEmpty())
        <p class="mt-2 text-secondary-medium">{{ __('recruitment-applicant.interviews.none_yet') }}</p>
    @else
        <ul class="mt-2 divide-y divide-secondary-soft">
            @foreach ($interviews as $interview)
                @php $timezone = \App\Services\RecruitmentInterviewSchedulingService::TIMEZONE; @endphp
                <li class="flex flex-wrap items-center justify-between gap-2 py-2" wire:key="application-interview-{{ $interview->id }}">
                    <a href="{{ route('recruitment.interviews.show', ['interviewId' => $interview->id]) }}" wire:navigate class="hover:underline">
                        <span class="font-medium">{{ $interview->title() }}</span>
                        <span class="text-secondary-medium">
                            @if ($interview->scheduled_at)
                                &middot; {{ $interview->scheduled_at->copy()->setTimezone($timezone)->format('Y-m-d H:i') }}
                                @if ($interview->location_type)
                                    &middot; {{ __('recruitment-applicant.interviews.location_types.'.$interview->location_type) }}
                                @endif
                                &middot; {{ trans_choice('recruitment-applicant.interviews.participant_count', $interview->participants_count, ['count' => $interview->participants_count]) }}
                            @else
                                &middot; {{ __('recruitment-applicant.interviews.not_scheduled_yet') }}
                            @endif
                        </span>
                    </a>
                    <span class="flex flex-wrap items-center gap-2">
                        @if ($interview->isTieBreak())
                            <x-tag variant="soft" data-testid="application-interview-source">{{ $interview->sourceLabel() }}</x-tag>
                        @endif
                        @php $interviewChip = \App\Support\Status\RecruitmentStatus::interview($interview->status); @endphp
                        <x-status class="recruitment-badge" :tone="$interviewChip['tone']" :icon="$interviewChip['icon']" :label="$interviewChip['label']" />
                    </span>
                    @if ($interview->isAwaitingScheduling() && $canSchedule && in_array($interview->id, $manageableDrafts, true))
                        {{-- Scheduling a draft gives it its slot; reschedule and outcome only exist once it has one. Cancelling is on the interview page. --}}
                        <div class="flex w-full flex-wrap items-center gap-2">
                            <x-button size="sm" :href="route('recruitment.interviews.edit', ['interviewId' => $interview->id])" data-testid="application-schedule-draft">
                                {{ __('recruitment-applicant.interviews.draft.schedule') }}
                            </x-button>
                        </div>
                    @endif
                    @if (isset($tallies[$interview->id]) && $tallies[$interview->id]['total'] > 0)
                        <div class="flex w-full flex-wrap items-center gap-1 text-small">
                            <span class="text-secondary-medium">{{ trans_choice('recruitment-applicant.evaluations.count', $tallies[$interview->id]['total'], ['count' => $tallies[$interview->id]['total']]) }}</span>
                            @foreach ($tallies[$interview->id]['counts'] as $value => $count)
                                @if ($count > 0)
                                    <span class="recruitment-badge rounded-control px-1.5 py-0.5 font-semibold {{ \App\Enums\RecruitmentEvaluationRecommendation::classes($value) }}">{{ __('recruitment-applicant.evaluations.recommendations.'.$value) }} {{ $count }}</span>
                                @endif
                            @endforeach
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</div>
