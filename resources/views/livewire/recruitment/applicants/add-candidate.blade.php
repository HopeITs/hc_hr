{{-- M5: candidates of a campaign with no application stage are added here by HR. --}}
<div>
    <x-card data-add-candidate>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0">
                <p class="flex items-center gap-2 text-body font-semibold text-ink">
                    <x-ic name="user" class="size-4 shrink-0" />
                    {{ __('recruitment-campaign.modes.no_application') }}
                </p>
                <p class="mt-1 text-small text-ink-2">{{ __('recruitment-applicant.add_candidate.intro') }}</p>
            </div>
            <x-button icon="plus" wire:click="open">{{ __('recruitment-applicant.add_candidate.open') }}</x-button>
        </div>
    </x-card>

    <x-modal.dialog id="formOpen" max-width="xl" :title="__('recruitment-applicant.add_candidate.title')"
        wire:model.defer="formOpen" close-action="requestClose" wire:ignore.self>
        @if ($formOpen)
            <form wire:submit="save" class="space-y-4" novalidate>
                <p class="text-small text-ink-2">{{ __('recruitment-applicant.add_candidate.hint', ['position' => $campaign->vacancy?->position?->title ?? '—']) }}</p>

                @error('campaign')
                    <p role="alert" class="hc-err">{{ $message }}</p>
                @enderror

                <div>
                    <x-forms.input-label for="candidate-full-name" required :value="__('recruitment-applicant.add_candidate.full_name')" />
                    <x-forms.input id="candidate-full-name" model="fullName" error-key="fullName" required autocomplete="off" maxlength="191" />
                    <x-forms.input-error field="fullName" input-id="candidate-full-name" />
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <x-forms.input-label for="candidate-phone" required :value="__('recruitment-applicant.add_candidate.phone')" />
                        <x-forms.input id="candidate-phone" type="tel" model="phone" error-key="phone" required inputmode="numeric" dir="ltr"
                            :hint="__('careers.phone_help')" />
                        <x-forms.input-error field="phone" input-id="candidate-phone" />
                    </div>
                    <div>
                        <x-forms.input-label for="candidate-email" :value="__('recruitment-applicant.add_candidate.email')" />
                        <x-forms.input id="candidate-email" type="email" model="email" error-key="email" dir="ltr" autocomplete="off" />
                        <x-forms.input-error field="email" input-id="candidate-email" />
                    </div>
                </div>

                <div>
                    <x-forms.input-label for="candidate-cv" :value="__('recruitment-applicant.add_candidate.cv')" />
                    <input id="candidate-cv" type="file" wire:model="cv" accept=".pdf,.doc,.docx"
                        class="mt-1 block w-full rounded-control border border-line bg-card px-3 py-2 text-small text-ink file:me-3 file:min-h-11 file:cursor-pointer file:rounded-control file:border-0 file:bg-surface file:px-4 file:font-semibold file:text-ink" />
                    <p class="mt-1 text-small text-ink-2">{{ __('recruitment-applicant.add_candidate.cv_hint') }}</p>
                    <x-forms.input-error field="cv" input-id="candidate-cv" />
                </div>

                <div>
                    <x-forms.input-label for="candidate-note" :value="__('recruitment-applicant.add_candidate.note')" />
                    <x-forms.textarea id="candidate-note" wire:model="note" rows="3" maxlength="5000" />
                    <x-forms.input-error field="note" input-id="candidate-note" />
                </div>

                <div class="flex flex-wrap gap-2">
                    <x-button type="submit" target="save">{{ __('recruitment-applicant.add_candidate.save') }}</x-button>
                    <x-button variant="outline" wire:click="requestClose('formOpen')" :loading="false">{{ __('recruitment-applicant.cancel') }}</x-button>
                </div>
            </form>
        @endif
    </x-modal.dialog>
</div>
