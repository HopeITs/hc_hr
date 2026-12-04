<?php

namespace App\Models;

use App\Services\RecruitmentScopeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class RecruitmentApplication extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['submission_key_hash'];

    private static bool $applyingDecision = false;

    public function referenceNumber(): string
    {
        return 'APP-'.strtoupper(base_convert((string) $this->getKey(), 10, 36));
    }

    /**
     * @internal RecruitmentApplicationStatusService only, inside its
     *           transaction and after it has validated the transition.
     */
    public static function applyDecision(self $application, string $status): void
    {
        self::$applyingDecision = true;

        try {
            $application->forceFill(['status' => $status])->save();
        } finally {
            self::$applyingDecision = false;
        }
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(RecruitmentApplicant::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(HiringCampaign::class);
    }

    public function vacancy(): BelongsTo
    {
        return $this->belongsTo(Vacancy::class);
    }

    public function formVersion(): BelongsTo
    {
        return $this->belongsTo(ApplicationFormVersion::class, 'form_version_id');
    }

    public function publicLink(): BelongsTo
    {
        return $this->belongsTo(PublicRecruitmentLink::class, 'public_link_id');
    }

    public function campaignInvite(): BelongsTo
    {
        return $this->belongsTo(RecruitmentCampaignInvite::class, 'campaign_invite_id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(RecruitmentApplicationAnswer::class, 'application_id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(RecruitmentApplicantFile::class, 'application_id');
    }

    public function cvFiles(): HasMany
    {
        return $this->files()->where('file_type', RecruitmentApplicantFile::TYPE_CV);
    }

    public function tagAssignments(): HasMany
    {
        return $this->hasMany(RecruitmentApplicationTag::class, 'application_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(
            RecruitmentTag::class,
            'recruitment_application_tags',
            'application_id',
            'tag_id',
        )->using(RecruitmentApplicationTag::class)
            ->withPivot(['id', 'created_by_user_id'])
            ->withTimestamps();
    }

    public function flags(): HasMany
    {
        return $this->hasMany(RecruitmentApplicationFlag::class, 'application_id');
    }

    public function indicatorSnapshot(): HasOne
    {
        return $this->hasOne(RecruitmentApplicationIndicatorSnapshot::class, 'application_id');
    }

    /** The AI's score and suggested decision; a suggestion only. */
    public function aiScreening(): HasOne
    {
        return $this->hasOne(RecruitmentAiScreening::class, 'application_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(RecruitmentApplicantNote::class, 'application_id');
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(RecruitmentApplicationDecision::class, 'application_id');
    }

    public function rejectionNotice(): HasOne
    {
        return $this->hasOne(RecruitmentRejectionNotice::class, 'application_id');
    }

    public function endorsements(): HasMany
    {
        return $this->hasMany(RecruitmentApplicationEndorsement::class, 'application_id');
    }

    public function reviewParticipants(): HasMany
    {
        return $this->hasMany(RecruitmentApplicationParticipant::class, 'application_id');
    }

    public function currentReviewParticipants(): HasMany
    {
        return $this->reviewParticipants()->current();
    }

    public function profileReviews(): HasMany
    {
        return $this->hasMany(RecruitmentApplicationReview::class, 'application_id');
    }

    public function interviews(): HasMany
    {
        return $this->hasMany(RecruitmentInterview::class, 'application_id');
    }

    public function jobOffer(): HasOne
    {
        return $this->hasOne(RecruitmentJobOffer::class, 'application_id');
    }

    /** M5: who added this candidate by hand; null for every application made by the candidate. */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by_user_id');
    }

    /** M5: added by HR to a campaign with no application stage. */
    public function wasAddedByHr(): bool
    {
        return $this->added_by_user_id !== null;
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return app(RecruitmentScopeResolver::class)->scopeApplications($query, $user);
    }

    /** Applicant-profile access: normal recruitment scope or a named assignment. */
    public function scopeProfileVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $visible) use ($user): void {
            $visible->where(fn (Builder $scoped): Builder => app(RecruitmentScopeResolver::class)->scopeApplications($scoped, $user))
                ->orWhereHas('applicant.currentReviewParticipants', fn (Builder $participants): Builder => $participants
                    ->where('user_id', $user->getKey()));
        });
    }

    /**
     * Status is written in exactly one place. Any other save that changes it —
     * a mass assignment from request data, a stray forceFill — is refused
     * here, so a decision can never happen without its history row.
     */
    protected static function booted(): void
    {
        static::updating(function (self $application): void {
            if ($application->isDirty('status') && ! self::$applyingDecision) {
                throw new LogicException('An application status changes only through RecruitmentApplicationStatusService.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'consent_payload_json' => 'array',
            'privacy_accepted_at' => 'datetime',
            'submitted_at' => 'datetime',
            'match_score' => 'integer',
            'match_scored_at' => 'datetime',
        ];
    }
}
