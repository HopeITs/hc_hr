@php
    use App\Enums\RecruitmentInterviewLocationType;
    use App\Livewire\Recruitment\Interviews\Form;
    use App\Models\RecruitmentInterviewParticipant;
    use App\Models\RecruitmentInterviewRequiredParticipant;
    use App\Services\RecruitmentInterviewSchedulingService;

    $backUrl = $interview
        ? route('recruitment.interviews.show', ['interviewId' => $interview->id])
        : ($fromCalendar
            ? route('recruitment.interviews.index', ['view' => 'calendar', 'month' => substr($startsAt, 0, 7)])
            : route('recruitment.applicants.show', ['applicantId' => $application->applicant_id]));

    // An M7 tie-break draft is given its first slot here: a schedule, not an edit.
    $editing = $interview && ! $isDraft;
    $pageTitle = match (true) {
        $isDraft => __('recruitment-applicant.interviews.draft.title'),
        $editing => __('recruitment-applicant.interviews.edit_title'),
        default => __('recruitment-applicant.interviews.schedule_title'),
    };
    $sourceLabel = $interview?->sourceLabel();
@endphp
<x-slot:title>{{ $pageTitle }}</x-slot:title>

<div class="space-y-6">
    <livewire:layout.breadcrumbs :title="$pageTitle" :crumbs="[['label' => __('recruitment.navigation_section')], ['label' => __('recruitment-applicant.interviews.title'), 'route' => 'recruitment.interviews.index'], ['label' => $pageTitle]]" />
    <div>
        <a href="{{ $backUrl }}"
           wire:navigate class="inline-flex min-h-11 items-center gap-1.5 text-sm font-medium text-secondary-dark transition hover:text-secondary-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ink sm:min-h-0"><svg class="size-4 rtl:rotate-180" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12.5 15 7.5 10l5-5"/></svg> {{ __('recruitment-applicant.interviews.back') }}</a>
        <p class="mt-1 text-sm text-secondary-medium">{{ $isDraft ? __('recruitment-applicant.interviews.draft.intro') : ($editing ? __('recruitment-applicant.interviews.edit_intro') : __('recruitment-applicant.interviews.schedule_intro')) }}</p>
    </div>

    @error('interview')
        <p role="alert" class="rounded-control border border-primary bg-card p-3 text-sm text-primary">{{ $message }}</p>
    @enderror

    <form wire:submit="save" class="space-y-6">
        <section class="space-y-4 rounded-surface border border-secondary-soft bg-card p-4 shadow-e1 sm:p-6" aria-labelledby="interview-info-heading">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <h2 id="interview-info-heading" class="text-h4 font-semibold">{{ __('recruitment-applicant.interviews.information') }}</h2>
                    <p class="mt-1 text-sm text-secondary-medium">
                        <span class="font-medium text-ink">{{ $application->applicant?->full_name }}</span>
                        &middot; {{ $application->campaign?->vacancy?->position?->title ?? __('recruitment-applicant.no_vacancy') }}
                        &middot; {{ __('recruitment-applicant.statuses.'.$application->status) }}
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    @if ($sourceLabel)
                        <x-tag variant="soft" data-testid="interview-source">{{ $sourceLabel }}</x-tag>
                    @endif
                    <x-tag variant="soft" class="num" data-testid="interview-number">{{ __('recruitment-applicant.interviews.number_label', ['number' => $interviewNumber]) }}</x-tag>
                </div>
            </div>
            <p class="text-small text-secondary-medium">{{ $interview ? __('recruitment-applicant.interviews.number_kept_hint') : __('recruitment-applicant.interviews.number_auto_hint') }}</p>

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div>
                    <x-forms.input-label for="objective" :value="__('recruitment-applicant.interviews.objective')" />
                    <x-forms.select2-input id="objective" wire:model.live="objective">
                        <option value="">{{ __('recruitment-applicant.interviews.objective_none') }}</option>
                        @foreach ($objectivePresets as $preset)
                            <option value="{{ $preset }}">{{ __('recruitment-applicant.interviews.objectives.'.$preset) }}</option>
                        @endforeach
                        <option value="{{ Form::OBJECTIVE_OTHER }}">{{ __('recruitment-applicant.interviews.objective_other') }}</option>
                    </x-forms.select2-input>
                    <p class="mt-1 text-small text-secondary-medium">{{ __('recruitment-applicant.interviews.objective_hint') }}</p>
                    @if ($objective !== Form::OBJECTIVE_OTHER)
                        <x-forms.input-error field="objective" input-id="objective" />
                    @endif
                </div>

                @if ($objective === Form::OBJECTIVE_OTHER)
                    <div>
                        <x-forms.input-label for="objectiveOther" :value="__('recruitment-applicant.interviews.objective_other_label')" />
                        <x-forms.input id="objectiveOther" model="objectiveOther" maxlength="{{ (int) config('recruitment.interviews.objective_max_length', 120) }}" :placeholder="__('recruitment-applicant.interviews.objective_other_placeholder')" />
                        <x-forms.input-error field="objective" input-id="objectiveOther" />
                    </div>
                @endif
            </div>
        </section>

        <section class="space-y-4 rounded-surface border border-secondary-soft bg-card p-4 shadow-e1 sm:p-6">
            <h2 class="text-h4 font-semibold">{{ __('recruitment-applicant.interviews.scheduling') }}</h2>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <x-forms.input-label for="startsAt" required :value="__('recruitment-applicant.interviews.starts_at')" />
                    <x-forms.input id="startsAt" type="datetime-local" model="startsAt" update="live.change" required />
                    <p class="mt-1 text-small text-secondary-medium">{{ __('recruitment-applicant.interviews.times_in', ['timezone' => $timezone]) }}</p>
                    <x-forms.input-error field="startsAt" input-id="startsAt" />
                </div>

                <div>
                    <x-forms.input-label for="duration" required :value="__('recruitment-applicant.interviews.duration')" />
                    <x-forms.select2-input id="duration" wire:model="duration">
                        @foreach ([15, 30, 45, 60, 90, 120, 180, 240] as $minutes)
                            <option value="{{ $minutes }}">{{ __('recruitment-applicant.interviews.minutes', ['count' => $minutes]) }}</option>
                        @endforeach
                    </x-forms.select2-input>
                    <x-forms.input-error field="duration" input-id="duration" />
                </div>
            </div>

            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                <div>
                    <x-forms.input-label for="locationType" required :value="__('recruitment-applicant.interviews.location')" />
                    <x-forms.select2-input id="locationType" wire:model.live="locationType">
                        @foreach (RecruitmentInterviewLocationType::values() as $value)
                            <option value="{{ $value }}">{{ __('recruitment-applicant.interviews.location_types.'.$value) }}</option>
                        @endforeach
                    </x-forms.select2-input>
                    <x-forms.input-error field="locationType" input-id="locationType" />
                </div>

                <div class="md:col-span-2">
                    @if ($locationType === RecruitmentInterviewLocationType::Online)
                        <x-forms.input-label for="meetingUrl" required :value="__('recruitment-applicant.interviews.meeting_url')" />
                        <x-forms.input id="meetingUrl" type="url" model="meetingUrl" placeholder="https://" required />
                        <p class="mt-1 text-small text-secondary-medium">{{ __('recruitment-applicant.interviews.meeting_url_hint') }}</p>
                        <x-forms.input-error field="meetingUrl" input-id="meetingUrl" />

                        <x-forms.input-label for="locationValue" class="mt-3" :value="__('recruitment-applicant.interviews.platform')" />
                        <x-forms.input id="locationValue" model="locationValue" :placeholder="__('recruitment-applicant.interviews.platform_placeholder')" />
                    @else
                        <x-forms.input-label for="locationValue" required :value="__('recruitment-applicant.interviews.address')" />
                        <x-forms.input id="locationValue" model="locationValue" required />
                    @endif
                    <x-forms.input-error field="locationValue" input-id="locationValue" />
                </div>
            </div>
        </section>

        @if ($shortNoticeReschedule)
            <p role="status" class="rounded-control border border-line bg-soft p-3 text-small text-ink">
                {{ __('recruitment-applicant.interviews.short_notice', ['hours' => $shortNoticeHours]) }}
                @if ($notifyCandidate)
                    {{ __('recruitment-applicant.interviews.short_notice_email') }}
                @endif
            </p>
        @endif

        <section class="space-y-4 rounded-surface border border-secondary-soft bg-card p-6 shadow-e1">
            <div>
                <h2 class="text-h4 font-semibold">{{ __('recruitment-applicant.interviews.participants') }}</h2>
                <p class="mt-1 text-sm text-secondary-medium">{{ __('recruitment-applicant.interviews.participants_hint') }}</p>
                @if ($interview?->isTieBreak())
                    {{-- The 2–3 reviewer rule is checked on save; said up front so it is not a surprise. --}}
                    <p class="mt-2 rounded-control border border-line bg-soft p-3 text-small text-ink" data-testid="tie-break-panel-rule">{{ __('recruitment-applicant.interviews.draft.panel_rule') }}</p>
                @endif
            </div>

            <div class="rounded-control border border-neutral-200 bg-neutral-50 p-4">
                <h3 class="text-sm font-semibold text-neutral-900">{{ __('recruitment-applicant.interviews.required_panel') }}</h3>
                <p class="mt-1 text-small text-secondary-medium">{{ __('recruitment-applicant.interviews.required_panel_hint') }}</p>

                @if (! isset($requiredParticipantOwners[RecruitmentInterviewRequiredParticipant::SEAT_MANAGER]))
                    <p role="alert" class="mt-3 rounded-control border border-primary bg-card p-3 text-sm text-primary">
                        {{ __('recruitment-applicant.interviews.errors.required_manager_missing') }}
                    </p>
                @endif

                <div class="mt-3 grid gap-4 md:grid-cols-2">
                    @foreach (RecruitmentInterviewRequiredParticipant::seats() as $seat)
                        @continue(! isset($requiredParticipantOwners[$seat]))
                        @php
                            $owner = $requiredOwners->get((int) $requiredParticipantOwners[$seat]);
                            $attendee = $requiredAttendees->get((int) ($requiredParticipants[$seat] ?? 0));
                        @endphp
                        <div wire:key="required-seat-{{ $seat }}">
                            <x-forms.input-label for="requiredParticipant-{{ $seat }}" required :value="__('recruitment-applicant.interviews.required_seats.'.$seat)" />
                            <p class="mb-2 text-small text-secondary-medium">
                                {{ __('recruitment-applicant.interviews.seat_owner', ['name' => $owner?->profile?->name ?? $owner?->email ?? '—']) }}
                                @if ($attendee && $owner && ! $attendee->is($owner))
                                    · {{ __('recruitment-applicant.interviews.attending_on_behalf', ['name' => $attendee->profile?->name ?? $attendee->email]) }}
                                @endif
                            </p>
                            <x-recruitment.staff-picker id="requiredParticipant-{{ $seat }}" wire:model="requiredParticipants.{{ $seat }}"
                                :candidates="$substituteCandidates" :seat-owner="(int) $requiredParticipantOwners[$seat]"
                                :selected-id="(int) ($requiredParticipants[$seat] ?? 0)" />
                        </div>
                    @endforeach
                </div>
                <x-forms.input-error field="requiredParticipants" input-id="requiredParticipant-hr" />
            </div>

            <div class="grid grid-cols-1 items-end gap-3 md:grid-cols-[1fr_12rem_auto]" wire:key="participant-picker">
                <div>
                    <x-forms.input-label for="newParticipantId" :value="__('recruitment-applicant.interviews.add_participant')" />
                    <x-recruitment.staff-picker id="newParticipantId" wire:model="newParticipantId" :candidates="$candidates" />
                </div>
                <div>
                    <x-forms.input-label for="newParticipantRole" :value="__('recruitment-applicant.interviews.participant_role')" />
                    <x-forms.select2-input id="newParticipantRole" wire:model="newParticipantRole">
                        @foreach (RecruitmentInterviewParticipant::roles() as $role)
                            <option value="{{ $role }}">{{ __('recruitment-applicant.interviews.roles.'.$role) }}</option>
                        @endforeach
                    </x-forms.select2-input>
                </div>
                <button type="button" wire:click="addParticipant" class="rounded-control border border-primary px-4 py-2 text-sm font-semibold text-primary transition hover:bg-selection focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ink">
                    {{ __('recruitment-applicant.interviews.add') }}
                </button>
            </div>
            <x-forms.input-error field="participants" input-id="newParticipantId" />

            @if ($participants === [])
                <p class="text-sm text-secondary-medium">{{ __('recruitment-applicant.interviews.no_participants') }}</p>
            @else
                <ul class="divide-y divide-secondary-soft text-sm">
                    @foreach ($participants as $userId => $role)
                        @php $user = $chosen->get((int) $userId); @endphp
                        <li class="flex flex-wrap items-center justify-between gap-3 py-2" wire:key="participant-{{ $userId }}">
                            <div>
                                <span class="font-medium">{{ $user?->profile?->name ?? $user?->email ?? '#'.$userId }}</span>
                                <span class="text-secondary-medium">&middot; {{ __('recruitment-applicant.interviews.roles.'.$role) }}</span>
                                @unless (RecruitmentInterviewSchedulingService::isActiveUser($user))
                                    <span class="ms-2 rounded-control bg-secondary-soft/60 px-2 py-0.5 text-caption font-semibold text-secondary-dark">{{ __('recruitment-applicant.interviews.inactive') }}</span>
                                @endunless
                            </div>
                            <button type="button" wire:click="removeParticipant({{ (int) $userId }})" class="min-h-11 text-secondary-dark underline decoration-secondary-light underline-offset-4 hover:text-primary sm:min-h-0">{{ __('recruitment-applicant.interviews.remove') }}</button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="space-y-4 rounded-surface border border-secondary-soft bg-card p-6 shadow-e1">
            @if ($editing)
                <div>
                    <x-forms.input-label for="reason" :value="__('recruitment-applicant.interviews.reschedule_reason')" />
                    <x-forms.textarea id="reason" wire:model="reason" rows="3" />
                    <p class="mt-1 text-small text-secondary-medium">{{ __('recruitment-applicant.interviews.reschedule_reason_hint', ['min' => RecruitmentInterviewSchedulingService::MIN_REASON]) }}</p>
                    <x-forms.input-error field="reason" input-id="reason" />
                </div>
            @endif

            <label class="flex items-start gap-2 text-sm">
                <input type="checkbox" wire:model.live="notifyCandidate" class="mt-0.5 size-4 rounded-inset border-secondary-light text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ink">
                <span>
                    {{ $editing ? __('recruitment-applicant.interviews.notify_candidate_change') : __('recruitment-applicant.interviews.notify_candidate') }}
                    <span class="block text-small text-secondary-medium">{{ __('recruitment-applicant.interviews.notify_candidate_hint') }}</span>
                </span>
            </label>

            <div class="flex justify-end gap-3">
                <x-button type="submit" wire:loading.attr="disabled">
                    {{ $isDraft ? __('recruitment-applicant.interviews.draft.save') : ($editing ? __('recruitment-applicant.interviews.save_changes') : __('recruitment-applicant.interviews.schedule')) }}
                </x-button>
            </div>
        </section>
    </form>
</div>
