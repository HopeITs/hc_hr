<?php

namespace App\Services\Recruitment\Cv;

use App\Models\RecruitmentApplication;
use App\Models\RecruitmentCvAnalysis;

/**
 * M4: one match score, 0–100, per application, read from its stored CV
 * analysis (CvAnalyzer::compare()).
 *
 *     score = round( 100 × Σ weight_f × value_f / Σ weight_f )
 *
 * over the facets the request actually asked for:
 *   - keywords    value = matched / total keywords
 *   - experience  value = 1 when met, otherwise 0 (not met, or not found in the CV)
 *   - education   value = 1 when met, otherwise 0
 *
 * Weights are recruitment.cv.score_weights (70 / 15 / 15). A facet the
 * request did not ask for (`not_applicable`, or a qualification text naming
 * no level) drops out, and its weight is shared among the others by the
 * division. A request that asks for nothing at all gives no score (null): the
 * automatic shortlist leaves such a campaign to HR.
 *
 * No CV, or a CV that could not be read, scores 0.
 */
class MatchScore
{
    /** The score of one comparison, or null when the request asked for nothing. */
    public function fromComparison(?array $comparison): ?int
    {
        if ($comparison === null) {
            return null;
        }

        $weights = (array) config('recruitment.cv.score_weights', []);
        $values = array_filter([
            'keywords' => $this->keywords($comparison['skills'] ?? null),
            'experience' => $this->outcome($comparison['experience'] ?? null),
            'education' => $this->outcome($comparison['education'] ?? null),
        ], fn (?float $value): bool => $value !== null);

        $total = 0.0;
        $weighted = 0.0;
        foreach ($values as $facet => $value) {
            $weight = max(0, (float) ($weights[$facet] ?? 0));
            $total += $weight;
            $weighted += $weight * $value;
        }

        return $total > 0 ? (int) round(100 * $weighted / $total) : null;
    }

    /**
     * Scores the application from its latest completed CV analysis and stores
     * the score with the score version. Returns what was stored.
     */
    public function refresh(RecruitmentApplication $application): ?int
    {
        $analysis = RecruitmentCvAnalysis::query()
            ->where('application_id', $application->getKey())
            ->where('status', RecruitmentCvAnalysis::COMPLETED)
            ->latest('analyzed_at')
            ->latest('id')
            ->first();

        // No readable CV: nothing in it can match.
        $score = $analysis === null ? 0 : $this->fromComparison($analysis->comparison_json);

        $application->forceFill([
            'match_score' => $score,
            'match_score_version' => (string) config('recruitment.cv.score_version', '1'),
            'match_scored_at' => now(),
        ])->save();

        return $score;
    }

    private function keywords(mixed $skills): ?float
    {
        if (! is_array($skills) || ($skills['outcome'] ?? null) !== 'assessed' || (int) ($skills['total'] ?? 0) <= 0) {
            return null;
        }

        return min(1, max(0, (int) ($skills['matched'] ?? 0) / (int) $skills['total']));
    }

    private function outcome(mixed $facet): ?float
    {
        if (! is_array($facet)) {
            return null;
        }

        return match ($facet['outcome'] ?? null) {
            'met' => 1.0,
            // The request's own text named no level: nothing to compare with.
            'unknown' => array_key_exists('requirement', $facet) ? null : 0.0,
            'not_met' => 0.0,
            default => null,
        };
    }
}
