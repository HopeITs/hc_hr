<?php

namespace App\Support;

use App\Models\Position;

/**
 * Posts recruited without an application stage (M5): the Center Keeper.
 *
 * The list is `recruitment.no_application_position_titles`; no title is
 * written in a service. A position is one of them when its English or Arabic
 * title matches an entry once both are folded the way people type them
 * (SearchText::normalize: case, spacing, Arabic diacritics and letter forms),
 * so the positions' own "مُدَبِرة مركز" matches "مدبرة مركز".
 *
 * Read by the campaign form (preselects the mode) and by M6's evaluation
 * indicators (the position-title scope).
 */
final class NoApplicationPosts
{
    public static function includes(?Position $position): bool
    {
        if ($position === null) {
            return false;
        }

        $titles = array_map(
            fn (mixed $title): string => SearchText::normalize((string) $title),
            (array) config('recruitment.no_application_position_titles', []),
        );

        $own = array_filter([
            SearchText::normalize((string) $position->title_en),
            SearchText::normalize((string) $position->title_ar),
        ], fn (string $title): bool => $title !== '');

        return array_intersect($titles, $own) !== [];
    }
}
