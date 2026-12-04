<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One interest or hobby colleagues can share on "About me". A suggested one
 * carries both languages; a custom one carries the language it was typed in.
 * The `key_*` columns hold the normalized spelling used to match, so
 * "القراءة" / "قراءة" / "Reading" are the same interest.
 */
class Interest extends Model
{
    protected $fillable = ['label_en', 'label_ar', 'key_en', 'key_ar', 'is_suggested'];

    protected $casts = ['is_suggested' => 'boolean'];

    /** @return BelongsToMany<Employee, $this> */
    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'employee_interest')->withTimestamps();
    }

    /** The label in the current locale, or the other one when only that exists. */
    public function getLabelAttribute(): string
    {
        $primary = app()->getLocale() === 'ar' ? $this->label_ar : $this->label_en;

        return $primary ?: (string) ($this->label_en ?: $this->label_ar);
    }

    public function labelFor(string $locale): string
    {
        $primary = $locale === 'ar' ? $this->label_ar : $this->label_en;

        return $primary ?: (string) ($this->label_en ?: $this->label_ar);
    }

    public static function hasArabic(string $text): bool
    {
        return (bool) preg_match('/\p{Arabic}/u', $text);
    }

    /**
     * The spelling interests are matched on: lower case, no Arabic marks,
     * one form of alef / yaa / taa marbuta, and no leading "ال".
     */
    public static function normalize(string $label): string
    {
        $text = mb_strtolower(trim($label));
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text) ?? $text;
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه']);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;
        $text = trim($text);

        return preg_replace('/^ال(?=\p{Arabic}{3})/u', '', $text) ?? $text;
    }
}
