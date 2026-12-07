<?php

namespace App\Services;

use App\Enums\RecruitmentApplicationStatus;
use App\Enums\RecruitmentEvaluationRecommendation;
use App\Enums\RecruitmentFileScanStatus;
use App\Models\City;
use App\Models\HiringCampaign;
use App\Models\RecruitmentAiScreening;
use App\Models\RecruitmentApplicant;
use App\Models\RecruitmentApplicantFile;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentApplicationFlag;
use App\Models\RecruitmentRequest;
use App\Models\RecruitmentTag;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The one place applications are filtered.
 *
 * Filters only ever narrow. query() starts from RecruitmentApplication::
 * visibleTo(), and every narrowing method here assumes a query that already
 * did — so a campaign, city or tag id typed into the browser can shrink a
 * result, never widen it past the user's scope. Values that do not parse
 * are dropped, not rejected: a stale bookmark shows an unfiltered list
 * rather than an error.
 *
 * Each filter is a single indexed sub-select on the application row, never
 * a join that multiplies rows, so counts and pagination stay correct and a
 * large result set costs one query per page.
 */
class RecruitmentApplicationFilters
{
    public const MAX_SEARCH = 100;

    public const MAX_IDS = 50;

    public const CV_AVAILABLE = 'available';

    public const CV_NONE = 'none';

    /** M4: match score bands. */
    public const MATCH_HIGH = 'high';

    public const MATCH_MEDIUM = 'medium';

    public const MATCH_LOW = 'low';

    public const MATCH_UNSCORED = 'unscored';

    public const AI_NONE = 'none';

    /**
     * @param  array<string, mixed>  $filters  campaign, status, city, tag, source, cv,
     *                                         previous, ai_suggestion, endorsement_group, evaluation, match,
     *                                         submitted_from, submitted_to, search
     */
    public function query(User $user, array $filters = []): Builder
    {
        $query = RecruitmentApplication::query()->visibleTo($user);

        $this->campaign($query, $filters['campaign'] ?? null);
        $this->status($query, $filters['status'] ?? null);
        $this->city($query, $filters['city'] ?? null);
        $this->tag($query, $filters['tag'] ?? null);
        $this->flagType($query, $filters['flag_type'] ?? null);
        $this->flagCategory($query, $filters['flag_category'] ?? null);
        $this->source($query, $filters['source'] ?? null);
        $this->cv($query, $filters['cv'] ?? null);
        $this->previousApplicant($query, $filters['previous'] ?? null);
        $this->aiSuggestion($query, $filters['ai_suggestion'] ?? null);
        $this->endorsementGroup($query, $filters['endorsement_group'] ?? null);
        if ($user->hasActivePermission('recruitment-applicants.view-evaluations')) {
            $this->evaluationRecommendation($query, $filters['evaluation'] ?? null);
        }
        $this->matchScore($query, $filters['match'] ?? null);
        $this->submittedBetween($query, $filters['submitted_from'] ?? null, $filters['submitted_to'] ?? null);
        $this->search($query, $filters['search'] ?? null);

        return $query;
    }

    // --------------------------------------------
    // Narrowing — each assumes an already scoped query
    // --------------------------------------------

    public function campaign(Builder $query, mixed $value): Builder
    {
        $ids = $this->ids($value);

        return $ids === [] ? $query : $query->whereIn($query->qualifyColumn('campaign_id'), $ids);
    }

    public function status(Builder $query, mixed $value): Builder
    {
        $statuses = array_values(array_intersect(
            array_map('strval', array_filter((array) $value, 'is_scalar')),
            RecruitmentApplicationStatus::values(),
        ));

        return $statuses === [] ? $query : $query->whereIn($query->qualifyColumn('status'), $statuses);
    }

    /** The vacancy's governorate: the city on the request the campaign came from. */
    public function city(Builder $query, mixed $value): Builder
    {
        $ids = $this->ids($value);

        if ($ids === []) {
            return $query;
        }

        return $query->whereIn($query->qualifyColumn('campaign_id'), $this->campaignsInCities(HiringCampaign::query(), $ids)
            ->select('hiring_campaigns.id'));
    }

    /** Any of the given tags. A deleted tag matches nothing. */
    public function tag(Builder $query, mixed $value): Builder
    {
        $ids = $this->ids($value);

        if ($ids === []) {
            return $query;
        }

        return $query->whereIn($query->qualifyColumn('id'), DB::table('recruitment_application_tags')
            ->join('recruitment_tags', 'recruitment_tags.id', '=', 'recruitment_application_tags.tag_id')
            ->whereNull('recruitment_tags.deleted_at')
            ->whereIn('recruitment_application_tags.tag_id', $ids)
            ->select('recruitment_application_tags.application_id'));
    }

    public function flagType(Builder $query, mixed $value): Builder
    {
        if (! is_string($value) || ! in_array($value, RecruitmentApplicationFlag::types(), true)) {
            return $query;
        }

        return $query->whereExists(RecruitmentApplicationFlag::query()
            ->select('id')
            ->whereColumn('application_id', $query->qualifyColumn('id'))
            ->where('type', $value));
    }

    public function flagCategory(Builder $query, mixed $value): Builder
    {
        if (! is_string($value) || ! array_key_exists($value, RecruitmentApplicationFlag::reasons())) {
            return $query;
        }

        return $query->whereExists(RecruitmentApplicationFlag::query()
            ->select('id')
            ->whereColumn('application_id', $query->qualifyColumn('id'))
            ->where('category', $value));
    }

    public function source(Builder $query, mixed $value): Builder
    {
        $sources = array_values(array_filter(
            array_map(fn ($source): string => mb_substr(trim((string) $source), 0, 60), array_filter((array) $value, 'is_scalar')),
            fn (string $source): bool => $source !== '',
        ));

        if ($sources === []) {
            return $query;
        }

        return $query->whereIn($query->qualifyColumn('applicant_id'), RecruitmentApplicant::query()
            ->select('id')
            ->whereIn('source', $sources));
    }

    /**
     * 'available' — a clean CV that is not archived; 'none' — no CV at all.
     * Pending and blocked files are neither, and are left to the CV column.
     */
    public function cv(Builder $query, mixed $value): Builder
    {
        return match ($value) {
            self::CV_AVAILABLE => $query->whereExists($this->cvFiles($query)
                ->where('recruitment_applicant_files.scan_status', RecruitmentFileScanStatus::Clean)
                ->whereNull('recruitment_applicant_files.archived_at')),
            self::CV_NONE => $query->whereNotExists($this->cvFiles($query)),
            default => $query,
        };
    }

    /** M4: the stored match score, by band: 75 and up, 50–74, under 50, not scored yet. */
    public function matchScore(Builder $query, mixed $value): Builder
    {
        $column = $query->qualifyColumn('match_score');

        return match ($value) {
            self::MATCH_HIGH => $query->where($column, '>=', 75),
            self::MATCH_MEDIUM => $query->whereBetween($column, [50, 74]),
            self::MATCH_LOW => $query->where($column, '<', 50),
            self::MATCH_UNSCORED => $query->whereNull($column),
            default => $query,
        };
    }

    /** A flag, never a decision: this narrows a list, it rejects nobody. */
    public function previousApplicant(Builder $query, mixed $value): Builder
    {
        // filter_var() reads null and '' as false, which would silently turn
        // "no filter" into "first applications only".
        $flag = is_bool($value) || (is_scalar($value) && $value !== '')
            ? filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)
            : null;

        return match ($flag) {
            true => $query->whereExists($this->earlierApplication($query)),
            false => $query->whereNotExists($this->earlierApplication($query)),
            default => $query,
        };
    }

    /**
     * What the AI screening suggested, or 'none' for an application with no
     * completed screening. It narrows a list; the suggestion itself changes
     * nothing until a person accepts it.
     */
    public function aiSuggestion(Builder $query, mixed $value): Builder
    {
        if (! is_string($value) || ! in_array($value, [...RecruitmentAiScreening::SUGGESTIONS, self::AI_NONE], true)) {
            return $query;
        }

        $screenings = DB::table('recruitment_ai_screenings')
            ->selectRaw('1')
            ->whereColumn('recruitment_ai_screenings.application_id', $query->qualifyColumn('id'))
            ->where('recruitment_ai_screenings.status', RecruitmentAiScreening::COMPLETED);

        return $value === self::AI_NONE
            ? $query->whereNotExists($screenings)
            : $query->whereExists($screenings->where('recruitment_ai_screenings.suggestion', $value));
    }

    /**
     * Match M6 indicator marks from active evaluations and application flags.
     * Historical recommendation values remain valid for existing filter links.
     */
    public function evaluationRecommendation(Builder $query, mixed $value): Builder
    {
        $allowed = [...RecruitmentEvaluationRecommendation::values(), 'green', 'red', 'general_red', 'none'];

        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            return $query;
        }

        $evaluations = $this->activeEvaluations($query);

        if (in_array($value, RecruitmentEvaluationRecommendation::values(), true)) {
            return $query->whereExists($evaluations->where('evaluations.recommendation', $value));
        }

        $flags = DB::table('recruitment_application_flags as evaluation_flags')
            ->selectRaw('1')
            ->whereColumn('evaluation_flags.application_id', $query->qualifyColumn('id'))
            ->whereNotNull('evaluation_flags.indicator_snapshot');

        $marks = $value === 'none' ? RecruitmentApplicationFlag::types() : [$value === 'general_red' ? 'red' : $value];
        $flags->whereIn('evaluation_flags.type', $marks);
        if ($value === 'general_red') {
            $flags->where('evaluation_flags.indicator_snapshot->scope', 'general');
        }

        $grammar = $evaluations->getGrammar();
        $indicatorAnswers = $grammar->wrap('evaluations.indicator_answers');

        if ($query->getConnection()->getDriverName() === 'sqlite') {
            $answerAlias = $grammar->wrapTable('answers');
            $evaluations->whereExists(function (QueryBuilder $answers) use ($marks, $value, $indicatorAnswers, $answerAlias): void {
                $answers->selectRaw('1')
                    ->fromRaw("json_each({$indicatorAnswers}) as {$answerAlias}")
                    ->whereIn('answers.value->mark', $marks);
                if ($value === 'general_red') {
                    $answers->where('answers.value->scope', 'general');
                }
            });
        } else {
            $evaluations->where(function (QueryBuilder $matches) use ($marks, $value, $indicatorAnswers): void {
                foreach ($marks as $mark) {
                    $answer = ['mark' => $mark];
                    if ($value === 'general_red') {
                        $answer['scope'] = 'general';
                    }

                    $matches->orWhereRaw("json_contains(json_extract({$indicatorAnswers}, '$.*'), ?) = 1", [json_encode($answer, JSON_THROW_ON_ERROR)]);
                }
            });
        }

        if ($value === 'none') {
            return $query->whereNotExists($evaluations)->whereNotExists($flags);
        }

        return $query->where(fn (Builder $applications) => $applications->whereExists($evaluations)->orWhereExists($flags));
    }

    public function submittedBetween(Builder $query, mixed $from, mixed $to): Builder
    {
        if (($start = $this->date($from)) !== null) {
            $query->where($query->qualifyColumn('submitted_at'), '>=', $start->startOfDay());
        }

        if (($end = $this->date($to)) !== null) {
            $query->where($query->qualifyColumn('submitted_at'), '<=', $end->endOfDay());
        }

        return $query;
    }

    /** Name or e-mail, as a literal substring: % and _ typed in are not wildcards. */
    public function search(Builder $query, mixed $value): Builder
    {
        $term = is_scalar($value) ? mb_substr(trim((string) $value), 0, self::MAX_SEARCH) : '';

        if ($term === '') {
            return $query;
        }

        // An explicit ESCAPE character: MySQL defaults to backslash, SQLite
        // has no default, and '!' needs no quoting in either.
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term)).'%';

        return $query->whereIn($query->qualifyColumn('applicant_id'), RecruitmentApplicant::query()
            ->select('id')
            ->where(fn (Builder $applicants) => $applicants
                ->whereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(email_normalized) LIKE ? ESCAPE '!'", [$like])));
    }

    // --------------------------------------------
    // Options — every list is drawn from inside the user's scope
    // --------------------------------------------

    /** @return array<int, string> */
    public function campaignOptions(User $user, mixed $city = null): array
    {
        $query = HiringCampaign::query()
            ->where(fn (Builder $query) => $query
                ->whereIn('id', RecruitmentApplication::query()
                    ->profileVisibleTo($user)
                    ->select('campaign_id'))
                // M5: candidates of an interviews-only campaign are added on
                // this list, so it is listed before it has any.
                ->orWhere(fn (Builder $query) => $query
                    ->where('link_mode', HiringCampaign::NO_APPLICATION)
                    ->visibleTo($user)));
        $cityIds = $this->ids($city);
        if ($cityIds !== []) {
            $this->campaignsInCities($query, $cityIds);
        }

        $showGovernorate = count($cityIds) !== 1;

        return $query
            ->with('vacancy.position')
            ->when($showGovernorate, fn (Builder $campaigns) => $campaigns->with('vacancy.createdFromRequest.scopeCity'))
            ->latest('id')
            ->get()
            ->mapWithKeys(function (HiringCampaign $campaign) use ($showGovernorate): array {
                $city = $showGovernorate ? $campaign->vacancy?->createdFromRequest?->scopeCity : null;
                $label = __('recruitment-applicant.campaign_number', ['number' => $campaign->getKey()])
                    .' · '.($campaign->vacancy?->position?->title ?? '—');

                return [$campaign->getKey() => $label
                    .($city ? ' · '.($city->name ?? $city->slug) : '')];
            })
            ->all();
    }

    /** Governorates the user has at least one visible request in. */
    public function cityOptions(User $user): array
    {
        return City::query()
            ->whereIn('id', RecruitmentRequest::query()
                ->visibleTo($user)
                ->whereNotNull('scope_city_id')
                ->select('scope_city_id'))
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (City $city): array => [$city->getKey() => $city->name ?? $city->slug])
            ->all();
    }

    /** @return array<string, string> */
    public function statusOptions(): array
    {
        return collect(RecruitmentApplicationStatus::values())
            ->mapWithKeys(fn (string $status): array => [$status => __('recruitment-applicant.statuses.'.$status)])
            ->all();
    }

    /** @return array<string, string> */
    public function sourceOptions(User $user): array
    {
        return RecruitmentApplicant::query()
            ->visibleTo($user)
            ->distinct()
            ->orderBy('source')
            ->pluck('source')
            ->mapWithKeys(fn (string $source): array => [$source => RecruitmentApplicant::sourceLabel($source)])
            ->all();
    }

    /** Tag names are an HR-wide vocabulary; which applications carry them is scoped. */
    public function tagOptions(): array
    {
        return RecruitmentTag::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<string, string> */
    public function flagTypeOptions(): array
    {
        return collect(RecruitmentApplicationFlag::types())
            ->mapWithKeys(fn (string $type): array => [$type => __('recruitment-applicant.flags.types.'.$type)])
            ->all();
    }

    /** @return array<string, string> */
    public function flagCategoryOptions(): array
    {
        return collect(array_keys(RecruitmentApplicationFlag::reasons()))
            ->mapWithKeys(fn (string $category): array => [$category => __('recruitment-applicant.flags.categories.'.$category)])
            ->all();
    }

    /** @return array<string, string> */
    public function cvOptions(): array
    {
        return [
            self::CV_AVAILABLE => __('recruitment-applicant.filters.cv_available'),
            self::CV_NONE => __('recruitment-applicant.filters.cv_none'),
        ];
    }

    /** @return array<string, string> */
    public function matchScoreOptions(): array
    {
        return collect([self::MATCH_HIGH, self::MATCH_MEDIUM, self::MATCH_LOW, self::MATCH_UNSCORED])
            ->mapWithKeys(fn (string $band): array => [$band => __('recruitment-applicant.match.bands.'.$band)])
            ->all();
    }

    /** @return array<string, string> */
    public function aiSuggestionOptions(): array
    {
        return collect(RecruitmentAiScreening::SUGGESTIONS)
            ->mapWithKeys(fn (string $suggestion): array => [
                $suggestion => __('recruitment-applicant.ai_screening.suggestions.'.$suggestion),
            ])
            ->put(self::AI_NONE, __('recruitment-applicant.ai_screening.filter_none'))
            ->all();
    }

    /** @return array<string, string> */
    public function previousOptions(): array
    {
        return [
            '1' => __('recruitment-applicant.filters.previous_yes'),
            '0' => __('recruitment-applicant.filters.previous_no'),
        ];
    }

    /** @return array<string, string> */
    public function endorsementGroupOptions(): array
    {
        return [
            'preferred' => __('recruitment-applicant.endorsement.group_preferred'),
            'alternative' => __('recruitment-applicant.endorsement.group_alternative'),
            'unvoted' => __('recruitment-applicant.endorsement.group_unvoted'),
        ];
    }

    /** @return array<string, string> */
    public function evaluationRecommendationOptions(): array
    {
        return collect(['green', 'red', 'general_red'])
            ->mapWithKeys(fn (string $indicator): array => [
                $indicator => __('recruitment-applicant.dashboard.'.$indicator),
            ])
            ->put('none', __('recruitment-applicant.dashboard.no_marked_indicators'))
            ->all();
    }

    /**
     * Did this applicant apply to anything before this application — in any
     * campaign, in scope or not? Only the yes/no leaves the query; which
     * campaign it was stays behind the scope.
     */
    public function earlierApplication(Builder $query): QueryBuilder
    {
        $table = $query->getModel()->getTable();

        return DB::table('recruitment_applications as prior')
            ->selectRaw('1')
            ->whereColumn('prior.applicant_id', "{$table}.applicant_id")
            ->where(fn ($earlier) => $earlier
                ->whereColumn('prior.submitted_at', '<', "{$table}.submitted_at")
                ->orWhere(fn ($tie) => $tie
                    ->whereColumn('prior.submitted_at', '=', "{$table}.submitted_at")
                    ->whereColumn('prior.id', '<', "{$table}.id")))
            ->limit(1);
    }

    /**
     * Filter by endorsement group: 'preferred' (HR + manager), 'alternative'
     * (one side only), 'unvoted' (neither side).
     *
     * Uses a distinct-role subquery so two HR votes never count as preferred.
     */
    public function endorsementGroup(Builder $query, mixed $group): Builder
    {
        if (! in_array($group, ['preferred', 'alternative', 'unvoted'], true)) {
            return $query;
        }

        $endorsementCount = \App\Models\RecruitmentApplicationEndorsement::query()
            ->selectRaw('count(distinct voter_role)')
            ->whereColumn('application_id', $query->qualifyColumn('id'));

        return match ($group) {
            'preferred' => $query->whereRaw('('.$endorsementCount->toSql().') >= 2', $endorsementCount->getBindings()),
            'alternative' => $query->whereRaw('('.$endorsementCount->toSql().') = 1', $endorsementCount->getBindings()),
            'unvoted' => $query->whereRaw('('.$endorsementCount->toSql().') = 0', $endorsementCount->getBindings()),
        };
    }

    // --------------------------------------------
    // Internals
    // --------------------------------------------

    /** @param list<int> $cityIds */
    private function campaignsInCities(Builder $query, array $cityIds): Builder
    {
        return $query->whereHas('vacancy.createdFromRequest', fn (Builder $request) => $request->whereIn('scope_city_id', $cityIds));
    }

    private function cvFiles(Builder $query): QueryBuilder
    {
        return DB::table('recruitment_applicant_files')
            ->selectRaw('1')
            ->whereColumn('recruitment_applicant_files.application_id', $query->qualifyColumn('id'))
            ->where('recruitment_applicant_files.file_type', RecruitmentApplicantFile::TYPE_CV);
    }

    private function activeEvaluations(Builder $query): QueryBuilder
    {
        return DB::table('recruitment_interview_evaluations as evaluations')
            ->join('recruitment_interviews as evaluation_interviews', 'evaluation_interviews.id', '=', 'evaluations.interview_id')
            ->selectRaw('1')
            ->whereColumn('evaluation_interviews.application_id', $query->qualifyColumn('id'))
            ->whereNull('evaluations.withdrawn_at');
    }

    /** @return array<int, int> positive integer ids, de-duplicated and capped */
    private function ids(mixed $value): array
    {
        $ids = [];

        foreach ((array) $value as $id) {
            if (is_scalar($id) && ($int = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) !== false) {
                $ids[$int] = $int;
            }
        }

        return array_slice(array_values($ids), 0, self::MAX_IDS);
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (Throwable) {
            return null;
        }

        // createFromFormat() rolls 2026-13-45 over into 2027; refuse it instead.
        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
