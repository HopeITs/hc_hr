<?php

namespace App\Livewire\Forms;

use App\Models\Center;
use App\Models\City;
use App\Models\Position;
use App\Services\OnboardingDeliveries;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Form;

class PositionForm extends Form
{
    public ?Position $position = null;

    public $department_id;

    public $job_level_id;

    public $program_id;

    public $tech_manager_id;

    public $direct_manager_id;

    public $center_id;

    public $city_id;

    public $title_en = '';

    public $title_ar = '';

    public $qualifications;

    public $max_emp;

    public $responsibilities;

    public $is_active = true;

    /** @var list<string> ids of the electronics items its holders are asked for at onboarding */
    public array $onboarding_electronics = [];

    /** A new position asks for every electronics item until someone unticks one. */
    public function startElectronics(): void
    {
        $this->onboarding_electronics = array_map('strval', app(OnboardingDeliveries::class)->electronicsFor($this->position));
    }

    public function setPosition(Position $position): void
    {
        $this->position = $position;
        $this->title_en = $position->title_en;
        $this->title_ar = $position->title_ar;
        $this->city_id = $position->city_id;
        $this->center_id = $position->center_id;
        $this->program_id = $position->program_id;
        $this->department_id = $position->department_id;
        $this->job_level_id = $position->job_level_id;
        $this->tech_manager_id = $position->tech_manager_id;
        $this->direct_manager_id = $position->direct_manager_id;
        $this->is_active = $position->is_active;
        $this->max_emp = $position->max_emp;
        $this->responsibilities = $position->responsibilities;
        $this->qualifications = $position->qualifications;
        $this->startElectronics();

    }

    public function store()
    {
        $this->normalizeNullableManagers();
        $this->validate();
        $this->authorizeScope();
        $electronics = $this->electronicsSelection();
        $this->position = Position::create([...$this->pull(), 'onboarding_electronics' => $electronics]);
        $this->reset();

    }

    public function update()
    {
        $this->normalizeNullableManagers();
        $this->validate();
        $this->authorizeScope();

        $this->position->update(
            [...$this->all(), 'onboarding_electronics' => $this->electronicsSelection()],
        );

        $this->reset();
    }

    public function statusToggle()
    {
        $this->program->update(
            [
                'is_active' => ! $this->position->is_active,
            ],
        );
    }

    /** The fields' names in the page's language, for the validation messages. */
    public function validationAttributes(): array
    {
        return [
            'title_en' => __('general.title').' (EN)',
            'title_ar' => __('general.title').' (AR)',
            'program_id' => trans_choice('general.program', 1),
            'center_id' => trans_choice('general.center', 1),
            'city_id' => trans_choice('general.city', 1),
            'tech_manager_id' => __('general.tech-manager'),
            'direct_manager_id' => __('general.direct-manager'),
            'job_level_id' => trans_choice('general.job-level', 1),
            'department_id' => trans_choice('general.department', 1),
            'qualifications' => __('general.qualifications'),
            'responsibilities' => __('general.responsibilities'),
            'max_emp' => __('general.max'),
            'onboarding_electronics' => __('general.onboarding-electronics'),
            'onboarding_electronics.*' => __('general.onboarding-electronics'),
        ];
    }

    protected function rules()
    {
        return [
            'title_en' => ['nullable', 'min:3', 'max:255'],
            'title_ar' => ['nullable', 'min:3', 'max:255'],
            'program_id' => 'required|exists:programs,id',
            'center_id' => 'nullable|exists:centers,id',
            'city_id' => 'required|exists:cities,id',
            'tech_manager_id' => 'nullable|exists:positions,id',
            'direct_manager_id' => 'nullable|exists:positions,id',
            'job_level_id' => 'required|exists:job_levels,id',
            'department_id' => 'required|exists:departments,id',
            'qualifications' => 'required|string',
            'responsibilities' => 'required|string',
            'max_emp' => 'required|integer|min:1',
            'onboarding_electronics' => 'array',
            'onboarding_electronics.*' => 'integer|exists:checklist_items,id',

        ];
    }

    /** Null when every item is ticked, so an item added to the list later is asked for too. */
    private function electronicsSelection(): ?array
    {
        return app(OnboardingDeliveries::class)->electronicsSelection($this->onboarding_electronics);
    }

    private function normalizeNullableManagers(): void
    {
        // An empty <select> submits '' — coerce to null so "online" positions
        // (no center) and unset managers store/validate as null, not ''.
        $this->tech_manager_id = blank($this->tech_manager_id) ? null : $this->tech_manager_id;
        $this->direct_manager_id = blank($this->direct_manager_id) ? null : $this->direct_manager_id;
        $this->center_id = blank($this->center_id) ? null : $this->center_id;
    }

    private function authorizeScope(): void
    {
        if ($this->position) {
            Gate::authorize('update', $this->position);
        } else {
            Gate::authorize('create', [Position::class, (int) $this->city_id]);
        }

        if (! auth()->user()?->canAccessCity((int) $this->city_id)) {
            throw ValidationException::withMessages([
                'city_id' => __('You may only manage positions in your active city.'),
            ]);
        }

        if ($this->center_id && ! $this->centerIsAllowedForCity()) {
            throw ValidationException::withMessages([
                'center_id' => __('The selected center must belong to the position city.'),
            ]);
        }

        // Managers can be cross-city: headquarters positions may directly or
        // technically manage branch positions, so rules() only validates that
        // the selected manager ids exist.
    }

    private function centerIsAllowedForCity(): bool
    {
        $query = Center::query()->whereKey($this->center_id);

        if (! City::isNational($this->city_id)) {
            $query->where(fn ($query) => $query
                ->where('city_id', $this->city_id)
                ->orWhereNull('city_id'));
        }

        return $query->exists();
    }
}
