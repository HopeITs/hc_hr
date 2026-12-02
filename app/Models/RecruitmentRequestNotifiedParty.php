<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person told about a submitted version without being asked to decide it.
 *
 * A record that the notice went out, written once: nothing here grants or
 * withholds anything. Access follows the person's position, read live.
 */
class RecruitmentRequestNotifiedParty extends Model
{
    public const ACCOUNTANT = 'accountant';

    public const HR_SYRIA = 'hr_syria';

    public $timestamps = false;

    protected $guarded = ['id'];

    public function request(): BelongsTo
    {
        return $this->belongsTo(RecruitmentRequest::class, 'request_id');
    }

    public function requestVersion(): BelongsTo
    {
        return $this->belongsTo(RecruitmentRequestVersion::class, 'request_version_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'notified_at' => 'datetime',
        ];
    }
}
