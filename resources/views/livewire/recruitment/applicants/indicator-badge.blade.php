<button type="button" aria-haspopup="dialog"
        x-on:click.stop="$dispatch('show-applicant-indicators', { applicationId: @js($applicationId), category: @js($indicator) })"
        class="inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap rounded-control bg-neutral-100 px-2 py-0.5 text-caption font-semibold text-secondary-dark hover:bg-selection focus-visible:outline-2 focus-visible:outline-offset-2">
    {{ __('recruitment-applicant.dashboard.'.$indicator) }}
    <span class="tabular-nums text-secondary-medium">{{ $count }}</span>
</button>
