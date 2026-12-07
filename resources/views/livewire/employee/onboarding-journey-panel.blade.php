{{--
    A new volunteer's onboarding journey (D4-I, DEC-09, docs/ux/journeys.md).
    One row per step: status (icon + words + fill, never colour), who acts,
    due date, what blocks it, and the one action HR can take now. Nothing
    here is a permission: every action re-checks on the server.
--}}
@php
    use App\Services\OnboardingJourneys;

    $locale = app()->getLocale();
    $date = fn ($value) => $value?->timezone(config('app.timezone'))->translatedFormat('d M Y');
    $by = fn ($user) => $user?->profile?->nameForLocale($locale) ?? $user?->email ?? __('general.unknown');

    $tones = [
        OnboardingJourneys::STATE_DONE => ['done', 'check-circle'],
        OnboardingJourneys::STATE_TODO => ['attn', 'alert'],
        OnboardingJourneys::STATE_WAITING => ['wait', 'clock'],
        OnboardingJourneys::STATE_PROBLEM => ['stop', 'warning'],
    ];

    $doneCount = collect($steps ?? [])->where('state', OnboardingJourneys::STATE_DONE)->count();
@endphp

<div>
    @if ($steps)
        <section data-testid="onboarding-journey" aria-labelledby="onboarding-journey-title"
            class="mb-4 rounded-control border border-line-soft bg-card p-4 text-body">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="onboarding-journey-title" class="font-semibold text-ink">@lang('employees.journey.title')</h2>
                <p class="text-small text-ink-2">
                    @if ($journey?->completed_at)
                        {{ __('employees.journey.completed-on', ['date' => $date($journey->completed_at)]) }}
                    @else
                        {{ __('employees.journey.progress', ['done' => $doneCount, 'total' => count($steps)]) }}
                    @endif
                </p>
            </div>

            <ol class="mt-3 divide-y divide-line-soft">
                @foreach ($steps as $index => $step)
                    @php
                        [$tone, $icon] = $tones[$step['state']];
                        $key = $step['key'];
                        $isDone = $step['state'] === OnboardingJourneys::STATE_DONE;
                    @endphp
                    <li class="grid gap-2 py-3 sm:grid-cols-[minmax(0,1fr)_auto]" data-step="{{ $key }}" data-state="{{ $step['state'] }}">
                        <div class="min-w-0">
                            <p class="flex flex-wrap items-center gap-2 font-medium text-ink">
                                <span class="num text-ink-3" aria-hidden="true">{{ $index + 1 }}.</span>
                                <span>@lang("employees.journey.step.{$key}")</span>
                                <x-status :tone="$tone" :icon="$icon" :label="$step['state'] === OnboardingJourneys::STATE_TODO && $step['owner'] !== 'hr' ? __('employees.journey.state.todo-'.$step['owner']) : __('employees.journey.state.'.$step['state'])" />
                                @if ($step['late'])
                                    <x-tag variant="late" :label="__('employees.journey.late')" />
                                @endif
                            </p>

                            <dl class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-small text-ink-2">
                                <div class="flex gap-1">
                                    <dt>@lang('employees.journey.owner'):</dt>
                                    <dd>@lang('employees.journey.owner-'.$step['owner'])</dd>
                                </div>
                                @if ($step['due'])
                                    <div class="flex gap-1">
                                        <dt>@lang('employees.journey.due'):</dt>
                                        <dd class="num">{{ $date($step['due']) }}</dd>
                                    </div>
                                @endif
                                @if ($step['blocked_by'])
                                    <div class="flex gap-1">
                                        <dt>@lang('employees.journey.after'):</dt>
                                        <dd>@lang('employees.journey.step.'.$step['blocked_by'])</dd>
                                    </div>
                                @endif
                            </dl>

                            {{-- What this step is waiting on, or how it was done. --}}
                            @switch($key)
                                @case('account')
                                    @if ($step['note'] === 'account-missing' && $canCreateLoginAccount)
                                        <p class="mt-1 text-small text-ink-2">@lang('employees.journey.account-missing')</p>
                                    @elseif ($step['note'] === 'account-link-held')
                                        <p class="mt-1 text-small text-ink-2">@lang('employees.journey.account-link-held')</p>
                                    @endif
                                    @if ($temporaryPassword)
                                        {{-- Handed over on the first day; changed at the first sign-in (EnsurePasswordChanged). --}}
                                        <div class="mt-2 rounded-control border border-line bg-soft p-2" data-testid="temporary-password">
                                            <p class="text-small text-ink-2">@lang('employees.journey.temporary-password')</p>
                                            <p class="mt-0.5 font-bold text-ink num" dir="ltr"><bdi>{{ $temporaryPassword }}</bdi></p>
                                            <p class="mt-0.5 text-caption text-ink-2">@lang('employees.journey.temporary-password-hint')</p>
                                        </div>
                                    @endif
                                    @if ($canReissueTemporaryPassword)
                                        <x-button variant="link" size="sm" class="mt-1" wire:click="reissueTemporaryPassword" data-testid="reissue-temporary-password">@lang('employees.journey.temporary-password-reissue')</x-button>
                                    @endif
                                    @break

                                @case('card')
                                    @if ($isDone)
                                        <p class="mt-1 text-small text-ink-2">{{ __('employees.journey.card-done-by', ['date' => $date($step['data']['handed_over_at']), 'name' => $by($step['data']['handed_over_by'])]) }}</p>
                                    @elseif ($step['note'])
                                        <p class="mt-1 text-small text-ink-2">{{ __($step['note']) }}</p>
                                    @elseif ($step['data']['digital_ready'])
                                        <p class="mt-1 text-small text-ink-2">@lang('employees.journey.card-help')</p>
                                    @endif
                                    @break

                                @case('electronics')
                                @case('other_items')
                                    @if ($key === 'electronics' && $step['data']['deliverer'] && ! $isDone)
                                        <p class="mt-1 text-small text-ink-2">{{ __('employees.journey.electronics-deliverer', ['name' => $step['data']['deliverer']->name]) }}</p>
                                    @endif
                                    @if ($step['note'])
                                        <p class="mt-1 text-small text-ink-2">@lang('employees.journey.'.$step['note'])</p>
                                    @endif
                                    @if (! $isDone && $step['data']['missing']->isNotEmpty())
                                        <p class="mt-1 text-small text-ink-2">
                                            {{ __('employees.journey.missing-items') }}:
                                            {{ $step['data']['missing']->map(fn ($item) => $item['deliverer']
                                                ? __('employees.journey.item-by', ['item' => $item['name'], 'name' => $item['deliverer']->name])
                                                : __('employees.journey.item-nobody', ['item' => $item['name']]))->implode(' · ') }}
                                        </p>
                                    @endif
                                    @break

                                @case('manager_orientation')
                                    @if ($isDone)
                                        <p class="mt-1 text-small text-ink-2">{{ __('employees.journey.orientation-done-by', ['date' => $date($step['data']['scheduled_for']), 'name' => $by($step['data']['completed_by'])]) }}</p>
                                    @else
                                        <p class="mt-1 text-small text-ink-2">@lang('employees.journey.manager-help')</p>
                                        <p class="mt-1 text-small text-ink-2">
                                            {{ $step['data']['managers']->isNotEmpty()
                                                ? __('employees.journey.manager-names', ['names' => $step['data']['managers']->map(fn ($manager) => $manager->name)->implode(', ')])
                                                : __('employees.journey.manager-none') }}
                                        </p>
                                        @if ($step['data']['scheduled_for'])
                                            <p class="mt-1 text-small text-ink-2">{{ __('employees.journey.orientation-on', ['date' => $date($step['data']['scheduled_for'])]) }}</p>
                                        @endif
                                    @endif
                                    @break

                                @case('guideline')
                                    @if ($step['note'])
                                        <p class="mt-1 text-small text-ink-2">@lang('employees.journey.'.$step['note'])</p>
                                    @elseif (! $isDone)
                                        <p class="mt-1 text-small text-ink-2">{{ __('employees.journey.guideline-pending', ['count' => $step['data']['pending']->count(), 'total' => $step['data']['required']]) }}</p>
                                    @endif
                                    @break

                                @case('policies')
                                    @if ($step['note'])
                                        <p class="mt-1 text-small text-ink-2">@lang('employees.journey.'.$step['note'])</p>
                                    @elseif (! $isDone)
                                        <p class="mt-1 text-small text-ink-2">{{ __('employees.journey.policies-pending', ['count' => $step['data']['pending']->count(), 'total' => $step['data']['required']]) }}</p>
                                    @endif
                                    @break

                                @case('orientation')
                                    @if ($isDone)
                                        <p class="mt-1 text-small text-ink-2">{{ __('employees.journey.orientation-done-by', ['date' => $date($step['data']['scheduled_for']), 'name' => $by($step['data']['completed_by'])]) }}</p>
                                    @elseif ($step['data']['scheduled_for'])
                                        <p class="mt-1 text-small text-ink-2">{{ __('employees.journey.orientation-on', ['date' => $date($step['data']['scheduled_for'])]) }}</p>
                                    @endif
                                    @break
                            @endswitch
                        </div>

                        {{-- The one action for this step, if HR has one now. --}}
                        <div class="flex flex-wrap items-start gap-2 sm:justify-end">
                            @if ($key === 'account' && $step['note'] && $canCreateLoginAccount)
                                <x-button size="sm" wire:click="createLoginAccount" data-testid="create-login-account">
                                    @lang('employees.journey.create-account')
                                </x-button>
                            @elseif ($key === 'contract')
                                @if ($isDone && $step['data']['contract_id'] && $canViewContracts)
                                    <x-button variant="link" size="sm" :href="route('contracts.show', $step['data']['contract_id'])">@lang('employees.journey.open-contract')</x-button>
                                @elseif ($step['state'] === OnboardingJourneys::STATE_TODO && $canCreateContracts)
                                    <x-button variant="outline" size="sm" :href="route('contracts.create')">@lang('employees.onboarding.create-contract')</x-button>
                                @endif
                            @elseif ($key === 'card' && $journey)
                                @if ($isDone)
                                    <x-button variant="quiet" size="sm" wire:click="confirmReopen('card')">@lang('employees.journey.reopen')</x-button>
                                @elseif ($step['state'] === OnboardingJourneys::STATE_TODO)
                                    <x-button variant="outline" size="sm" icon="check" wire:click="markCardHandedOver" data-testid="card-handed-over">@lang('employees.journey.card-action')</x-button>
                                @endif
                            @elseif ($key === 'manager_orientation' && $journey)
                                @if ($isDone)
                                    <x-button variant="quiet" size="sm" wire:click="confirmReopen('manager_orientation')">@lang('employees.journey.reopen')</x-button>
                                @else
                                    <form wire:submit="scheduleManagerOrientation" class="flex flex-wrap items-end gap-2">
                                        <div>
                                            <label for="manager-orientation-date" class="block text-small text-ink-2">@lang('employees.journey.orientation-date')</label>
                                            <x-forms.date-input id="manager-orientation-date" wire:model="managerDate" class="!w-auto"
                                                :aria-invalid="$errors->has('managerDate') ? 'true' : 'false'" />
                                        </div>
                                        <x-button variant="outline" size="sm" type="submit" target="scheduleManagerOrientation">
                                            {{ $step['data']['scheduled_for'] ? __('employees.journey.reschedule') : __('employees.journey.schedule') }}
                                        </x-button>
                                        @if ($step['data']['can_complete'])
                                            <x-button size="sm" icon="check" wire:click="completeManagerOrientation" data-testid="manager-orientation-done">@lang('employees.journey.orientation-action')</x-button>
                                        @endif
                                    </form>
                                    <p class="w-full text-small text-primary" role="alert">@error('managerDate'){{ $message }}@enderror</p>
                                @endif
                            @elseif ($key === 'electronics' && $journey && ! $isDone && $step['data']['candidates']->count() > 1)
                                <div class="flex flex-wrap items-end gap-2">
                                    <div>
                                        <label for="electronics-deliverer" class="block text-small text-ink-2">@lang('employees.journey.deliverer-choose')</label>
                                        <select id="electronics-deliverer" class="rounded-control border border-line bg-card px-2 py-1 text-small text-ink"
                                            wire:change="chooseElectronicsDeliverer($event.target.value)" data-testid="electronics-deliverer">
                                            <option value="">—</option>
                                            @foreach ($step['data']['candidates'] as $candidate)
                                                <option value="{{ $candidate->id }}" @selected((int) $journey->electronics_deliverer_id === $candidate->id)>{{ $candidate->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                            @elseif (in_array($key, ['policies', 'guideline'], true) && $journey && $step['state'] === OnboardingJourneys::STATE_PROBLEM)
                                <x-button variant="outline" size="sm" :href="route('onboarding.required-policies')">@lang('employees.journey.open-policies-admin')</x-button>
                            @elseif ($key === 'orientation' && $journey)
                                @if ($isDone)
                                    <x-button variant="quiet" size="sm" wire:click="confirmReopen('orientation')">@lang('employees.journey.reopen')</x-button>
                                @else
                                    <form wire:submit="scheduleOrientation" class="flex flex-wrap items-end gap-2">
                                        <div>
                                            <label for="orientation-date" class="block text-small text-ink-2">@lang('employees.journey.orientation-date')</label>
                                            <x-forms.date-input id="orientation-date" wire:model="orientationDate" class="!w-auto"
                                                aria-describedby="orientation-date-error" :aria-invalid="$errors->has('orientationDate') ? 'true' : 'false'" />
                                        </div>
                                        <x-button variant="outline" size="sm" type="submit" target="scheduleOrientation">
                                            {{ $step['data']['scheduled_for'] ? __('employees.journey.reschedule') : __('employees.journey.schedule') }}
                                        </x-button>
                                        @if ($step['data']['can_complete'])
                                            <x-button size="sm" icon="check" wire:click="completeOrientation" data-testid="orientation-done">@lang('employees.journey.orientation-action')</x-button>
                                        @endif
                                    </form>
                                    <p id="orientation-date-error" class="w-full text-small text-primary" role="alert">@error('orientationDate'){{ $message }}@enderror</p>
                                @endif
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>

            {{-- The Mug is outside the journey: it never holds the completion back. --}}
            @if ($mug)
                <p class="mt-3 flex flex-wrap items-center gap-2 border-t border-line-soft pt-3 text-small text-ink-2" data-testid="onboarding-mug">
                    <span class="font-medium text-ink">@lang('employees.journey.mug')</span>
                    @if ($mug['delivered'])
                        <x-status tone="done" icon="check-circle" :label="__('employees.journey.mug-done')" />
                    @elseif ($mug['due'])
                        <x-status tone="attn" icon="alert" :label="__('employees.journey.mug-due')" />
                    @else
                        <span>@lang('employees.journey.mug-not-due')</span>
                    @endif
                </p>
            @endif
        </section>
    @endif
</div>
