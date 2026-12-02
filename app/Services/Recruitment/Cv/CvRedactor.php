<?php

namespace App\Services\Recruitment\Cv;

use App\Models\RecruitmentApplicant;

/**
 * Takes the person out of a CV's text before it leaves the server.
 *
 * What goes to the AI service is education, experience and skills only:
 * the applicant's name, phone, email, links, address, date of birth and
 * identity numbers are removed first. It errs on the side of removing too
 * much — a lost line costs a little accuracy, a leaked one cannot be taken
 * back.
 */
class CvRedactor
{
    public const MASK = '[removed]';

    /** A line that starts with one of these labels is personal and goes whole. */
    private const PERSONAL_LABELS = [
        'name', 'full name', 'address', 'location', 'residence', 'date of birth', 'birth date', 'birthdate', 'dob',
        'born', 'place of birth', 'nationality', 'national id', 'national number', 'id number', 'passport',
        'marital status', 'gender', 'sex', 'religion', 'phone', 'mobile', 'tel', 'telephone', 'whatsapp', 'email',
        'e-mail', 'linkedin', 'facebook', 'instagram', 'telegram', 'website', 'military service',
        'الاسم', 'الإسم', 'الاسم الكامل', 'الاسم الثلاثي', 'اسم الأب', 'اسم الأم', 'العنوان', 'عنوان السكن',
        'مكان الإقامة', 'مكان الاقامة', 'السكن', 'تاريخ الميلاد', 'تاريخ الولادة', 'المواليد', 'مواليد',
        'مكان الولادة', 'مكان الميلاد', 'الجنسية', 'الرقم الوطني', 'رقم الهوية', 'رقم الهوية الوطنية', 'رقم جواز السفر',
        'جواز السفر', 'الحالة الاجتماعية', 'الوضع العائلي', 'الجنس', 'الديانة', 'الهاتف', 'رقم الهاتف', 'الجوال',
        'رقم الجوال', 'الموبايل', 'رقم الموبايل', 'واتساب', 'واتس اب', 'البريد الإلكتروني', 'البريد الالكتروني',
        'الإيميل', 'الايميل', 'خدمة العلم', 'الخدمة العسكرية',
    ];

    public function redact(string $text, ?RecruitmentApplicant $applicant = null, ?int $maxChars = null): string
    {
        // Arabic-Indic digits would slip past every number pattern below.
        $text = strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (! $this->isPersonalLine($line)) {
                $lines[] = $line;
            }
        }
        $text = implode("\n", $lines);

        $text = preg_replace('/[\p{L}\p{N}._%+\-]+\s?@\s?[\p{L}\p{N}.\-]+\.\p{L}{2,}/u', self::MASK, $text) ?? $text;
        $text = preg_replace('~(?:https?://|www\.)\S+~iu', self::MASK, $text) ?? $text;
        $text = preg_replace('~\b(?:linkedin|facebook|fb|instagram|t|github|twitter|x)\.(?:com|me)/\S*~iu', self::MASK, $text) ?? $text;
        // Phones and identity numbers: seven digits or more, however they are spaced.
        // A year range ("2019 - 2024") stays: it is how experience is read.
        $text = preg_replace_callback(
            '/(?<![\p{L}\p{N}])\+?\(?\d[\d \t().\-]{5,}\d(?![\p{L}\p{N}])/u',
            fn (array $m): string => $this->isYears($m[0]) || strlen(preg_replace('/\D/', '', $m[0])) < 7 ? $m[0] : self::MASK,
            $text,
        ) ?? $text;
        // A full date is a birth date more often than not; years alone carry the experience.
        $text = preg_replace('~\b\d{1,2}\s?[/.\-]\s?\d{1,2}\s?[/.\-]\s?(\d{4})\b~u', '$1', $text) ?? $text;
        $text = preg_replace('~\b(\d{4})\s?[/.\-]\s?\d{1,2}\s?[/.\-]\s?\d{1,2}\b~u', '$1', $text) ?? $text;

        foreach ($this->knownValues($applicant) as $value) {
            // Whole words only: "Ali" must not eat "quality".
            $text = preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($value, '/').'(?![\p{L}\p{N}])/iu', self::MASK, $text) ?? $text;
        }

        $text = trim(preg_replace('/\n{3,}/', "\n\n", $text) ?? $text);

        return $maxChars !== null ? mb_substr($text, 0, max(0, $maxChars)) : $text;
    }

    private function isPersonalLine(string $line): bool
    {
        $start = mb_strtolower(ltrim($line, " \t-•*·|:"));

        foreach (self::PERSONAL_LABELS as $label) {
            if (! str_starts_with($start, $label)) {
                continue;
            }

            // "Name:" yes, "Namely ..." no: the label must end there.
            $next = mb_substr($start, mb_strlen($label), 1);
            if ($next === '' || preg_match('/[\s:：\-–—\/|.]/u', $next) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Nothing but years ("2015-2018 2019-2022"). */
    private function isYears(string $value): bool
    {
        $groups = preg_split('/\D+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return $groups !== [] && array_filter($groups, fn (string $g): bool => preg_match('/^(19|20)\d{2}$/', $g) !== 1) === [];
    }

    /**
     * What the system already knows about the applicant: the name they typed
     * (whole, and each part of it), their email and their phone.
     *
     * @return list<string>
     */
    private function knownValues(?RecruitmentApplicant $applicant): array
    {
        if ($applicant === null) {
            return [];
        }

        $name = trim((string) $applicant->full_name);
        $values = [$name, (string) $applicant->email_normalized, (string) $applicant->phone_normalized];

        foreach (preg_split('/\s+/u', $name) ?: [] as $part) {
            // Short particles ("al", "بن") would eat ordinary words.
            if (mb_strlen($part) >= 3) {
                $values[] = $part;
            }
        }

        $values = array_values(array_unique(array_filter($values, fn (string $v): bool => mb_strlen($v) >= 3)));
        // Longest first, so the whole name goes before its parts.
        usort($values, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $values;
    }
}
