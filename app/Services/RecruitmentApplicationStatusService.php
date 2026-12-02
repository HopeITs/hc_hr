<?php

namespace App\Services;

use App\Enums\RecruitmentApplicationStatus as Status;
use App\Models\RecruitmentAiScreening;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentApplicationDecision;
use App\Models\RecruitmentRejectionNotice;
use App\Models\User;
use App\Notifications\RecruitmentCandidateStageChanged;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The decision action service: every application status change goes through
 * here, each one recorded as a decision with its actor, date, reason and
 * from/to status. RecruitmentApplication refuses any other status write.
 *
 * Screening (review, shortlist, reject) and the accept decision are manual
 * moves made from the UI. Interview, offer and hiring statuses belong to the
 * steps that produce them, so those states offer only the moves listed here.
 *
 * Authorization is asked here as well as in the component: the component's
 * check guards the screen, this one guards the decision, whoever calls it.
 *
 * A closed or expired campaign does not block screening: reviewing what came
 * in is exactly what happens after the window shuts.
 */
class RecruitmentApplicationStatusService
{
    public const AUDIT_LOG = 'recruitment-application-status';

    public const REASON_CODE = 'manual_review';

    public const REASON_OTHER = 'other';

    public const MIN_REASON = 10;

    /**
     * What a bulk rejection may move. Anyone past screening deserves a
     * decision taken on its own screen, not as one row of a batch.
     * M4: submitted applications are screened by the system only.
     */
    public const BULK_REJECTABLE = [Status::Shortlisted];

    /**
     * An AI suggestion is a first-screening aid: it applies to nothing a person already decided.
     *
     * M4 (hiring meeting decision, 2026-12-01): first screening is the
     * automatic shortlist's alone, at campaign close, so no submitted
     * application is moved by hand, AI suggestion or not. Nothing is left
     * for applyAiSuggestions() to move: every application reads as
     * ineligible and the list no longer offers the action. The AI score and
     * suggestion stay on screen as information.
     */
    public const AI_SUGGESTION_APPLICABLE = [];

    public const AI_FALLBACK_REASON = 'stronger_candidates';

    /*
    |--------------------------------------------------------------------------
    | Task 7 (interview scheduling) — added by Team 2, to review with Rita
    |--------------------------------------------------------------------------
    |
    | INTERVIEW_DRIVEN lists moves that exist in TRANSITIONS but are made only
    | by RecruitmentInterviewSchedulingService, through
    | applyInterviewTransition(), because each one mirrors an interview record: an application is
    | "interview scheduled" exactly when it has an open interview. Offering
    | them as buttons in the decision panel would let the status and the
    | interviews disagree, so targets() and change() leave them out.
    |
    */

    public const REASON_INTERVIEW = 'interview_scheduling';

    /*
    |--------------------------------------------------------------------------
    | Task 9 (job offers) — added by Team 2, to review with Rita
    |--------------------------------------------------------------------------
    |
    | Same rule as INTERVIEW_DRIVEN: each of these moves mirrors the job offer
    | (RecruitmentJobOfferService, through applyOfferTransition()), so the
    | decision panel never offers them. An application is "offer sent" exactly
    | while its offer is with the candidate.
    |
    */

    public const REASON_OFFER = 'job_offer';

    /*
    |--------------------------------------------------------------------------
    | Task 10 (hiring conversion) — added by Team 2, to review with Rita
    |--------------------------------------------------------------------------
    |
    | Same rule again: an application is "hired" exactly when its accepted
    | offer has been converted into an employee and a contract, so only
    | RecruitmentHiringConversionService makes that move, through
    | applyConversionTransition(), and the decision panel never offers it.
    |
    */

    public const REASON_CONVERSION = 'hiring_conversion';

    /*
    |--------------------------------------------------------------------------
    | M4 (automatic shortlist)
    |--------------------------------------------------------------------------
    |
    | When a campaign closes, AutoShortlistService ranks the applications
    | waiting for screening and moves the best ones to Shortlisted and the
    | rest to Archived, through applyShortlistTransition(). The decision has
    | no human actor (decided_by_user_id null) and never queues a rejection
    | notice: archiving is silent.
    |
    | Screening is the system's alone (hiring meeting decision, 2026-12-01):
    | HR neither shortlists nor rejects a submitted application by hand, one
    | at a time or in bulk. HR brings an archived application back to the
    | shortlist by hand, with a written reason, and decides from Shortlisted
    | onwards as before.
    |
    */

    public const REASON_AUTO_SHORTLIST = 'auto_shortlist';

    /** @var array<string, array<int, string>> */
    private const TRANSITIONS = [
        // HR now decides directly from a new submission: shortlist or reject.
        // M4: screening is the automatic shortlist's alone: Shortlisted, or
        // Archived (a silent "not this time"). No manual rejection from here.
        Status::Submitted => [Status::Shortlisted, Status::Archived],
        // Legacy records may still be under review; the same run clears them.
        Status::UnderReview => [Status::Shortlisted, Status::Archived],
        // Task 7: + InterviewScheduled (first interview scheduled).
        // Selection follows a completed interview; scheduling owns the move
        // into the interview state, and only Interviewed may be selected.
        Status::Shortlisted => [Status::Rejected, Status::InterviewScheduled],
        // Task 7: this state had no way out before. Interviewed / Shortlisted
        // are set by the interview service when the last open interview ends
        // or is cancelled; Rejected stays a manual screening decision.
        Status::InterviewScheduled => [Status::Interviewed, Status::Finalist, Status::Rejected, Status::Shortlisted],
        // Task 7: + InterviewScheduled (an additional interview).
        Status::Interviewed => [Status::Finalist, Status::Rejected, Status::InterviewScheduled],
        // Finalist means selected for the final comparison, not selected for
        // hire. It keeps a multi-candidate final list separate from offers.
        Status::Finalist => [Status::Selected, Status::Rejected, Status::InterviewScheduled],
        // Task 9: + OfferSent (the offer went to the candidate). Once selected,
        // the manual decision panel stops; offer actions own the next moves.
        Status::Selected => [Status::OfferSent],
        // Task 9: the offer statuses had no way in or out before. All three
        // moves out of OfferSent follow the offer; from OfferRejected a
        // revised offer can be sent, or HR rejects the candidate by hand.
        Status::OfferSent => [Status::OfferAccepted, Status::OfferRejected, Status::Selected],
        Status::OfferRejected => [Status::OfferSent, Status::Rejected],
        // Task 10: the accepted offer became an employee and a contract.
        Status::OfferAccepted => [Status::Hired],
        // M4: reopened onto the shortlist, not back to Submitted, which only
        // the automatic shortlist decides from now on.
        Status::Rejected => [Status::Shortlisted],
        // M4: HR brings an automatically archived applicant back.
        Status::Archived => [Status::Shortlisted],
    ];

    /** @var array<int, array{0: string, 1: string}> [from, to] */
    private const INTERVIEW_DRIVEN = [
        [Status::Shortlisted, Status::InterviewScheduled],
        [Status::Interviewed, Status::InterviewScheduled],
        [Status::Finalist, Status::InterviewScheduled],
        [Status::InterviewScheduled, Status::Interviewed],
        [Status::InterviewScheduled, Status::Finalist],
        [Status::InterviewScheduled, Status::Shortlisted],
    ];

    /** @var array<int, array{0: string, 1: string}> [from, to] */
    private const OFFER_DRIVEN = [
        [Status::Selected, Status::OfferSent],       // the offer was sent
        [Status::OfferSent, Status::OfferAccepted],  // the candidate accepted
        [Status::OfferSent, Status::OfferRejected],  // the candidate refused
        [Status::OfferSent, Status::Selected],       // the offer expired or was cancelled
        [Status::OfferRejected, Status::OfferSent],  // a revised offer after a refusal
    ];

    /** @var array<int, array{0: string, 1: string}> [from, to] — moves only the automatic shortlist makes */
    private const AUTO_SHORTLIST_DRIVEN = [
        [Status::Submitted, Status::Shortlisted],
        [Status::UnderReview, Status::Shortlisted],
        [Status::Submitted, Status::Archived],
        [Status::UnderReview, Status::Archived],
    ];

    /** @var array<int, array{0: string, 1: string}> [from, to] */
    private const CONVERSION_DRIVEN = [
        [Status::OfferAccepted, Status::Hired],      // employee and contract created
    ];

    public function __construct(
        private readonly ActivityLogger $activity,
        private readonly RecruitmentRejectionNoticeService $notices,
    ) {}

    /** @return array<int, string> the manual moves from here */
    public function targets(RecruitmentApplication $application): array
    {
        return $this->manualTargetsFrom((string) $application->status);
    }

    /**
     * Task 7: the status move that mirrors an interview being scheduled,
     * completed or cancelled. For RecruitmentInterviewSchedulingService only:
     * call it inside that service's transaction, on the application row it
     * already locked, after it has authorized the interview action itself.
     *
     * Recorded like every other move — a decision row with actor, date and
     * from/to, and an activity entry — so the history never has a gap.
     */
    public function applyInterviewTransition(User $actor, RecruitmentApplication $locked, string $to): RecruitmentApplicationDecision
    {
        return $this->applySystemTransition($actor, $locked, $to, self::INTERVIEW_DRIVEN, self::REASON_INTERVIEW);
    }

    /**
     * Task 9: the status move that mirrors the job offer being sent,
     * accepted, refused, expired or cancelled. For RecruitmentJobOfferService
     * only, on the same terms as applyInterviewTransition().
     */
    public function applyOfferTransition(User $actor, RecruitmentApplication $locked, string $to): RecruitmentApplicationDecision
    {
        return $this->applySystemTransition($actor, $locked, $to, self::OFFER_DRIVEN, self::REASON_OFFER);
    }

    /**
     * Task 10: offer accepted → hired, when the hiring conversion creates the
     * employee and the contract. For RecruitmentHiringConversionService only,
     * on the application row it already locked, inside its transaction.
     */
    public function applyConversionTransition(User $actor, RecruitmentApplication $locked, string $to): RecruitmentApplicationDecision
    {
        return $this->applySystemTransition($actor, $locked, $to, self::CONVERSION_DRIVEN, self::REASON_CONVERSION);
    }

    /**
     * M4: a move made by the automatic shortlist, with no human actor. For
     * AutoShortlistService only: inside its transaction, on an application
     * row it already locked. $reason is the language-neutral figures the
     * history shows next to the "automatic shortlist" label (score and rank).
     * No rejection notice is ever prepared here, so archiving sends nothing.
     */
    public function applyShortlistTransition(RecruitmentApplication $locked, string $to, string $reason): RecruitmentApplicationDecision
    {
        $from = (string) $locked->status;

        if (! in_array([$from, $to], self::AUTO_SHORTLIST_DRIVEN, true) || ! in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            throw ValidationException::withMessages(['statusTarget' => __('recruitment-applicant.status_change.not_allowed')]);
        }

        return $this->record(null, $locked, $from, $to, null, $reason, systemReasonCode: self::REASON_AUTO_SHORTLIST);
    }

    /** @return array<int, string> the moves this user may make from here */
    public function targetsFor(User $actor, RecruitmentApplication $application): array
    {
        return array_values(array_filter(
            $this->targets($application),
            fn (string $to): bool => Gate::forUser($actor)->allows($this->ability($to), $application),
        ));
    }

    /** Accepting needs its own grant; every other move is a screening one. */
    public function ability(string $to): string
    {
        return $to === Status::Selected ? 'accept' : 'changeStatus';
    }

    /** @return array<int, string> */
    public function rejectionReasons(): array
    {
        return array_values(config('recruitment.decisions.rejection_reasons', []));
    }

    public function requiresReasonCode(string $to): bool
    {
        return $to === Status::Rejected;
    }

    /**
     * A written reason: to take back a rejection or an acceptance, or when
     * the rejection reason is "other".
     */
    public function requiresReason(string $from, string $to, ?string $reasonCode = null): bool
    {
        return $from === Status::Rejected
            || $from === Status::Archived
            || $from === Status::Selected
            || ($to === Status::Rejected && $reasonCode === self::REASON_OTHER);
    }

    public function bulkLimit(): int
    {
        return max(1, (int) config('recruitment.decisions.bulk_limit', 500));
    }

    /**
     * $expectedFrom is the status the reviewer was looking at. If someone else
     * moved the application in the meantime, this refuses rather than
     * overwriting a decision the reviewer never saw.
     *
     * $notify applies to rejections only. The decision is committed first;
     * the email is queued afterwards and can fail without touching it.
     */
    public function change(
        User $actor,
        RecruitmentApplication $application,
        string $expectedFrom,
        string $to,
        ?string $reason,
        ?string $reasonCode = null,
        bool $notify = false,
    ): RecruitmentApplicationDecision {
        Gate::forUser($actor)->authorize($this->ability($to), $application);

        $reason = trim((string) $reason) ?: null;
        $reasonCode = trim((string) $reasonCode) ?: null;
        $notices = [];

        $decision = DB::transaction(function () use ($actor, $application, $expectedFrom, $to, $reason, $reasonCode, $notify, &$notices): RecruitmentApplicationDecision {
            $locked = RecruitmentApplication::query()->whereKey($application->getKey())->lockForUpdate()->firstOrFail();
            $from = (string) $locked->status;

            if ($from !== $expectedFrom) {
                throw ValidationException::withMessages(['statusTarget' => __('recruitment-applicant.status_change.stale')]);
            }

            // Tasks 7 and 9: manual moves only; interview- and offer-driven ones are refused here.
            if (! in_array($to, $this->manualTargetsFrom($from), true)) {
                throw ValidationException::withMessages(['statusTarget' => __('recruitment-applicant.status_change.not_allowed')]);
            }

            $this->validateReason($from, $to, $reasonCode, $reason, 'statusReasonCode', 'statusReason');

            $decision = $this->record($actor, $locked, $from, $to, $reasonCode, $reason);

            if ($notify && $to === Status::Rejected) {
                [$outcome, $notice] = $this->notices->prepare($actor, $locked, $decision);
                if ($notice !== null) {
                    $notices[] = $notice;
                }
            }

            return $decision;
        });

        $this->notices->dispatch($notices);

        if (in_array($to, [Status::Shortlisted, Status::Finalist, Status::Selected], true)) {
            DB::afterCommit(function () use ($application, $to): void {
                try {
                    $this->notifyPositionRequester($application, $to);
                } catch (Throwable $exception) {
                    report($exception);
                }
            });
        }

        return $decision;
    }

    /**
     * Rejects every selected application still in screening, and — when
     * $notify — queues one apology email per candidate.
     *
     * The ids come from the browser. Any the actor cannot see are dropped and
     * counted, never named. Already-rejected applications keep their original
     * decision; with $notify they get the email only if they never had one.
     * Applications past screening are left alone.
     *
     * The decisions are one transaction: all are saved or none are. Emails are
     * queued only after it commits, and a failure there is recorded on the
     * notice, never rolled back into the decisions.
     *
     * @param  iterable<mixed>  $applicationIds
     * @return array{rejected: int, already_rejected: int, ineligible: int, out_of_scope: int, queued: int, already_notified: int, no_recipient: int, queue_failed: int}
     */
    public function bulkReject(User $actor, iterable $applicationIds, mixed $reasonCode, mixed $reason, bool $notify): array
    {
        Gate::forUser($actor)->authorize('bulkReject', RecruitmentApplication::class);

        $ids = $this->normalizeIds($applicationIds);
        $reasonCode = is_string($reasonCode) ? trim($reasonCode) : null;
        $reason = is_string($reason) ? (trim($reason) ?: null) : null;

        // Validated before any row is touched, with no status to lean on.
        $this->validateReason(Status::Submitted, Status::Rejected, $reasonCode, $reason, 'reasonCode', 'reason');

        $outcome = [
            'rejected' => [], 'already_rejected' => [], 'ineligible' => [],
            'queued' => [], 'already_notified' => [], 'no_recipient' => [],
        ];
        $notices = [];

        DB::transaction(function () use ($actor, $ids, $reasonCode, $reason, $notify, &$outcome, &$notices): void {
            $applications = RecruitmentApplication::query()
                ->visibleTo($actor)
                ->whereKey($ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($notify) {
                $this->preloadForNotices($applications);
            }

            foreach ($applications as $application) {
                $from = (string) $application->status;
                $decision = null;

                if ($from === Status::Rejected) {
                    $outcome['already_rejected'][] = $application->getKey();
                } elseif (in_array($from, self::BULK_REJECTABLE, true)) {
                    $decision = $this->record($actor, $application, $from, Status::Rejected, $reasonCode, $reason, bulk: true);
                    $outcome['rejected'][] = $application->getKey();
                } else {
                    $outcome['ineligible'][] = $application->getKey();

                    continue;
                }

                if ($notify) {
                    [$result, $notice] = $this->notices->prepare($actor, $application, $decision);
                    $outcome[$result][] = $application->getKey();
                    if ($notice !== null) {
                        $notices[] = $notice;
                    }
                }
            }

            $outcome['out_of_scope'] = count($ids) - $applications->count();

            // One entry describing the whole batch, alongside the per-application
            // entries record() writes. Out-of-scope ids are counted, not listed.
            $this->activity->log(
                'recruitment_application.bulk_rejected',
                causer: $actor,
                properties: [
                    'reason_code' => $reasonCode,
                    'notify' => $notify,
                    'requested' => count($ids),
                    'rejected_ids' => $outcome['rejected'],
                    'already_rejected_ids' => $outcome['already_rejected'],
                    'ineligible_ids' => $outcome['ineligible'],
                    'notice_queued_ids' => $outcome['queued'],
                    'out_of_scope_count' => $outcome['out_of_scope'],
                    'role' => $actor->myRole(),
                ],
                logName: self::AUDIT_LOG,
            );
        });

        $queueFailed = $this->notices->dispatch($notices);

        return [
            'rejected' => count($outcome['rejected']),
            'already_rejected' => count($outcome['already_rejected']),
            'ineligible' => count($outcome['ineligible']),
            'out_of_scope' => $outcome['out_of_scope'],
            'queued' => count($outcome['queued']) - $queueFailed,
            'already_notified' => count($outcome['already_notified']),
            'no_recipient' => count($outcome['no_recipient']),
            'queue_failed' => $queueFailed,
        ];
    }

    /**
     * Accepts the AI screening's suggestion for every selected application
     * still in screening: "shortlist" is shortlisted, "reject" is rejected with
     * the suggested reason, "review" stays where it is for a person to read.
     *
     * The AI never moves anything by itself: this runs only when a user with
     * the bulk rejection grant asks for it, and every decision is recorded
     * under that user. Scope, limits, the single transaction and the emails
     * follow bulkReject().
     *
     * @param  iterable<mixed>  $applicationIds
     * @return array{shortlisted: int, rejected: int, left_for_review: int, no_suggestion: int, ineligible: int, out_of_scope: int, queued: int, already_notified: int, no_recipient: int, queue_failed: int}
     */
    public function applyAiSuggestions(User $actor, iterable $applicationIds, bool $notify): array
    {
        Gate::forUser($actor)->authorize('bulkReject', RecruitmentApplication::class);

        $ids = $this->normalizeIds($applicationIds);

        $outcome = [
            'shortlisted' => [], 'rejected' => [], 'left_for_review' => [], 'no_suggestion' => [], 'ineligible' => [],
            'queued' => [], 'already_notified' => [], 'no_recipient' => [],
        ];
        $notices = [];
        $shortlisted = [];

        DB::transaction(function () use ($actor, $ids, $notify, &$outcome, &$notices, &$shortlisted): void {
            $applications = RecruitmentApplication::query()
                ->visibleTo($actor)
                ->whereKey($ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $applications->load('aiScreening');

            if ($notify) {
                $this->preloadForNotices($applications);
            }

            foreach ($applications as $application) {
                $id = $application->getKey();
                $from = (string) $application->status;
                $screening = $application->aiScreening;

                if (! in_array($from, self::AI_SUGGESTION_APPLICABLE, true)) {
                    $outcome['ineligible'][] = $id;

                    continue;
                }

                $suggestion = $screening?->isCompleted() ? $screening->suggestion : null;
                $note = __('recruitment-applicant.ai_screening.decision_note', ['score' => (int) $screening?->score]);

                if ($suggestion === RecruitmentAiScreening::SUGGEST_REVIEW) {
                    $outcome['left_for_review'][] = $id;

                    continue;
                }

                if ($suggestion === RecruitmentAiScreening::SUGGEST_SHORTLIST) {
                    $this->record($actor, $application, $from, Status::Shortlisted, null, $note, bulk: true);
                    $outcome['shortlisted'][] = $id;
                    $shortlisted[] = $application;
                } elseif ($suggestion === RecruitmentAiScreening::SUGGEST_REJECT && ($reasonCode = $this->aiRejectionReason($screening)) !== null) {
                    $decision = $this->record($actor, $application, $from, Status::Rejected, $reasonCode, $note, bulk: true);
                    $outcome['rejected'][] = $id;

                    if ($notify) {
                        [$result, $notice] = $this->notices->prepare($actor, $application, $decision);
                        $outcome[$result][] = $id;
                        if ($notice !== null) {
                            $notices[] = $notice;
                        }
                    }
                } else {
                    $outcome['no_suggestion'][] = $id;

                    continue;
                }

                $screening->forceFill(['applied_at' => now(), 'applied_by_user_id' => $actor->getKey()])->save();
            }

            $outcome['out_of_scope'] = count($ids) - $applications->count();

            $this->activity->log(
                'recruitment_application.ai_suggestions_applied',
                causer: $actor,
                properties: [
                    'notify' => $notify,
                    'requested' => count($ids),
                    'shortlisted_ids' => $outcome['shortlisted'],
                    'rejected_ids' => $outcome['rejected'],
                    'left_for_review_ids' => $outcome['left_for_review'],
                    'no_suggestion_ids' => $outcome['no_suggestion'],
                    'ineligible_ids' => $outcome['ineligible'],
                    'notice_queued_ids' => $outcome['queued'],
                    'out_of_scope_count' => $outcome['out_of_scope'],
                    'role' => $actor->myRole(),
                ],
                logName: self::AUDIT_LOG,
            );
        });

        $queueFailed = $this->notices->dispatch($notices);

        // One notification per recruitment request, however many were shortlisted for it.
        foreach (collect($shortlisted)->unique('vacancy_id') as $application) {
            try {
                $this->notifyPositionRequester($application, Status::Shortlisted);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return [
            'shortlisted' => count($outcome['shortlisted']),
            'rejected' => count($outcome['rejected']),
            'left_for_review' => count($outcome['left_for_review']),
            'no_suggestion' => count($outcome['no_suggestion']),
            'ineligible' => count($outcome['ineligible']),
            'out_of_scope' => $outcome['out_of_scope'],
            'queued' => count($outcome['queued']) - $queueFailed,
            'already_notified' => count($outcome['already_notified']),
            'no_recipient' => count($outcome['no_recipient']),
            'queue_failed' => $queueFailed,
        ];
    }

    /**
     * The suggested rejection reason, when it is one of ours. "other" needs a
     * note written by a person, so it and anything unknown fall back to the
     * neutral reason.
     */
    private function aiRejectionReason(RecruitmentAiScreening $screening): ?string
    {
        $allowed = array_diff($this->rejectionReasons(), [self::REASON_OTHER]);

        return match (true) {
            in_array($screening->reason_code, $allowed, true) => $screening->reason_code,
            in_array(self::AI_FALLBACK_REASON, $allowed, true) => self::AI_FALLBACK_REASON,
            default => null,
        };
    }

    private function notifyPositionRequester(RecruitmentApplication $application, string $stage): void
    {
        $application->loadMissing('applicant', 'vacancy.createdFromRequest.actualRequester', 'vacancy.createdFromRequest.requester');
        $request = $application->vacancy?->createdFromRequest;
        $requester = $request?->actualRequester ?? $request?->requester;

        if ($requester === null) {
            return;
        }

        $url = $application->applicant && Gate::forUser($requester)->allows('view', $application->applicant)
            ? route('recruitment.applicants.show', ['applicantId' => $application->applicant_id])
            : route('recruitment.requests.show', ['requestId' => $request->id]);

        $requester->notify(new RecruitmentCandidateStageChanged($stage, $url));
    }

    /**
     * @param  array<int, array{0: string, 1: string}>  $allowed  the moves this caller owns
     */
    private function applySystemTransition(User $actor, RecruitmentApplication $locked, string $to, array $allowed, string $reasonCode): RecruitmentApplicationDecision
    {
        $from = (string) $locked->status;

        if (! in_array([$from, $to], $allowed, true) || ! in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            throw ValidationException::withMessages(['statusTarget' => __('recruitment-applicant.status_change.not_allowed')]);
        }

        return $this->record($actor, $locked, $from, $to, null, null, systemReasonCode: $reasonCode);
    }

    /**
     * Tasks 7, 9 and 10: TRANSITIONS minus the system-driven moves.
     *
     * @return array<int, string>
     */
    private function manualTargetsFrom(string $from): array
    {
        return array_values(array_filter(
            self::TRANSITIONS[$from] ?? [],
            fn (string $to): bool => ! $this->isSystemDriven($from, $to),
        ));
    }

    /** Tasks 7, 9 and 10: moves only the interview, offer or conversion services make. */
    private function isSystemDriven(string $from, string $to): bool
    {
        return in_array([$from, $to], self::INTERVIEW_DRIVEN, true)
            || in_array([$from, $to], self::AUTO_SHORTLIST_DRIVEN, true)
            || in_array([$from, $to], self::OFFER_DRIVEN, true)
            || in_array([$from, $to], self::CONVERSION_DRIVEN, true);
    }

    /**
     * The applicant (for anonymization) and any existing notice (locked), in
     * two queries for the whole batch instead of two per application.
     */
    private function preloadForNotices(EloquentCollection $applications): void
    {
        $applications->load('applicant:id,anonymized_at');

        $notices = RecruitmentRejectionNotice::query()
            ->whereIn('application_id', $applications->modelKeys())
            ->lockForUpdate()
            ->get()
            ->keyBy('application_id');

        $applications->each(fn (RecruitmentApplication $application) => $application->setRelation(
            'rejectionNotice',
            $notices->get($application->getKey()),
        ));
    }

    private function validateReason(string $from, string $to, ?string $reasonCode, ?string $reason, string $codeField, string $reasonField): void
    {
        if ($this->requiresReasonCode($to) && ! in_array($reasonCode, $this->rejectionReasons(), true)) {
            throw ValidationException::withMessages([$codeField => __('recruitment-applicant.decisions.reason_code_required')]);
        }

        if ($this->requiresReason($from, $to, $reasonCode) && ($reason === null || mb_strlen($reason) < self::MIN_REASON)) {
            throw ValidationException::withMessages([
                $reasonField => __('recruitment-applicant.status_change.reason_required', ['min' => self::MIN_REASON]),
            ]);
        }
    }

    /** Call inside a transaction, on a row already locked and validated. */
    private function record(
        ?User $actor, // M4: null for the automatic shortlist
        RecruitmentApplication $locked,
        string $from,
        string $to,
        ?string $reasonCode,
        ?string $reason,
        bool $bulk = false,
        ?string $systemReasonCode = null, // Tasks 7, 9 and 10: set by applySystemTransition()
    ): RecruitmentApplicationDecision {
        RecruitmentApplication::applyDecision($locked, $to);

        $decision = RecruitmentApplicationDecision::query()->forceCreate([
            'application_id' => $locked->getKey(),
            'from_status' => $from,
            'to_status' => $to,
            'reason_code' => $systemReasonCode ?? ($to === Status::Rejected ? $reasonCode : self::REASON_CODE),
            'reason_text' => $reason,
            'decided_by_user_id' => $actor?->getKey(),
            'decided_at' => now(),
        ]);

        // A reopened application's queued apology must not go out.
        if ($from === Status::Rejected) {
            RecruitmentRejectionNotice::query()
                ->where('application_id', $locked->getKey())
                ->where('status', RecruitmentRejectionNotice::STATUS_QUEUED)
                ->update(['status' => RecruitmentRejectionNotice::STATUS_CANCELLED]);
        }

        $this->activity->log(
            'recruitment_application.status_changed',
            subject: $locked,
            causer: $actor,
            properties: [
                'from' => $from,
                'to' => $to,
                'decision_id' => $decision->getKey(),
                'reason_code' => $decision->reason_code,
                'bulk' => $bulk,
                'role' => $actor?->myRole() ?? 'system',
            ],
            logName: self::AUDIT_LOG,
        );

        return $decision;
    }

    /**
     * @param  iterable<mixed>  $applicationIds
     * @return array<int, int>
     */
    private function normalizeIds(iterable $applicationIds): array
    {
        $ids = [];
        foreach ($applicationIds as $id) {
            if (is_scalar($id) && ($int = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) !== false) {
                $ids[$int] = $int;
            }
        }

        if ($ids === []) {
            throw ValidationException::withMessages(['applicationIds' => __('recruitment-applicant.decisions.bulk_empty')]);
        }

        if (count($ids) > $this->bulkLimit()) {
            throw ValidationException::withMessages(['applicationIds' => __('recruitment-applicant.decisions.bulk_too_many', ['max' => $this->bulkLimit()])]);
        }

        return array_values($ids);
    }
}
