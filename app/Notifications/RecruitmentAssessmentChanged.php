<?php

namespace App\Notifications;

use App\Models\RecruitmentApplication;
use App\Models\RecruitmentApplicationParticipant;
use App\Models\User;
use App\Services\RecruitmentInterviewSchedulingService;
use Illuminate\Notifications\Notification;

class RecruitmentAssessmentChanged extends Notification
{
    public function __construct(
        private readonly string $actor,
        private readonly string $change,
        private readonly string $before,
        private readonly string $after,
        private readonly string $url,
        private readonly ?string $source = null,
        private readonly array $indicatorLabels = [],
    ) {}

    public static function sendToReviewers(User $actor, RecruitmentApplication $application, string $change, string $before, ?string $source = null, array $indicatorLabels = []): void
    {
        $application->refresh();
        $interviews = $application->interviews()->with('currentParticipants')->get();
        $reviewerIds = $application->profileReviews()->pluck('reviewer_user_id')
            ->merge($application->endorsements()->pluck('user_id'))
            ->merge($application->applicant->currentReviewParticipants()->where('role', RecruitmentApplicationParticipant::ROLE_REVIEWER)->pluck('user_id'))
            ->merge($interviews->flatMap(fn ($interview) => $interview->currentParticipants->pluck('user_id')));

        foreach (User::query()->whereIn('id', $reviewerIds->unique())->whereKeyNot($actor->getKey())->get() as $recipient) {
            if (! RecruitmentInterviewSchedulingService::isActiveUser($recipient)) {
                continue;
            }

            $mayViewApplication = $recipient->can('view', $application);
            $interview = $mayViewApplication ? null : $interviews->first(fn ($item) => $item->isParticipant($recipient) && $recipient->can('view', $item));
            if (! $mayViewApplication && $interview === null) {
                continue;
            }

            $url = $mayViewApplication
                ? route('recruitment.applicants.show', ['applicantId' => $application->applicant_id]).'#application-'.$application->id
                : route('recruitment.interviews.show', ['interviewId' => $interview->id]);

            $recipient->notify(new self($actor->profile?->name ?? $actor->name, $change, $before, $application->status, $url,
                $mayViewApplication ? $source : null, $mayViewApplication ? $indicatorLabels : []));
        }
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $body = [];
        foreach (['en', 'ar'] as $locale) {
            $body[$locale] = trans('recruitment-automatic-selection.assessment_'.$this->change, [
                'actor' => $this->actor,
                'before' => trans('recruitment-applicant.statuses.'.$this->before, [], $locale),
                'after' => trans('recruitment-applicant.statuses.'.$this->after, [], $locale),
            ], $locale);
            if (isset($this->indicatorLabels['label_'.$locale])) {
                $body[$locale] .= ' '.trans('recruitment-automatic-selection.assessment_indicator', [
                    'indicator' => $this->indicatorLabels['label_'.$locale],
                ], $locale);
            }
            if ($this->source !== null) {
                $body[$locale] .= ' '.trans('recruitment-automatic-selection.assessment_source', ['source' => $this->source], $locale);
            }
        }

        return [
            'title' => [
                'en' => trans('recruitment-automatic-selection.assessment_title', [], 'en'),
                'ar' => trans('recruitment-automatic-selection.assessment_title', [], 'ar'),
            ],
            'body' => $body,
            'url' => $this->url,
        ];
    }
}
