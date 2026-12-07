<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecruitmentApplicationFlag extends Model
{
    public const TYPE_GREEN = 'green';

    public const TYPE_RED = 'red';

    protected $guarded = ['id'];

    protected $hidden = ['indicator_snapshot'];

    public function application(): BelongsTo
    {
        return $this->belongsTo(RecruitmentApplication::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return array<int, string> */
    public static function types(): array
    {
        return [self::TYPE_GREEN, self::TYPE_RED];
    }

    /** @return array<string, array<string, string>> */
    public static function reasons(): array
    {
        return [
            'technical' => ['strong' => 'strong', 'below_requirement' => 'below_requirement'],
            'ethics' => ['integrity' => 'integrity', 'concern' => 'concern'],
            'communication' => ['strong' => 'strong', 'weak' => 'weak'],
            'reliability' => ['dependable' => 'dependable', 'concern' => 'concern'],
            'experience' => ['relevant' => 'relevant', 'insufficient' => 'insufficient'],
            'eligibility' => ['verified' => 'verified', 'issue' => 'issue'],
        ];
    }

    public function typeLabel(): string
    {
        return __('recruitment-applicant.flags.types.'.$this->type);
    }

    public function categoryLabel(): string
    {
        return __('recruitment-applicant.flags.categories.'.$this->category);
    }

    public function reasonLabel(): string
    {
        $snapshot = $this->indicator_snapshot;
        $locale = app()->getLocale() === 'ar' ? 'ar' : 'en';
        $fallbackLocale = $locale === 'ar' ? 'en' : 'ar';

        foreach ([$locale, $fallbackLocale] as $language) {
            $label = $snapshot['label_'.$language] ?? null;
            if (is_string($label) && trim($label) !== '') {
                return $label;
            }
        }

        return __('recruitment-applicant.flags.reasons.'.$this->reason);
    }

    protected function casts(): array
    {
        return ['indicator_snapshot' => 'array'];
    }
}
