<?php

namespace App\Console\Commands;

use App\Exports\IncompletePositionsExport;
use App\Models\Position;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Positions whose responsibilities or qualifications are empty. The position
 * form requires both, so none of these can be saved, not even to change the
 * electronics its new holders are asked for, until HR fills them in. Reads
 * only; --export writes the list as a spreadsheet for HR.
 */
class ReportIncompletePositions extends Command
{
    protected $signature = 'positions:incomplete
        {--export= : Write the list to this .xlsx path (relative to storage/app)}
        {--inactive : Include inactive positions}';

    protected $description = 'List positions missing responsibilities or qualifications (they cannot be saved until completed)';

    public function handle(): int
    {
        $rows = $this->rows();

        if ($rows->isEmpty()) {
            $this->info('Every position has its responsibilities and qualifications.');

            return self::SUCCESS;
        }

        $this->table(['ID', 'Title (EN)', 'Title (AR)', 'City', 'Department', 'Active', 'Holders', 'Missing'], $rows->map(fn (array $row) => array_values($row))->all());
        $this->warn("{$rows->count()} position(s) cannot be saved until these fields are filled in.");

        if ($path = $this->option('export')) {
            Excel::store(new IncompletePositionsExport($rows), $path);
            $this->info('Written to '.storage_path('app/'.$path));
        }

        return self::SUCCESS;
    }

    /** @return Collection<int, array<string, mixed>> */
    public function rows(): Collection
    {
        $blank = fn ($query, string $column) => $query->whereNull($column)->orWhereRaw("TRIM({$column}) = ''");

        return Position::query()
            ->with(['city', 'center.city', 'department'])
            ->when(! $this->option('inactive'), fn ($query) => $query->where('is_active', true))
            ->where(fn ($query) => $query
                ->where(fn ($q) => $blank($q, 'responsibilities'))
                ->orWhere(fn ($q) => $blank($q, 'qualifications')))
            ->orderBy('id')
            ->get()
            ->map(fn (Position $position) => [
                'id' => $position->id,
                'title_en' => $position->title_en,
                'title_ar' => $position->title_ar,
                'city' => $position->city?->slug ?? $position->center?->city?->slug,
                'department' => $position->department?->code,
                'active' => $position->is_active ? 'yes' : 'no',
                'holders' => (int) $position->exist_emp,
                'missing' => collect(['responsibilities', 'qualifications'])
                    ->filter(fn (string $column) => trim((string) $position->{$column}) === '')
                    ->implode(', '),
            ]);
    }
}
