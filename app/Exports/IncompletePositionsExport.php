<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;

/**
 * The positions HR has to complete before they can be edited: the rows of
 * positions:incomplete, one per position, with what is missing.
 */
class IncompletePositionsExport implements FromCollection, ShouldAutoSize, WithHeadings
{
    /** @param  Collection<int, array<string, mixed>>  $rows */
    public function __construct(private readonly Collection $rows) {}

    public function collection(): Collection
    {
        return $this->rows->map(fn (array $row) => array_values($row));
    }

    public function headings(): array
    {
        return ['ID', 'Title (EN)', 'Title (AR)', 'City', 'Department', 'Active', 'Holders', 'Missing'];
    }
}
