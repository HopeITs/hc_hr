<?php

namespace App\Enums;

/**
 * Why an employee takes a leave they choose the dates of (annual, unpaid).
 *
 * The other leave types are their own reason (sick, marriage, death,
 * maternity…), so they keep a free-text note instead. The list is fixed so
 * the reasons can be counted; "other" and a leave starting soon also need
 * the reason written out (LeaveRequestForm::reasonDetailsRequired()).
 */
enum LeaveReason: string
{
    case Travel = 'travel';
    case Family = 'family';
    case HomeRepairs = 'home_repairs';
    case Rest = 'rest';
    case OvertimeCompensation = 'overtime_compensation';
    case MedicalAppointment = 'medical_appointment';
    case OfficialErrand = 'official_errand';
    case StudyExam = 'study_exam';
    case SocialOccasion = 'social_occasion';
    case Other = 'other';

    /** Leave types whose reason is picked from this list. */
    public const PRESET_LEAVE_TYPES = [LeaveTypeCases::Annual, LeaveTypeCases::Unpaid];

    public static function appliesTo(int|string|null $leaveTypeId): bool
    {
        return $leaveTypeId !== null && in_array((int) $leaveTypeId, self::PRESET_LEAVE_TYPES, true);
    }

    public function label(): string
    {
        return __('leaves.reasons.'.$this->value);
    }

    /** @return array<string, string> value => label, in display order */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
