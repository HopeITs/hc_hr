<?php

namespace App\Services;

use App\Enums\RecruitmentEvaluationRecommendation as Recommendation;
use App\Enums\RecruitmentInterviewStatus as Status;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentEvaluationIndicator;
use App\Models\RecruitmentInterview;
use App\Models\RecruitmentInterviewEvaluation as Evaluation;
use App\Models\RecruitmentInterviewEvaluationNote as EvaluationNote;
use App\Models\RecruitmentInterviewEvaluationRevision as Revision;
use App\Models\User;
use App\Notifications\RecruitmentAssessmentChanged;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Phase 2 Task 8: every write to an interview evaluation goes through here.
 *
 * - submit(): a participant writes or edits their own evaluation.
 * - addNote(): HR records a separate opinion without changing the review.
 * - close(): HR closes evaluation of a completed interview.
 *
 * Every method authorizes the actor itself (components check too), then
 * locks the interview row — the same serialization point Task 7 uses — and
 * then the evaluation. Two reviewers writing at once each write their own
 * row, one after the other; the unique (interview, reviewer) key makes a
 * second row for the same reviewer impossible. A save made against an older
 * version than the one stored in another tab is refused instead of silently
 * overwriting it.
 *
 * Every participant edit bumps the version and appends a full revision (who,
 * when, and the content after the change), so no edit loses the history. HR
 * notes are append-only separate records. Activity entries never repeat the
 * protected evaluation or note text.
 *
 * A recommendation is one reviewer's advice. Nothing here reads or changes
 * the application's status: the hiring decision stays in
 * RecruitmentApplicationStatusService, made by a person, on its own screen.
 */
class RecruitmentInterviewEvaluationService
{
    public const AUDIT_LOG = 'recruitment-interview-evaluation';

    public function __construct(
        private readonly ActivityLogger $activity,
        private readonly RecruitmentEvaluationIndicators $indicators,
    ) {}

    /**
     * Why this interview cannot be evaluated right now, or null if it can:
     * cancelled, no_show, not_held, closed. Evaluation opens when HR records
     * the interview as held — not at its start time — so nobody evaluates an
     * interview that may not have taken place.
     */
    public function closedReason(RecruitmentInterview $interview): ?string
    {
        return match (true) {
            $interview->status === Status::Cancelled => 'cancelled',
            $interview->status === Status::NoShow => 'no_show',
            $interview->status !== Status::Completed => 'not_held',
            $interview->evaluationsClosed() => 'closed',
            default => null,
        };
    }

    /**
     * A participant's own evaluation: created on the first save, edited on
     * the next ones. $expectedVersion is the version the form was opened on
     * (null for a new evaluation).
     *
     * @param  array{notes?: mixed, indicatorAnswers?: mixed}  $input
     */
    public function submit(User $reviewer, RecruitmentInterview $interview, array $input, ?int $expectedVersion): Evaluation
    {
        Gate::forUser($reviewer)->authorize('evaluate', $interview);

        try {
            return DB::transaction(function () use ($reviewer, $interview, $input, $expectedVersion): Evaluation {
                $locked = $this->lockInterview($interview);

                // Re-asked under the lock: the reviewer may have been taken
                // off the interview, or it cancelled, since the form opened.
                Gate::forUser($reviewer)->authorize('evaluate', $locked);
                $this->assertOpen($locked);

                $evaluation = Evaluation::query()
                    ->where('interview_id', $locked->getKey())
                    ->where('reviewer_user_id', $reviewer->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($evaluation !== null && $evaluation->indicator_answers === null) {
                    throw ValidationException::withMessages(['evaluation' => __('recruitment-evaluation-indicators.legacy')]);
                }

                $content = $this->validateContent($input, $locked, $evaluation);

                if ($evaluation === null) {
                    if ($expectedVersion !== null) {
                        throw $this->stale();
                    }

                    $evaluation = Evaluation::query()->forceCreate([
                        'interview_id' => $locked->getKey(),
                        'reviewer_user_id' => $reviewer->getKey(),
                        ...$content,
                        'version' => 1,
                        'submitted_at' => now(),
                        'updated_by_user_id' => $reviewer->getKey(),
                    ]);

                    $this->record($reviewer, $locked, $evaluation, Evaluation::ACTION_CREATED, array_keys($content), null);

                    DB::afterCommit(fn () => app(RecruitmentAutomaticSelectionService::class)->check($locked, $reviewer));

                    return $evaluation;
                }

                if ($evaluation->isWithdrawn()) {
                    throw ValidationException::withMessages(['evaluation' => __('recruitment-applicant.evaluations.errors.withdrawn')]);
                }

                $this->assertVersion($evaluation, $expectedVersion);

                $version = $evaluation->version;
                $previousIndicators = $evaluation->indicator_answers;
                $evaluation = $this->change($reviewer, $locked, $evaluation, $content, Evaluation::ACTION_UPDATED, null);
                $revised = $evaluation->version !== $version;
                $indicatorsChanged = $previousIndicators !== $evaluation->indicator_answers;
                $before = $locked->application?->status;

                DB::afterCommit(function () use ($locked, $reviewer, $revised, $indicatorsChanged, $before): void {
                    app(RecruitmentAutomaticSelectionService::class)->check($locked, $reviewer, $revised);
                    if ($indicatorsChanged && $before !== null) {
                        RecruitmentAssessmentChanged::sendToReviewers($reviewer, $locked->application, 'indicators_revised', $before);
                    }
                });

                return $evaluation;
            });
        } catch (UniqueConstraintViolationException) {
            // Two first saves raced past the lookup: the other one won.
            throw $this->stale();
        }
    }

    /** HR adds an internal opinion without changing the participant's evaluation. */
    public function addNote(User $actor, Evaluation $evaluation, ?string $body): EvaluationNote
    {
        Gate::forUser($actor)->authorize('addNote', $evaluation);

        $body = trim((string) $body);
        $max = (int) config('recruitment.evaluations.max_text_length', 5000);

        if ($body === '') {
            throw ValidationException::withMessages([
                'opinionNote' => __('recruitment-applicant.evaluations.errors.note_required'),
            ]);
        }

        if (mb_strlen($body) > $max) {
            throw ValidationException::withMessages([
                'opinionNote' => __('recruitment-applicant.evaluations.errors.too_long', ['max' => $max]),
            ]);
        }

        $note = EvaluationNote::query()->forceCreate([
            'evaluation_id' => $evaluation->getKey(),
            'author_user_id' => $actor->getKey(),
            'body' => $body,
        ]);

        $this->activity->log(
            'recruitment_interview_evaluation.note_added',
            subject: $evaluation,
            causer: $actor,
            properties: [
                'interview_id' => $evaluation->interview_id,
                'application_id' => $evaluation->interview()->value('application_id'),
                'reviewer_user_id' => (int) $evaluation->reviewer_user_id,
                'note_id' => $note->getKey(),
                'role' => $actor->myRole(),
            ],
            logName: self::AUDIT_LOG,
        );

        return $note;
    }

    /** HR closes evaluation of a completed interview; reviewers can no longer edit. */
    public function close(User $actor, RecruitmentInterview $interview, string $expectedStatus): RecruitmentInterview
    {
        Gate::forUser($actor)->authorize('closeEvaluations', $interview);

        return DB::transaction(function () use ($actor, $interview, $expectedStatus): RecruitmentInterview {
            $locked = $this->lockInterview($interview);

            if ($locked->status !== $expectedStatus) {
                throw $this->stale();
            }

            if ($locked->status !== Status::Completed) {
                throw ValidationException::withMessages(['evaluation' => __('recruitment-applicant.evaluations.errors.close_before_completion')]);
            }

            if ($locked->evaluations_closed_at !== null) {
                throw ValidationException::withMessages(['evaluation' => __('recruitment-applicant.evaluations.errors.already_closed')]);
            }

            $baseline = $locked->application?->vacancy?->automatic_selection_tie['candidates'][$locked->application_id] ?? null;
            if ($baseline !== null && $locked->id > $baseline) {
                $panel = $locked->currentParticipants()
                    ->whereIn('role', (array) config('recruitment.evaluations.reviewer_roles', []))
                    ->pluck('user_id');
                if ($panel->diff($locked->evaluations()->active()->pluck('reviewer_user_id'))->isNotEmpty()) {
                    throw ValidationException::withMessages(['evaluation' => __('recruitment-automatic-selection.panel_pending')]);
                }
            }

            $locked->forceFill(['evaluations_closed_at' => now(), 'evaluations_closed_by_user_id' => $actor->getKey()])->save();

            $this->activity->log(
                'recruitment_interview.evaluations_closed',
                subject: $locked,
                causer: $actor,
                properties: [
                    'application_id' => $locked->application_id,
                    'evaluations' => $locked->evaluations()->active()->count(),
                    'role' => $actor->myRole(),
                ],
                logName: self::AUDIT_LOG,
            );

            return $locked;
        });
    }

    /**
     * The aggregate HR reads: how many reviewers said what. Withdrawn
     * evaluations are left out. Advisory only — not a decision, not a score.
     *
     * @return array{total: int, counts: array<string, int>}
     */
    public function summary(RecruitmentInterview $interview): array
    {
        $counts = $interview->evaluations()->active()
            ->selectRaw('recommendation, count(*) as aggregate')
            ->groupBy('recommendation')
            ->pluck('aggregate', 'recommendation');

        $ordered = [];
        foreach (Recommendation::values() as $value) {
            $ordered[$value] = (int) ($counts[$value] ?? 0);
        }

        return ['total' => array_sum($ordered) + (int) ($counts[''] ?? 0), 'counts' => $ordered];
    }

    /** @return array{green_count: int, red_count: int, red_in_general: bool} */
    public function indicatorTotals(RecruitmentApplication $application): array
    {
        $summary = $this->indicatorSummary($application);

        return [
            'green_count' => array_sum(array_column($summary, 'green')),
            'red_count' => array_sum(array_column($summary, 'red')),
            'red_in_general' => collect($summary)->contains('red_in_general', true),
        ];
    }

    /** @return array<string, array{label_en: string, label_ar: string, green: int, red: int, red_in_general: bool, notes: list<string>}> */
    public function indicatorSummary(RecruitmentApplication $application, ?User $viewer = null, ?string $category = null): array
    {
        $interviews = $application->interviews();

        if ($viewer !== null) {
            $interviews->visibleTo($viewer);
        }

        $interviewIds = $interviews->get()->filter(
            fn (RecruitmentInterview $interview): bool => $viewer === null || Gate::forUser($viewer)->allows('viewEvaluations', $interview),
        )->modelKeys();

        $rows = [];
        $evaluations = Evaluation::query()->active()->whereIn('interview_id', $interviewIds)
            ->whereNotNull('indicator_answers')->oldest('id')->get(['indicator_answers']);

        foreach ($evaluations as $evaluation) {
            foreach ($evaluation->indicator_answers as $key => $answer) {
                if ($this->matchesIndicatorCategory($category, $answer['mark'], $answer['scope'])) {
                    $this->tallyIndicator($rows, $key, $answer, $answer['mark'], $answer['note']);
                }
            }
        }

        if ($viewer === null || Gate::forUser($viewer)->allows('view', $application)) {
            foreach ($application->flags()->whereNotNull('indicator_snapshot')->oldest('id')->get() as $flag) {
                $snapshot = $flag->indicator_snapshot;
                if ($this->matchesIndicatorCategory($category, $flag->type, $snapshot['scope'])) {
                    $this->tallyIndicator($rows, $snapshot['key'], $snapshot, $flag->type, $flag->note);
                }
            }
        }

        return $rows;
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, RecruitmentEvaluationIndicator> */
    public function applicableIndicators(RecruitmentInterview $interview): \Illuminate\Database\Eloquent\Collection
    {
        $interview->loadMissing('application');
        $application = $interview->application;

        return $application === null ? new \Illuminate\Database\Eloquent\Collection : $this->indicators->forApplication($application);
    }

    private function matchesIndicatorCategory(?string $category, string $mark, string $scope): bool
    {
        return match ($category) {
            null => true,
            'general_red' => $mark === 'red' && $scope === 'general',
            default => $category === $mark,
        };
    }

    private function tallyIndicator(array &$rows, string $key, array $snapshot, string $mark, ?string $note): void
    {
        $rows[$key] ??= [
            'label_en' => $snapshot['label_en'],
            'label_ar' => $snapshot['label_ar'],
            'green' => 0,
            'red' => 0,
            'red_in_general' => false,
            'notes' => [],
        ];

        if (in_array($mark, ['green', 'red'], true)) {
            $rows[$key][$mark]++;
        }

        if ($mark === 'red' && $snapshot['scope'] === 'general') {
            $rows[$key]['red_in_general'] = true;
        }

        if ($note !== null && $note !== '') {
            $rows[$key]['notes'][] = $note;
        }
    }

    /** @param array<string, mixed> $input */
    private function validateContent(array $input, RecruitmentInterview $interview, ?Evaluation $evaluation): array
    {
        $max = (int) config('recruitment.evaluations.max_text_length', 5000);
        $errors = [];
        $notes = is_string($input['notes'] ?? null) ? trim($input['notes']) : '';
        $submitted = $input['indicatorAnswers'] ?? null;

        if (mb_strlen($notes) > $max) {
            $errors['notes'] = __('recruitment-applicant.evaluations.errors.too_long', ['max' => $max]);
        }

        if (! is_array($submitted)) {
            throw ValidationException::withMessages(['indicatorAnswers' => __('recruitment-evaluation-indicators.invalid')]);
        }

        $catalogue = $this->applicableIndicators($interview)->keyBy('key');
        $previous = $evaluation?->indicator_answers ?? [];
        $answers = $previous;

        foreach ($submitted as $key => $answer) {
            $indicator = $catalogue->get($key);
            $field = 'indicatorAnswers.'.$key;
            $mark = $answer['mark'] ?? 'not_observed';
            $note = $answer['note'] ?? '';

            if ($indicator === null || ! is_array($answer) || ! in_array($mark, ['green', 'red', 'not_observed'], true) || ! is_string($note)) {
                $errors[$field.'.mark'] = __('recruitment-evaluation-indicators.invalid');

                continue;
            }

            $note = trim($note);

            if ($mark === 'red' && $note === '') {
                $errors[$field.'.note'] = __('recruitment-evaluation-indicators.red_note_required');
            } elseif (mb_strlen($note) > $max) {
                $errors[$field.'.note'] = __('recruitment-applicant.evaluations.errors.too_long', ['max' => $max]);
            }

            $answers[$key] = [
                'label_en' => $previous[$key]['label_en'] ?? $indicator->label_en,
                'label_ar' => $previous[$key]['label_ar'] ?? $indicator->label_ar,
                'scope' => $previous[$key]['scope'] ?? $indicator->scope,
                'mark' => $mark,
                'note' => $note,
            ];
        }

        foreach ($catalogue as $key => $indicator) {
            $answers[$key] ??= [
                'label_en' => $indicator->label_en,
                'label_ar' => $indicator->label_ar,
                'scope' => $indicator->scope,
                'mark' => 'not_observed',
                'note' => '',
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['notes' => $notes !== '' ? $notes : null, 'recommendation' => '', 'indicator_answers' => $answers];
    }

    /** Applies $content, bumps the version and records the revision. */
    private function change(User $actor, RecruitmentInterview $interview, Evaluation $locked, array $content, string $action, ?string $reason): Evaluation
    {
        $changed = $this->changedFields($locked, $content);

        // Saving the same thing again is not a change and leaves no revision.
        if ($changed === []) {
            return $locked;
        }

        $locked->forceFill([
            ...$content,
            'version' => $locked->version + 1,
            'updated_by_user_id' => $actor->getKey(),
        ])->save();

        $this->record($actor, $interview, $locked, $action, $changed, $reason);

        return $locked;
    }

    /** @return array<int, string> */
    private function changedFields(Evaluation $evaluation, array $content): array
    {
        return array_values(array_filter(
            array_keys($content),
            fn (string $field): bool => $evaluation->getAttribute($field) !== $content[$field],
        ));
    }

    /** The revision row (content after the change) and the activity entry (no content). */
    private function record(User $actor, RecruitmentInterview $interview, Evaluation $evaluation, string $action, array $changedFields, ?string $reason): void
    {
        Revision::query()->forceCreate([
            'evaluation_id' => $evaluation->getKey(),
            'version' => $evaluation->version,
            'action' => $action,
            'pros' => $evaluation->pros,
            'cons' => $evaluation->cons,
            'notes' => $evaluation->notes,
            'recommendation' => $evaluation->recommendation,
            'indicator_answers' => $evaluation->indicator_answers,
            'reason' => $reason,
            'changed_by_user_id' => $actor->getKey(),
            'changed_at' => now(),
        ]);

        $this->activity->log(
            'recruitment_interview_evaluation.'.$action,
            subject: $evaluation,
            causer: $actor,
            properties: [
                'interview_id' => $interview->getKey(),
                'application_id' => $interview->application_id,
                'reviewer_user_id' => (int) $evaluation->reviewer_user_id,
                'version' => $evaluation->version,
                'changed_fields' => $changedFields,
                'role' => $actor->myRole(),
            ],
            logName: self::AUDIT_LOG,
        );
    }

    private function lockInterview(RecruitmentInterview $interview): RecruitmentInterview
    {
        return RecruitmentInterview::query()->whereKey($interview->getKey())->lockForUpdate()->firstOrFail();
    }

    private function assertOpen(RecruitmentInterview $locked): void
    {
        if (($reason = $this->closedReason($locked)) !== null) {
            throw ValidationException::withMessages(['evaluation' => __('recruitment-applicant.evaluations.errors.'.$reason)]);
        }
    }

    private function assertVersion(Evaluation $locked, ?int $expectedVersion): void
    {
        if ($expectedVersion !== $locked->version) {
            throw $this->stale();
        }
    }

    private function stale(): ValidationException
    {
        return ValidationException::withMessages(['evaluation' => __('recruitment-applicant.evaluations.errors.stale')]);
    }
}
