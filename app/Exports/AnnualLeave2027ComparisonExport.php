<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithProperties;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * The 2027 annual-leave comparison HR reviews before the new rules are
 * applied (L5 of docs/annual-leave-2027-tasks-ar.md): one row per contract
 * the new rules cover, current balance against the new one, in days.
 *
 * Leave figures only — never a pay figure.
 */
class AnnualLeave2027ComparisonExport implements FromArray, ShouldAutoSize, WithHeadings, WithProperties, WithTitle
{
    public const HEADINGS = [
        'Employee ID',
        'Employee',
        'City',
        'Contract ID',
        'Contract type',
        'Contract start',
        'Contract end',
        'Current balance (days)',
        'New balance (days)',
        'Difference (days)',
        'Tier (days a year)',
        'Service months before',
        'Carried over (days)',
        'Continuity',
        'Gap (days)',
        'Notes',
    ];

    /**
     * @param  list<array<int, mixed>>  $rows  in the order of HEADINGS
     */
    public function __construct(private readonly array $rows) {}

    public function array(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return self::HEADINGS;
    }

    public function title(): string
    {
        return 'Annual leave 2027';
    }

    public function properties(): array
    {
        return [
            'creator' => 'Hope HR',
            'title' => 'Annual leave 2027 comparison',
            'company' => 'Hope Center',
        ];
    }
}
