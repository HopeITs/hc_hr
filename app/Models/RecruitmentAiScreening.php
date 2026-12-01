<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the AI made of one application's CV against the vacancy: a 0–100
 * match score, a short summary, and a suggested decision.
 *
 * A suggestion, never a decision: nothing here moves an application. HR
 * accepts suggestions through RecruitmentApplicationStatusService, which
 * records each one as an ordinary decision under the HR user's name and
 * stamps applied_at here.
 *
 * The CV's text is not stored; the summary is written by the model from a
 * redacted copy (no name, phone, email or address).
 */
class RecruitmentAiScreening extends Model
{
    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    public const SUGGEST_SHORTLIST = 'shortlist';

    public const SUGGEST_REVIEW = 'review';

    public const SUGGEST_REJECT = 'reject';

    public const SUGGESTIONS = [self::SUGGEST_SHORTLIST, self::SUGGEST_REVIEW, self::SUGGEST_REJECT];

    protected $table = 'recruitment_ai_screenings';

    protected $guarded = ['id'];

    public function isCompleted(): bool
    {
        return $this->status === self::COMPLETED;
    }

    public function isApplied(): bool
    {
        return $this->applied_at !== null;
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(RecruitmentApplication::class, 'application_id');
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(RecruitmentApplicantFile::class, 'file_id');
    }

    public function appliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'score' => 'integer',
            'strengths_json' => 'array',
            'gaps_json' => 'array',
            'screened_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }
}
