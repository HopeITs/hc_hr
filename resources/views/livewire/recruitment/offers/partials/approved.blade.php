{{--
    P5: what the approved recruitment request said about this field, under it.
    "Differs" is a marker, never a block. $field: the form field; $approved,
    $differs, $contractTypes from the form. Nothing when the request has no value.
--}}
@php
    use App\Support\Recruitment\OfferTerms;

    $value = $approved[$field] ?? null;
    $shown = match ($field) {
        'currency' => OfferTerms::currency((int) $value),
        'salaryPer' => OfferTerms::salaryPer((int) $value),
        'employmentType' => OfferTerms::employmentType((int) $value),
        'place' => OfferTerms::place((int) $value),
        'contractTypeId' => $contractTypes->firstWhere('id', (int) $value)?->name,
        default => (string) $value,
    };
@endphp
@if ($value !== null && $value !== '')
    <p class="mt-1 text-caption text-ink-2" data-approved="{{ $field }}">
        {{ __('recruitment-applicant.offers.approved_value', ['value' => $shown]) }}
        @if (in_array($field, $differs, true))
            <x-tag variant="soft" data-differs="{{ $field }}">{{ __('recruitment-applicant.offers.differs_from_request') }}</x-tag>
        @endif
    </p>
@endif
