<?php

namespace App\Support\Recruitment;

use App\Enums\ContractPlace;
use App\Enums\ContractType as EmploymentType;
use App\Models\ContractType;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentRequestPositionDetail;

/**
 * What the approved recruitment request said about the position, in the
 * offer form's own field names (scenario P5, finding 1): the offer starts
 * from it, and every field HR changes is marked "differs from the approved
 * request" — shown, recorded, never blocking.
 *
 * Read from the request the vacancy was opened from, its latest version (the
 * one the approvals ended on). A vacancy opened without a request has none.
 *
 * The salary is in here: callers show it only to whom may see the offer's pay.
 */
class ApprovedRequestTerms
{
    /** Offer form field => request detail value, the ones a request carries. */
    public const FIELDS = ['salary', 'currency', 'salaryPer', 'contractTypeId', 'employmentType', 'place', 'weeklyHours', 'startDate', 'endDate'];

    /** @return array<string, int|string> empty when there is no approved request */
    public static function forApplication(RecruitmentApplication $application): array
    {
        $detail = self::detail($application);

        if ($detail === null) {
            return [];
        }

        $contractType = $detail->contract_type_id
            ? ContractType::query()->recruitmentOptions()->find($detail->contract_type_id)
            : null;

        $terms = [
            'salary' => $detail->salary_amount !== null ? (string) $detail->salary_amount : '',
            'currency' => $detail->currency ?? '',
            'salaryPer' => $detail->salary_per ?? '',
            'contractTypeId' => $contractType?->getKey() ?? '',
            // A service contract is freelance, the one work type it allows; a
            // trial contract's work type is HR's to choose.
            'employmentType' => $contractType?->category === 'service' ? EmploymentType::Freelance : '',
            'place' => match ($detail->volunteer_type) {
                'onsite' => ContractPlace::Onsite,
                'remote' => ContractPlace::Online,
                default => '',
            },
            'weeklyHours' => $detail->weekly_hours ?? '',
            'startDate' => (string) ($detail->volunteer_period_start_date ?? $detail->expected_start_date)?->toDateString(),
            'endDate' => (string) $detail->volunteer_period_end_date?->toDateString(),
        ];

        return array_filter($terms, fn ($value): bool => $value !== '' && $value !== null);
    }

    /**
     * The fields whose value is not the approved one. A field the request
     * does not carry is never "different".
     *
     * @param  array<string, mixed>  $approved  forApplication()
     * @param  array<string, mixed>  $offer  the form's values
     * @return array<int, string>
     */
    public static function differences(array $approved, array $offer): array
    {
        return array_values(array_filter(
            array_keys($approved),
            fn (string $field): bool => self::normalize($field, $offer[$field] ?? '') !== self::normalize($field, $approved[$field]),
        ));
    }

    private static function normalize(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return $field === 'salary' ? number_format((float) $value, 2, '.', '') : (string) $value;
    }

    private static function detail(RecruitmentApplication $application): ?RecruitmentRequestPositionDetail
    {
        $request = ($application->vacancy ?? $application->campaign?->vacancy)?->createdFromRequest;

        return $request?->latestVersion?->positionDetail;
    }
}
