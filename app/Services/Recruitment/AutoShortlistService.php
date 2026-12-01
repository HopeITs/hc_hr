<?php

namespace App\Services\Recruitment;

use App\Enums\HiringCampaignStatus;
use App\Enums\RecruitmentApplicationStatus as Status;
use App\Enums\RecruitmentFileScanStatus;
use App\Models\HiringCampaign;
use App\Models\RecruitmentApplicantFile;
use App\Models\RecruitmentApplication;
use App\Services\HiringCampaignStateMachine;
use App\Services\Recruitment\Cv\MatchScore;
use App\Services\RecruitmentApplicationStatusService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * M4: when a campaign stops taking applications, the best-matching CVs fill
 * the shortlist and the rest are archived without a rejection notice.
 *
 * The run, once per closed or expired campaign:
 *
 *  1. Candidates are the applications still waiting for screening
 *     (Submitted / Under review). Screening is the system's alone (hiring
 *     meeting decision, 2026-12-01): HR has no manual move from there, so
 *     every one of them is ranked.
 *  2. While any candidate's CV is still in the virus scan or being read, the
 *     run waits (recruitment.cv.analysis_wait_hours from the first try);
 *     after that it ranks with what exists and logs the CVs it missed.
 *  3. Each candidate is scored (MatchScore), then ranked by score, highest
 *     first; a tie goes to the earlier submission, then the lower id.
 *  4. Seats = recruitment.cv.shortlist_limit minus every application already
 *     on the shortlist or past it. The best candidates scoring above zero
 *     take the seats; every other candidate is archived, a zero score too
 *     (nothing in the CV matched), even when seats are left. HR can bring
 *     any archived applicant back by hand.
 *
 * One transaction per campaign, under a lock on the campaign row, so two
 * runs serialize and the second finds no candidates: a repeat run changes
 * nothing. No bulk limit applies: every candidate is ranked.
 *
 * Skipped: campaigns whose link mode is in
 * recruitment.cv.auto_shortlist_excluded_modes (M5's "no application" mode).
 *
 * A request approved before keywords became required may name no keyword,
 * no experience and no qualification: there is nothing to score, so the
 * earliest submissions take the seats instead (outcome NO_CRITERIA).
 */
class AutoShortlistService
{
    public const RAN = 'ran';

    public const WAITING = 'waiting';

    public const NOTHING_TO_DO = 'nothing_to_do';

    public const EXCLUDED = 'excluded';

    public const NOT_CLOSED = 'not_closed';

    public const NO_CRITERIA = 'no_criteria';

    /** Statuses that hold a shortlist seat. */
    public const SEATED = [
        Status::Shortlisted, Status::InterviewScheduled, Status::Interviewed, Status::Finalist,
        Status::Selected, Status::OfferSent, Status::OfferAccepted, Status::OfferRejected, Status::Hired,
    ];

    private const CANDIDATE = [Status::Submitted, Status::UnderReview];

    public function __construct(
        private readonly MatchScore $score,
        private readonly RecruitmentApplicationStatusService $statuses,
        private readonly HiringCampaignStateMachine $states,
    ) {}

    /** Whether a campaign is ever ranked automatically (M5 excludes its own mode). */
    public function appliesTo(HiringCampaign $campaign): bool
    {
        return ! in_array((string) $campaign->link_mode, (array) config('recruitment.cv.auto_shortlist_excluded_modes', []), true);
    }

    /**
     * @return array{outcome: string, shortlisted: int, archived: int, missing_cvs: array<int, int>}
     */
    public function run(HiringCampaign $campaign): array
    {
        if (! $this->appliesTo($campaign)) {
            return $this->outcome(self::EXCLUDED);
        }

        return DB::transaction(function () use ($campaign): array {
            $locked = HiringCampaign::query()->whereKey($campaign->getKey())->lockForUpdate()->first();

            if ($locked === null || ! in_array($this->states->effective($locked), [HiringCampaignStatus::Closed, HiringCampaignStatus::Expired], true)) {
                return $this->outcome(self::NOT_CLOSED);
            }

            $candidates = $this->candidates($locked);
            if ($candidates->isEmpty()) {
                return $this->outcome(self::NOTHING_TO_DO);
            }

            $byScore = $this->hasCriteria($locked);

            $missing = $byScore
                ? $candidates->filter(fn (RecruitmentApplication $application): bool => $this->cvStillBeingRead($application))
                : $candidates->take(0);

            if ($missing->isNotEmpty()) {
                $since = $locked->auto_shortlist_pending_since ?? now();
                if (now()->lt($since->copy()->addHours((int) config('recruitment.cv.analysis_wait_hours', 24)))) {
                    $locked->forceFill(['auto_shortlist_pending_since' => $since])->save();

                    return $this->outcome(self::WAITING, missing: $missing->modelKeys());
                }

                Log::warning('Automatic shortlist ranked without CVs still being read.', [
                    'campaign_id' => $locked->getKey(),
                    'application_ids' => $missing->modelKeys(),
                ]);
            }

            if ($byScore) {
                $candidates->each(fn (RecruitmentApplication $application) => $this->score->refresh($application));
            }

            // Without criteria every score counts as equal: submission order.
            $ranked = $candidates
                ->sort(fn (RecruitmentApplication $a, RecruitmentApplication $b): int => [$this->rankScore($b, $byScore), $this->submitted($a), $a->getKey()]
                    <=> [$this->rankScore($a, $byScore), $this->submitted($b), $b->getKey()])
                ->values();

            $seats = max(0, (int) config('recruitment.cv.shortlist_limit', 30) - $this->seated($locked));
            $shortlist = $ranked->filter(fn (RecruitmentApplication $application): bool => ! $byScore || (int) $application->match_score > 0)
                ->take($seats)
                ->map(fn (RecruitmentApplication $application): int => (int) $application->getKey())
                ->all();

            $counts = ['shortlisted' => 0, 'archived' => 0];
            foreach ($ranked as $rank => $application) {
                $to = in_array((int) $application->getKey(), $shortlist, true) ? Status::Shortlisted : Status::Archived;

                $this->statuses->applyShortlistTransition(
                    $application,
                    $to,
                    $byScore
                        ? sprintf('%d/100 · %d/%d', (int) $application->match_score, $rank + 1, $ranked->count())
                        : sprintf('%d/%d', $rank + 1, $ranked->count()),
                );
                $counts[$to === Status::Shortlisted ? 'shortlisted' : 'archived']++;
            }

            $result = $this->outcome($byScore ? self::RAN : self::NO_CRITERIA, $counts['shortlisted'], $counts['archived'], $missing->modelKeys());
            $this->remember($locked, $result);

            return $result;
        });
    }

    /** @return Collection<int, RecruitmentApplication> */
    private function candidates(HiringCampaign $campaign): Collection
    {
        return RecruitmentApplication::query()
            ->where('campaign_id', $campaign->getKey())
            ->whereIn('status', self::CANDIDATE)
            ->with(['cvFiles.cvAnalysis'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function seated(HiringCampaign $campaign): int
    {
        return RecruitmentApplication::query()
            ->where('campaign_id', $campaign->getKey())
            ->whereIn('status', self::SEATED)
            ->count();
    }

    /** The score that ranks, or 0 for all when there are no criteria to score by. */
    private function rankScore(RecruitmentApplication $application, bool $byScore): int
    {
        return $byScore ? (int) $application->match_score : 0;
    }

    /** Unix time of the submission; a missing one ranks last among equals. */
    private function submitted(RecruitmentApplication $application): int
    {
        return $application->submitted_at?->getTimestamp() ?? PHP_INT_MAX;
    }

    /** The request asked for something a CV can be matched against. */
    private function hasCriteria(HiringCampaign $campaign): bool
    {
        $detail = $campaign->vacancy?->createdFromRequest?->latestVersion?->positionDetail;

        return $detail !== null && (
            trim((string) $detail->required_skills) !== ''
            || $detail->required_experience_years !== null
            || trim((string) $detail->required_qualifications) !== ''
        );
    }

    /** A CV still in the scan, or cleared and not yet read. */
    private function cvStillBeingRead(RecruitmentApplication $application): bool
    {
        return $application->cvFiles
            ->whereNull('archived_at')
            ->contains(fn (RecruitmentApplicantFile $file): bool => $file->scan_status === RecruitmentFileScanStatus::Pending
                || ($file->scan_status === RecruitmentFileScanStatus::Clean
                    && $file->cvAnalysis === null
                    && (bool) config('recruitment.cv_analysis.enabled', true)));
    }

    /** @param array{outcome: string, shortlisted: int, archived: int, missing_cvs: array<int, int>} $result */
    private function remember(HiringCampaign $campaign, array $result): void
    {
        $campaign->forceFill([
            'auto_shortlist_pending_since' => null,
            'auto_shortlist_ran_at' => now(),
            'auto_shortlist_summary_json' => $result + [
                'limit' => (int) config('recruitment.cv.shortlist_limit', 30),
                'score_version' => (string) config('recruitment.cv.score_version', '1'),
            ],
        ])->save();
    }

    /**
     * @param  array<int, int>  $missing
     * @return array{outcome: string, shortlisted: int, archived: int, missing_cvs: array<int, int>}
     */
    private function outcome(string $outcome, int $shortlisted = 0, int $archived = 0, array $missing = []): array
    {
        return [
            'outcome' => $outcome,
            'shortlisted' => $shortlisted,
            'archived' => $archived,
            'missing_cvs' => array_values($missing),
        ];
    }
}
