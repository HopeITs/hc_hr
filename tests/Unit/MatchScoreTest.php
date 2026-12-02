<?php

namespace Tests\Unit;

use App\Services\Recruitment\Cv\MatchScore;
use Tests\TestCase;

/** M4: the match score formula, against fixed comparisons. */
class MatchScoreTest extends TestCase
{
    private MatchScore $score;

    protected function setUp(): void
    {
        parent::setUp();

        config(['recruitment.cv.score_weights' => ['keywords' => 70, 'experience' => 15, 'education' => 15]]);
        $this->score = new MatchScore;
    }

    public function test_every_facet_met_scores_one_hundred(): void
    {
        $this->assertSame(100, $this->score->fromComparison($this->comparison(4, 4, 'met', 'met')));
    }

    public function test_nothing_met_scores_zero(): void
    {
        $this->assertSame(0, $this->score->fromComparison($this->comparison(0, 4, 'not_met', 'not_met')));
    }

    public function test_keywords_are_the_main_part(): void
    {
        // 70 × 2/4 + 15 + 0 = 50
        $this->assertSame(50, $this->score->fromComparison($this->comparison(2, 4, 'met', 'not_met')));
        // 70 × 1 + 0 + 0 = 70
        $this->assertSame(70, $this->score->fromComparison($this->comparison(4, 4, 'not_met', 'unknown')));
    }

    public function test_a_facet_not_found_in_the_cv_counts_as_not_met(): void
    {
        $comparison = $this->comparison(3, 3, 'met', 'met');
        $comparison['experience'] = ['outcome' => 'unknown', 'required' => 3];

        $this->assertSame(85, $this->score->fromComparison($comparison));
    }

    public function test_a_facet_the_request_did_not_ask_for_drops_out(): void
    {
        // Experience not asked for: keywords 70 and education 15 share the whole.
        $comparison = $this->comparison(1, 2, 'not_applicable', 'met');
        $this->assertSame((int) round(100 * (70 * 0.5 + 15) / 85), $this->score->fromComparison($comparison));

        // Keywords not asked for: experience and education weigh half each.
        $comparison = $this->comparison(0, 0, 'met', 'not_met');
        $comparison['skills'] = ['outcome' => 'not_applicable', 'items' => []];
        $this->assertSame(50, $this->score->fromComparison($comparison));
    }

    public function test_a_qualification_text_naming_no_level_drops_out(): void
    {
        $comparison = $this->comparison(1, 1, 'met', 'met');
        $comparison['education'] = ['outcome' => 'unknown', 'requirement' => 'Good character'];

        $this->assertSame(100, $this->score->fromComparison($comparison));
    }

    public function test_a_request_asking_for_nothing_gives_no_score(): void
    {
        $this->assertNull($this->score->fromComparison([
            'experience' => ['outcome' => 'not_applicable'],
            'education' => ['outcome' => 'not_applicable'],
            'skills' => ['outcome' => 'not_applicable', 'items' => []],
        ]));
        $this->assertNull($this->score->fromComparison(null));
    }

    public function test_the_weights_follow_the_config(): void
    {
        config(['recruitment.cv.score_weights' => ['keywords' => 100, 'experience' => 0, 'education' => 0]]);

        $this->assertSame(25, $this->score->fromComparison($this->comparison(1, 4, 'met', 'met')));
    }

    public function test_the_ranking_score_is_sixty_percent_ai_and_forty_percent_rules(): void
    {
        config(['recruitment.cv.score_blend' => ['ai' => 60, 'rules' => 40]]);

        // 0.6 × 90 + 0.4 × 50 = 74
        $this->assertSame(74, $this->score->blend(50, 90));
        // The AI alone cannot lift a CV the rules found nothing in past 60.
        $this->assertSame(60, $this->score->blend(0, 100));
        $this->assertSame(40, $this->score->blend(100, 0));
    }

    public function test_without_an_ai_score_the_rules_score_stands_alone(): void
    {
        config(['recruitment.cv.score_blend' => ['ai' => 60, 'rules' => 40]]);

        $this->assertSame(50, $this->score->blend(50, null));
    }

    /** @return array<string, array<string, mixed>> */
    private function comparison(int $matched, int $total, string $experience, string $education): array
    {
        return [
            'experience' => ['outcome' => $experience],
            'education' => ['outcome' => $education],
            'skills' => ['outcome' => 'assessed', 'matched' => $matched, 'total' => $total, 'items' => []],
        ];
    }
}
