<?php

namespace App\Services\AboutMe;

use App\Models\Employee;
use App\Models\Interest;
use Illuminate\Support\Collection;

/**
 * Keeps a person's interests in two places in step: the shared tags on
 * "About me" (interests / employee_interest) and the older comma list in
 * employees.interests, which HR's edit form, the dashboard card and the
 * profile's "Skills & Interests" card still read.
 *
 * Whichever side is edited, the other follows: About me writes both through
 * set(); an edit of the column (HR, or the older section) is carried to the
 * tags by Employee's saved hook through fromColumn().
 */
final class InterestSync
{
    public const MAX_LABEL = 60;

    public const MAX_PER_PERSON = 30;

    /** True while set() writes the column, so the saved hook does not echo it back. */
    private static bool $writing = false;

    /** The interest a typed label stands for, created when nothing matches. */
    public function resolve(string $label): ?Interest
    {
        $label = trim(preg_replace('/\s+/u', ' ', $label) ?? $label);
        $key = Interest::normalize($label);

        if ($label === '' || $key === '' || mb_strlen($label) > self::MAX_LABEL) {
            return null;
        }

        $found = Interest::query()->where('key_en', $key)->orWhere('key_ar', $key)->first();

        if ($found) {
            return $found;
        }

        $arabic = Interest::hasArabic($label);

        return Interest::query()->create([
            'label_en' => $arabic ? null : $label,
            'label_ar' => $arabic ? $label : null,
            'key_en' => $arabic ? null : $key,
            'key_ar' => $arabic ? $key : null,
            'is_suggested' => false,
        ]);
    }

    /**
     * Replace the person's interests.
     *
     * @param  array<int, string>  $labels
     * @return Collection<int, Interest> the interests the person did not have before
     */
    public function set(Employee $employee, array $labels): Collection
    {
        $interests = collect($labels)
            ->map(fn ($label): ?Interest => $this->resolve((string) $label))
            ->filter()
            ->unique('id')
            ->take(self::MAX_PER_PERSON)
            ->values();

        $before = $employee->interestTags()->pluck('interests.id');
        $employee->interestTags()->sync($interests->pluck('id')->all());

        self::$writing = true;

        try {
            $employee->forceFill(['interests' => $interests->isEmpty()
                ? null
                : json_encode($interests->map->label->all(), JSON_UNESCAPED_UNICODE)])->save();
        } finally {
            self::$writing = false;
        }

        $employee->unsetRelation('interestTags');

        return $interests->reject(fn (Interest $interest): bool => $before->contains($interest->id))->values();
    }

    /** The column was edited elsewhere: make the tags say the same. */
    public function fromColumn(Employee $employee): void
    {
        if (self::$writing) {
            return;
        }

        $raw = (string) $employee->interests;
        $decoded = json_decode($raw, true);
        $labels = is_array($decoded) ? $decoded : explode(',', $raw);

        $ids = collect($labels)
            ->map(fn ($label): ?Interest => $this->resolve((string) $label))
            ->filter()
            ->pluck('id')
            ->unique()
            ->take(self::MAX_PER_PERSON)
            ->all();

        $employee->interestTags()->sync($ids);
        $employee->unsetRelation('interestTags');
    }
}
