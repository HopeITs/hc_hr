<?php

namespace App\Models;

use App\Services\RecruitmentApplicationStatusService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecruitmentApplicationDecision extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    public function application(): BelongsTo
    {
        return $this->belongsTo(RecruitmentApplication::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    public function reasonForDisplay(): ?string
    {
        if ($this->reason_code !== RecruitmentApplicationStatusService::REASON_AUTOMATIC_SELECTION || $this->reason_text === null) {
            return $this->reason_text;
        }

        [$english, $arabic] = array_pad(explode("\n", $this->reason_text, 2), 2, null);

        return app()->isLocale('ar') && $arabic !== null ? $arabic : $english;
    }

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'replacement_handled_at' => 'datetime'];
    }
}
