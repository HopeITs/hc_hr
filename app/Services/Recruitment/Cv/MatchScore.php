<?php

namespace App\Services\Recruitment\Cv;

use App\Models\RecruitmentAiScreening;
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
 *
 * That is the rules score. The stored score, the one that ranks, blends it
 * with the AI screening's score when there is a completed one
 * (recruitment.cv.score_blend, 60 AI / 40 rules, decided 2026-12-02):
 *
 *     final = round( (ai_w × ai + rules_w × rules) / (ai_w + rules_w) )
 *
 * With no completed AI screening the rules score stands alone, so an AI
 * outage never sends anyone to the archive. The version says which it was:
 * `{score_version}` alone, or `{score_version}+ai` for a blended score.
 */
class MatchScore
{
    public const AI_SUFFIX = '+ai';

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
        $rules = $analysis === null ? 0 : $this->fromComparison($analysis->comparison_json);
        $version = (string) config('recruitment.cv.score_version', '2');

        // Fresh: the screening may have been written a moment ago.
        $screening = RecruitmentAiScreening::query()->where('application_id', $application->getKey())->first();
        $ai = $analysis !== null && $screening?->isCompleted() && $screening->score !== null
            ? max(0, min(100, (int) $screening->score))
            : null;

        $score = $rules === null ? null : $this->blend($rules, $ai);

        $application->forceFill([
            'match_score' => $score,
            'match_score_version' => $score !== null && $ai !== null ? $version.self::AI_SUFFIX : $version,
            'match_scored_at' => now(),
        ])->save();

        return $score;
    }

    /** The score that ranks: the rules score, blended with the AI's when there is one. */
    public function blend(int $rules, ?int $ai): int
    {
        if ($ai === null) {
            return $rules;
        }

        $weights = (array) config('recruitment.cv.score_blend', []);
        $aiWeight = max(0, (float) ($weights['ai'] ?? 0));
        $rulesWeight = max(0, (float) ($weights['rules'] ?? 0));
        $total = $aiWeight + $rulesWeight;

        return $total > 0 ? (int) round(($aiWeight * $ai + $rulesWeight * $rules) / $total) : $rules;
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
