{{-- Opened from the table's bulk action. The AI only suggests: this panel is where a person accepts. Every id is re-scoped before anything is written. --}}
<div>
    @if ($result)
        <div id="bulk-ai-result" role="status" tabindex="-1" class="scroll-mt-24 rounded-control border border-line bg-card p-4 text-sm text-ink">
            <p class="font-semibold">{{ __('recruitment-applicant.ai_screening.bulk_done', ['shortlisted' => $result['shortlisted'], 'rejected' => $result['rejected']]) }}</p>
            <ul class="mt-1 list-inside list-disc text-ink-2">
                @foreach (['left_for_review', 'no_suggestion', 'ineligible', 'out_of_scope', 'queued', 'already_notified', 'no_recipient', 'queue_failed'] as $key)
                    @if (($result[$key] ?? 0) > 0)
                        <li @class(['font-semibold text-primary' => $key === 'queue_failed'])>{{ __('recruitment-applicant.ai_screening.bulk_outcome.'.$key, ['count' => $result[$key]]) }}</li>
                    @endif
                @endforeach
            </ul>
            <button type="button" wire:click="cancel" class="mt-2 cursor-pointer text-sm font-semibold underline">{{ __('recruitment-applicant.tags.dismiss') }}</button>
        </div>
    @endif

    @if ($open)
        <section class="rounded-surface border border-line bg-card p-4 sm:p-6">
            <h2 id="bulk-ai-title" tabindex="-1" class="scroll-mt-24 text-h4 font-semibold">{{ __('recruitment-applicant.ai_screening.bulk_title') }}</h2>
            <p class="mt-1 text-sm text-ink-2">
                {{ trans_choice('recruitment-applicant.tags.bulk_selected', count($applicationIds), ['count' => count($applicationIds)]) }}
                &middot; {{ __('recruitment-applicant.ai_screening.bulk_hint', ['max' => $limit]) }}
            </p>

            <ul class="mt-4 grid gap-2 text-sm sm:grid-cols-2">
                @foreach ($preview as $key => $count)
                    <li class="rounded-control border border-line-soft bg-soft px-3 py-2 num">
                        {{ __('recruitment-applicant.ai_screening.bulk_preview.'.$key, ['count' => $count]) }}
                    </li>
                @endforeach
            </ul>

            <label class="mt-4 flex items-start gap-2 text-sm">
                <input type="checkbox" wire:model="notify" class="mt-0.5 rounded border-line">
                <span>
                    {{ __('recruitment-applicant.decisions.bulk_notify') }}
                    <span class="block text-small text-ink-2">{{ __('recruitment-applicant.decisions.notify_hint') }}</span>
                </span>
            </label>
            <x-forms.input-error field="applicationIds" input-id="bulk-ai-selection" />

            <div class="mt-4 flex flex-wrap gap-3">
                <x-button type="button" wire:click="apply" wire:target="apply"
                    wire:confirm="{{ __('recruitment-applicant.ai_screening.bulk_confirm') }}">
                    {{ __('recruitment-applicant.ai_screening.bulk_apply') }}
                </x-button>
                <x-button variant="quiet" wire:click="cancel">
                    {{ __('recruitment-applicant.cancel') }}
                </x-button>
            </div>
        </section>
    @endif
</div>
