<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecruitmentEvaluationIndicator extends Model
{
    public const SCOPES = ['general', 'leadership', 'programme', 'department', 'position_title'];

    protected $fillable = ['key', 'scope', 'program_id', 'label_en', 'label_ar', 'sort_order', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function label(): string
    {
        return app()->getLocale() === 'ar' ? $this->label_ar : $this->label_en;
    }
}
