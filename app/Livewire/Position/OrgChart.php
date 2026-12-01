<?php

namespace App\Livewire\Position;

use App\Models\Center;
use App\Models\City;
use App\Models\Department;
use App\Models\JobLevel;
use App\Models\MailList;
use App\Models\Position;
use App\Models\Program;
use App\Support\DirectoryAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;

class OrgChart extends Component
{
    /** Filter keys that, when changed, require the tree to be rebuilt. */
    private const TREE_FILTERS = [
        'city_id', 'program_id', 'center_id', 'department_id',
        'job_level_id', 'focus_manager_id', 'manager_type', 'critical_only',
    ];

    /** The main "parent" city (Syria) that scopes the whole org. */
    private const MAIN_CITY_ID = 1;

    /**
     * Job-level grade shared by the chief executive and the deputies. The top of
     * the chart is grouped by *grade* rather than by the stored reporting line, so
     * an executive parented into a branch still reads at their real rank.
     */
    private const EXECUTIVE_GRADE = 1;

    /**
     * Title fragments that split the deputy tier (level 2) off from the chief
     * executive. Matched against the raw title columns so the tier is stable
     * whichever locale is active.
     */
    private const DEPUTY_TITLES = ['deputy', 'نائب'];

    /** @var Collection<int, City> */
    public $cities;

    /** @var Collection<int, Program> */
    public $programs;

    /** @var Collection<int, Center> */
    public $centers;

    /** @var Collection<int, Department> */
    public $departments;

    /** @var Collection<int, JobLevel> */
    public $jobLevels;

    /** Flat manager list for the "focus on a manager" filter. */
    public Collection $managers;

    public array $stats = [
        'positions' => 0,
        'employees' => 0,
        'vacancies' => 0,
        'managers' => 0,
    ];

    // ---- Filters --------------------------------------------------------
    public ?int $city_id = null;

    public ?int $program_id = null;

    public ?int $center_id = null;

    public ?int $department_id = null;

    public ?int $job_level_id = null;

    /** Keep only critical positions (meeting 19/11, track 6). */
    public bool $critical_only = false;

    /** Re-root the chart on a specific manager's subtree. */
    public ?int $focus_manager_id = null;

    /**
     * Active structural reporting line. Locked to "direct": the technical-manager
     * line is retired from the UI, but the tree code still supports "tech".
     */
    #[Locked]
    public string $manager_type = 'direct';

    /**
     * Whether unfilled positions are drawn. Turning this off hides vacant *leaves*
     * only — a vacancy that manages a team stays, because dropping it would take
     * its whole branch off the chart with it.
     */
    public bool $showVacancies = true;

    // ---- View options ---------------------------------------------------
    /** Active page view: "chart" (tree) or "directory" (employee list). */
    public string $view = 'chart';

    /** "comfortable" or "compact" — compact maximises cards on screen. */
    public string $density = 'comfortable';

    public int $managersCount = 0;

    /**
     * The built chart tree. Protected (not a Livewire public property) so the
     * Eloquent models — with their *filtered* eager-loaded team relations — are
     * never serialized/rehydrated between requests. Rehydration re-fetches models
     * fresh and drops the constrained eager loads, which would make collapsing /
     * zooming lazy-load every report unfiltered. Instead it is rebuilt once per
     * request in render().
     */
    protected array $tree = [];

    /** Whether the tree has already been built during the current request. */
    protected bool $treeBuilt = false;

    public function mount(): void
    {
        $this->managers = collect();
        $this->loadLookups();
        $this->refreshTree();
    }

    // -------------------------------------------------------------------
    // Interaction
    // -------------------------------------------------------------------

    public function toggleDensity(): void
    {
        $this->density = $this->density === 'compact' ? 'comfortable' : 'compact';
    }

    public function toggleVacancies(): void
    {
        $this->showVacancies = ! $this->showVacancies;
        $this->refreshTree();
    }

    public function resetFilters(): void
    {
        $this->reset([
            'city_id', 'program_id', 'center_id',
            'department_id', 'job_level_id', 'focus_manager_id', 'critical_only',
        ]);
        $this->manager_type = 'direct';
        $this->loadLookups();
        $this->refreshTree();
    }

    public function updated(string $property): void
    {
        if ($property === 'city_id') {
            $this->updateCityOptions();
        }

        if ($property === 'program_id') {
            $this->updateProgramOptions();
        }

        if (in_array($property, ['city_id', 'program_id', 'manager_type'], true)) {
            // The focus list depends on city/program/line; reset a focus that no
            // longer appears so we never re-root on a hidden manager.
            $this->refreshManagerOptions();

            if ($this->focus_manager_id && ! $this->managers->contains('id', $this->focus_manager_id)) {
                $this->focus_manager_id = null;
            }
        }

        if (in_array($property, self::TREE_FILTERS, true)) {
            $this->refreshTree();
        }
    }

    /**
     * The tag marks where the organization is exposed, so only those who may open
     * the replacements panel (HR, general manager, administrators) see it or filter by it.
     */
    public function canSeeCritical(): bool
    {
        return auth()->user()?->hasActivePermission('positions.view-replacements') ?? false;
    }

    /** Count of filters currently narrowing the chart (drives the UI badge). */
    public function getActiveFilterCountProperty(): int
    {
        return collect([
            $this->city_id, $this->program_id, $this->center_id,
            $this->department_id, $this->job_level_id, $this->focus_manager_id, $this->critical_only,
        ])->filter()->count();
    }

    public function render()
    {
        // Actions that don't change a tree filter (density…) skip
        // refreshTree(); rebuild here so the view always renders a freshly filtered
        // tree rather than a rehydrated, unfiltered one.
        if (! $this->treeBuilt) {
            $this->refreshTree();
        }

        // The focus list comes back from the snapshot without its holders;
        // reload them under the same Directory rule rather than letting the
        // view lazy-load every holder unfiltered.
        if ($this->managers instanceof EloquentCollection) {
            $this->managers->loadMissing(['activeContracts' => DirectoryAccess::holders(auth()->user()), 'jobLevel']);
        }

        // "Email a list": every list can be chosen; the ones for the place / project / department
        // filtered come first. Any other filter (a center, a level, a manager) narrows the chart
        // past what such a list holds, so then nothing is suggested. (Search is on the client now
        // and only highlights; it hides nobody.)
        $narrowed = $this->center_id || $this->job_level_id || $this->critical_only || $this->focus_manager_id;
        $filterList = $narrowed ? collect() : MailList::suggestionsFor($this->city_id, $this->program_id, $this->department_id);

        return view('livewire.position.org-chart', [
            'tree' => $this->tree,
            'payload' => $this->chartPayload(),
            'filterList' => $filterList,
        ]);
    }

    // -------------------------------------------------------------------
    // Client payload
    // -------------------------------------------------------------------

    /**
     * The built tree as nested, JSON-able nodes for the client-side layout
     * (resources/js/org-chart). Same positions, holders and filters as the
     * tree above; the first root carries the deputy row and the managerial
     * row as its children, any further root sits beside them.
     *
     * @return array<string, mixed>|null Null when the chart has nothing to draw.
     */
    public function chartPayload(): ?array
    {
        $roots = collect($this->tree['root'] ?? []);

        if ($roots->isEmpty()) {
            return null;
        }

        $teamRelation = $this->manager_type.'Team';
        $seen = [];
        // Sent only to those who may see the tag: the others never receive the flag.
        $showCritical = $this->canSeeCritical();

        $node = function (Position $position) use (&$node, $teamRelation, &$seen, $showCritical): array {
            $seen[$position->id] = true;

            $holders = $position->activeContracts
                ->filter(fn ($contract) => $contract->employee)
                ->map(fn ($contract) => [
                    'employeeId' => $contract->employee->id,
                    'name' => $contract->employee->name,
                    'avatar' => $contract->employee->avatar_url,
                    'isService' => $contract->isServiceAgreement(),
                    'isBoard' => (bool) $contract->employee->is_board_member,
                ])
                ->values()
                ->all();

            $team = $position->relationLoaded($teamRelation)
                ? $position->getRelation($teamRelation)->filter(fn (Position $child) => $child->is_active && ! isset($seen[$child->id]))
                : collect();

            // Branches first, then leaves: the layout packs the leaves into a grid.
            $children = $team
                ->sortBy(fn (Position $child) => $child->getRelation($teamRelation)->isEmpty() ? 1 : 0)
                ->map(fn (Position $child) => $node($child))
                ->values()
                ->all();

            return [
                'id' => 'p'.$position->id,
                'positionId' => $position->id,
                'title' => $position->title,
                'programName' => $position->program?->name,
                'cityName' => $position->city?->name ?? $position->center?->city?->name,
                'department' => $position->department?->name,
                'directReports' => Position::headcount($team),
                'hasTeam' => $children !== [],
                'holders' => $holders,
                'vacancies' => max(0, $position->max_emp - count($holders)),
                'isCritical' => $showCritical && (bool) $position->is_critical,
                'children' => $children,
            ];
        };

        $top = $roots->map(fn (Position $root) => $node($root))->values();
        $lower = collect($this->tree['deputies'] ?? [])->concat($this->tree['managers'] ?? [])
            ->reject(fn (Position $position) => isset($seen[$position->id]))
            ->map(fn (Position $position) => $node($position))
            ->values();

        $primary = $top->first();
        $primary['children'] = [...$top->slice(1)->all(), ...$lower->all()];
        $primary['hasTeam'] = $primary['children'] !== [];
        $primary['directReports'] = collect($primary['children'])
            ->sum(fn (array $child) => count($child['holders']));

        return $primary;
    }

    // -------------------------------------------------------------------
    // Lookups
    // -------------------------------------------------------------------

    private function loadLookups(): void
    {
        $this->cities = City::where('is_active', true)->orderBy(transColumn('name'))->get();
        $this->programs = Program::where('is_active', true)->orderBy('name')->get();
        $this->centers = Center::where('is_active', true)->orderBy(transColumn('name'))->get();
        $this->departments = Department::orderBy('name')->get();
        $this->jobLevels = JobLevel::orderBy('grade')->get();
        $this->refreshManagerOptions();
    }

    /** Managers available to focus on, scoped by the active reporting line. */
    private function refreshManagerOptions(): void
    {
        $this->managers = Position::query()
            ->visible()
            ->managersOnly($this->manager_type)
            ->whereHas('activeContracts')
            ->when($this->cityFilterIds(), fn (Builder $q, array $ids) => $q->whereIn('city_id', $ids))
            ->when($this->program_id, fn (Builder $q) => $q->where('program_id', $this->program_id))
            ->with(['activeContracts' => DirectoryAccess::holders(auth()->user()), 'jobLevel'])
            ->orderByGrade()
            ->get();
    }

    /**
     * Position::cardRelations(), with each card's holders limited to the
     * people the viewer may see at the Directory tier (access-policy.md
     * A2D-Q3): a former employee still sitting on a running contract is not
     * drawn for staff, and the seat reads as vacant. No city scoping: every
     * role sees every active colleague here (DEC-01, A2D-Q4).
     *
     * @return array<int|string, mixed>
     */
    private function cardRelations(): array
    {
        return [
            ...Position::cardRelations($this->manager_type),
            'activeContracts' => DirectoryAccess::holders(auth()->user()),
        ];
    }

    private function updateCityOptions(): void
    {
        if ($this->city_id === 1 || $this->city_id === null) {
            $this->centers = Center::where('is_active', true)->orderBy(transColumn('name'))->get();
            $this->programs = Program::where('is_active', true)->orderBy('name')->get();
        } else {
            $this->centers = Center::where('is_active', true)
                ->where('city_id', $this->city_id)
                ->orderBy(transColumn('name'))
                ->get();
            $this->programs = Program::where('is_active', true)
                ->whereHas('positions', fn (Builder $query) => $query->where('city_id', $this->city_id))
                ->orderBy('name')
                ->get();
        }

        $this->center_id = null;
        $this->program_id = null;
    }

    private function updateProgramOptions(): void
    {
        if ($this->program_id === 1 || $this->program_id === null) {
            $this->centers = Center::where('is_active', true)->orderBy(transColumn('name'))->get();
        } else {
            $this->centers = Center::where('is_active', true)
                ->whereHas('positions', fn (Builder $query) => $query->where('program_id', $this->program_id))
                ->orderBy(transColumn('name'))
                ->get();
        }

        $this->center_id = null;
    }

    // -------------------------------------------------------------------
    // Tree building
    // -------------------------------------------------------------------

    private function refreshTree(): void
    {
        $this->tree = $this->buildTree();
        $this->treeBuilt = true;
        $this->updateStats();
    }

    private function buildTree(): array
    {
        // The whole tree follows the active reporting line: switching to "tech"
        // re-roots on the tech-manager chain rather than grafting tech teams onto
        // the direct-manager skeleton.
        $managerColumn = $this->manager_type.'_manager_id';
        $teamRelation = $this->manager_type.'Team';
        $relations = $this->cardRelations();

        $rootPositions = $this->resolveRoots($managerColumn, $relations);

        if ($rootPositions->isEmpty()) {
            $this->managersCount = 0;

            return ['root' => collect(), 'deputies' => collect(), 'managers' => collect()];
        }

        $rootIds = $rootPositions->pluck('id');

        // Tier 2: the deputy executives, selected by grade + title and lifted out of
        // whatever branch they happen to be parented to, so the rank reads as one row
        // instead of scattering down the chart. They render as plain cards — their own
        // reports are not nested beneath them but promoted onto tier 3, where their
        // grade puts them. Focusing on a manager collapses this tier: the focused
        // manager IS the root and their team becomes the first level.
        $deputies = $this->focus_manager_id
            ? collect()
            : Position::query()
                ->visible()
                ->whereNotIn('id', $rootIds)
                ->whereHas('jobLevel', fn (Builder $query) => $query->where('grade', self::EXECUTIVE_GRADE))
                ->with($relations)
                ->orderBy('id')
                ->get()
                ->filter($this->isDeputy(...))
                ->values();

        // Tiers 1-2 combined. Excluded from the recursion below so a lifted deputy
        // never renders twice — once on their own row and once inside a branch.
        $topIds = $rootIds->concat($deputies->pluck('id'))->all();

        $teamLoader = function (Relation $query) use (&$teamLoader, $teamRelation, $relations, $topIds): void {
            $this->applyFilters($query)
                ->whereNotIn('id', $topIds)
                ->orderByGrade()
                ->with([...$relations, $teamRelation => $teamLoader]);
        };

        // Tier 3: the managerial row, sourced from the children of tiers 1 *and* 2.
        // Reading from the root alone is what used to crop a position parented to a
        // deputy — the Senior Financial Manager hangs off the Deputy CEO — silently
        // taking its whole sub-tree off the chart with it. Grade drives the split
        // from here: the view keeps managerial grades on this row and pools the
        // operational grades into tier 4, and every sub-tree expands as before.
        //
        // They flow through the same applyFilters() as the recursion so every tier
        // obeys one rule; the root always stays visible and the filters only prune
        // the branches below it.
        $managers = Position::query()
            ->whereIn($managerColumn, $topIds)
            ->whereNotIn('id', $topIds)
            ->tap(fn (Builder $query) => $this->applyFilters($query))
            ->orderByGrade()
            ->with([...$relations, $teamRelation => $teamLoader])
            ->get();

        $this->managersCount = $managers->count();

        return [
            'root' => $rootPositions,
            'deputies' => $deputies,
            'managers' => $managers,
        ];
    }

    /**
     * Does this executive belong on the deputy row rather than beside the chief
     * executive? Matched on the raw title columns rather than the locale accessor
     * so the tier does not shift between EN and AR.
     */
    private function isDeputy(Position $position): bool
    {
        $title = mb_strtolower($position->title_en.' '.$position->title_ar);

        foreach (self::DEPUTY_TITLES as $needle) {
            if (str_contains($title, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function resolveRoots(string $managerColumn, array $relations): Collection
    {
        // A focused manager becomes the single source of truth for the root.
        if ($this->focus_manager_id) {
            return Position::query()
                ->visible()
                ->whereKey($this->focus_manager_id)
                ->with($relations)
                ->get();
        }

        // Deputies are rejected here so they fall through to tier 2 rather than
        // sharing the level 1 row — the Deputy CEO carries no manager of their own
        // and would otherwise qualify as a root. Same reason on the tech line, where
        // most executives have no tech manager: rejecting only the deputies keeps
        // that row populated without dropping the other roots, and their branches,
        // off the chart entirely.
        $roots = Position::query()
            ->visible()
            ->whereNull($managerColumn)
            ->whereHas('jobLevel', fn (Builder $query) => $query->where('grade', self::EXECUTIVE_GRADE))
            ->with($relations)
            ->orderByGrade()
            ->orderBy('id')
            ->get()
            ->reject($this->isDeputy(...))
            ->values();

        if ($roots->isNotEmpty()) {
            return $roots;
        }

        return Position::query()
            ->visible()
            ->whereNull($managerColumn)
            ->with($relations)
            ->orderByGrade()
            ->limit(1)
            ->get();
    }

    /**
     * City ids the chart should keep when a city filter is active. Filtering on
     * a branch city (e.g. Latakia) still keeps the main city (Syria) so the
     * HQ/parent positions stay visible and the tree remains connected.
     *
     * @return list<int>|null Null when no city filter is active.
     */
    private function cityFilterIds(): ?array
    {
        if (! $this->city_id) {
            return null;
        }

        return array_values(array_unique([self::MAIN_CITY_ID, $this->city_id]));
    }

    private function applyFilters(Builder|Relation $query): Builder|Relation
    {
        return $query
            ->visible()
            ->whereNotNull($this->manager_type.'_manager_id')
            // Hiding vacancies keeps the ones that lead a team: removing a vacant
            // manager would orphan its reports and silently drop the whole branch.
            // The child check is deliberately unqualified — inside a self-referencing
            // whereHas Laravel aliases the table, so visible() would resolve its
            // qualified columns against the outer query instead.
            ->when(! $this->showVacancies, fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner
                    ->whereHas('activeContracts')
                    ->orWhereHas($this->manager_type.'Team', fn (Builder $team) => $team->where('is_active', true)),
            ))
            ->when($this->cityFilterIds(), fn (Builder $query, array $ids) => $query->whereIn('city_id', $ids))
            ->when($this->program_id, fn (Builder $query) => $query->where('program_id', $this->program_id))
            ->when($this->center_id, fn (Builder $query) => $query->where('center_id', $this->center_id))
            ->when($this->department_id, fn (Builder $query) => $query->where('department_id', $this->department_id))
            ->when($this->job_level_id, fn (Builder $query) => $query->where('job_level_id', $this->job_level_id))
            ->when($this->critical_only && $this->canSeeCritical(), fn (Builder $query) => $query->where('is_critical', true));
    }

    private function updateStats(): void
    {
        $positions = collect($this->tree['root'])
            ->concat($this->tree['deputies'])
            ->concat($this->tree['managers']);
        $teamRelation = $this->manager_type.'Team';

        $walk = function ($items) use (&$walk, &$positions, $teamRelation): void {
            foreach ($items as $position) {
                $children = $position->getRelation($teamRelation);
                $positions->push(...$children);
                $walk($children);
            }
        };

        // Only tier 3 carries loaded team relations; tiers 1 and 2 are flat rows.
        $walk($this->tree['managers']);

        $positions = $positions->unique('id')->values();
        $employees = $positions->sum(fn (Position $position) => $position->activeContracts->count());
        $vacancies = $positions->sum(
            fn (Position $position) => max(0, $position->max_emp - $position->activeContracts->count()),
        );

        $this->stats = [
            'positions' => $employees + $vacancies,
            'employees' => $employees,
            'vacancies' => $vacancies,
            'managers' => $this->managersCount,
        ];
    }
}
