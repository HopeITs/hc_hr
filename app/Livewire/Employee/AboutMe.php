<?php

namespace App\Livewire\Employee;

use App\Livewire\Concerns\WithFeedback;
use App\Models\Employee;
use App\Models\Interest;
use App\Models\User;
use App\Services\AboutMe\AboutMeMatchNotifier;
use App\Services\AboutMe\InterestMatches;
use App\Services\AboutMe\InterestSync;
use App\Services\ProfileEditNotifier;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "About me" on a profile: a personal space for a few lines about oneself,
 * what to ask them about, and interests and hobbies.
 *
 * Only the person edits it. Colleagues see it when the person shares it
 * (employees.about_shared); HR who may update the record always see it, and
 * the person always does. Interests are shared tags, so the page can say
 * "you both like chess" and who else does. Sharing starts off.
 */
class AboutMe extends Component
{
    use WithFeedback;

    #[Locked]
    public int $employeeId;

    public bool $editing = false;

    public string $aboutMe = '';

    public string $askMeAbout = '';

    public string $funFact = '';

    /** @var array<int, string> */
    public array $tags = [];

    public string $newTag = '';

    public bool $shared = false;

    public bool $notifyMatches = false;

    public function mount(Employee $employee): void
    {
        $this->employeeId = $employee->id;
    }

    public function edit(): void
    {
        $employee = $this->employee();
        abort_unless($this->isSelf($employee), 403);

        $this->aboutMe = (string) $employee->about_me;
        $this->askMeAbout = (string) $employee->ask_me_about;
        $this->funFact = (string) $employee->fun_fact;
        $this->tags = $employee->interestTags->map->label->all();
        $this->shared = (bool) $employee->about_shared;
        $this->notifyMatches = (bool) $employee->about_notify_matches;
        $this->newTag = '';
        $this->resetValidation();
        $this->editing = true;
    }

    public function cancel(): void
    {
        $this->editing = false;
    }

    public function addTag(): void
    {
        $label = trim(preg_replace('/\s+/u', ' ', $this->newTag) ?? '');
        $this->newTag = '';

        if ($label === '') {
            return;
        }

        $this->resetErrorBag('newTag');

        if (mb_strlen($label) > InterestSync::MAX_LABEL) {
            $this->addError('newTag', __('about-me.errors.too-long', ['max' => InterestSync::MAX_LABEL]));

            return;
        }

        $this->pushTag($label);
    }

    public function removeTag(int $index): void
    {
        unset($this->tags[$index]);
        $this->tags = array_values($this->tags);
    }

    /** A suggestion chip: add it, or take it off when it is already there. */
    public function toggleSuggestion(int $interestId): void
    {
        $interest = Interest::query()->where('is_suggested', true)->find($interestId);

        if (! $interest) {
            return;
        }

        $key = Interest::normalize($interest->label);
        $position = collect($this->tags)->search(fn (string $tag): bool => Interest::normalize($tag) === $key);

        if ($position !== false) {
            $this->removeTag((int) $position);

            return;
        }

        $this->pushTag($interest->label);
    }

    public function save(InterestSync $sync, AboutMeMatchNotifier $notifier): void
    {
        $employee = $this->employee();
        abort_unless($this->isSelf($employee), 403);

        $data = $this->validate([
            'aboutMe' => ['nullable', 'string', 'max:600'],
            'askMeAbout' => ['nullable', 'string', 'max:200'],
            'funFact' => ['nullable', 'string', 'max:200'],
            'shared' => ['boolean'],
            'notifyMatches' => ['boolean'],
        ]);

        $before = [
            'about_me' => (string) $employee->about_me,
            'ask_me_about' => (string) $employee->ask_me_about,
            'fun_fact' => (string) $employee->fun_fact,
            'about_shared' => $employee->about_shared ? 'on' : 'off',
            'interests' => $employee->interestTags->sortBy('id')->map->label->implode(', '),
        ];

        $employee->forceFill([
            'about_me' => trim((string) $data['aboutMe']) ?: null,
            'ask_me_about' => trim((string) $data['askMeAbout']) ?: null,
            'fun_fact' => trim((string) $data['funFact']) ?: null,
            'about_shared' => (bool) $data['shared'],
            'about_notify_matches' => (bool) $data['notifyMatches'],
        ])->save();

        $added = $sync->set($employee, $this->tags);

        // The employee's own edit is reported to HR of their city, like the other profile sections.
        $employee->load('interestTags');
        $after = [
            'about_me' => (string) $employee->about_me,
            'ask_me_about' => (string) $employee->ask_me_about,
            'fun_fact' => (string) $employee->fun_fact,
            'about_shared' => $employee->about_shared ? 'on' : 'off',
            'interests' => $employee->interestTags->sortBy('id')->map->label->implode(', '),
        ];
        $changes = [];

        foreach ($after as $column => $value) {
            if ($value !== $before[$column]) {
                $changes[$column] = [$before[$column], $value];
            }
        }

        app(ProfileEditNotifier::class)->fieldsChanged(Auth::user(), $employee, $changes);

        // Newly shared counts as everything being new; otherwise only what was added.
        if ($before['about_shared'] === 'off' && $employee->about_shared) {
            $added = $employee->interestTags()->get();
        }

        $notifier->added($employee, $added);

        $this->editing = false;
        $this->toast(__('about-me.saved'));
    }

    public function render()
    {
        $employee = $this->employee();
        $isSelf = $this->isSelf($employee);
        $canSee = $isSelf || $employee->about_shared || $this->isHr($employee);
        $matches = app(InterestMatches::class);
        $viewer = Auth::user()?->profile;

        $interests = $canSee ? $employee->interestTags->sortBy('id')->values() : collect();
        $inCommon = $canSee && ! $isSelf && $viewer instanceof Employee ? $matches->inCommon($viewer, $employee)->pluck('id')->all() : [];
        $colleagues = $canSee && $isSelf && ! $this->editing
            ? $matches->colleaguesFor($employee, $interests->pluck('id'), 6)
            : collect();

        return view('livewire.employee.about-me', [
            'employee' => $employee,
            'isSelf' => $isSelf,
            'canSee' => $canSee,
            'interests' => $interests,
            'inCommon' => $inCommon,
            'colleagues' => $colleagues,
            'hidden' => ! $employee->about_shared && ! $isSelf,
            'suggestions' => $this->editing
                ? Interest::query()->where('is_suggested', true)->orderBy('id')->get()
                : collect(),
            'isEmpty' => ! $employee->about_me && ! $employee->ask_me_about && ! $employee->fun_fact && $interests->isEmpty(),
        ]);
    }

    private function employee(): Employee
    {
        return Employee::query()->with('interestTags')->findOrFail($this->employeeId);
    }

    private function isSelf(Employee $employee): bool
    {
        return Auth::user()?->employee_id === $employee->id;
    }

    /** HR who maintain the record may read the space even when it is not shared. */
    private function isHr(Employee $employee): bool
    {
        $user = Auth::user();

        return $user instanceof User && Gate::forUser($user)->allows('update', $employee);
    }

    private function pushTag(string $label): void
    {
        $key = Interest::normalize($label);

        if ($key === '' || collect($this->tags)->contains(fn (string $tag): bool => Interest::normalize($tag) === $key)) {
            return;
        }

        if (count($this->tags) >= InterestSync::MAX_PER_PERSON) {
            $this->addError('newTag', __('about-me.errors.too-many', ['max' => InterestSync::MAX_PER_PERSON]));

            return;
        }

        $this->tags[] = $label;
    }
}
