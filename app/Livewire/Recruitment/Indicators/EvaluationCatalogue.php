<?php

namespace App\Livewire\Recruitment\Indicators;

use App\Models\Program;
use App\Models\RecruitmentEvaluationIndicator;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

class EvaluationCatalogue extends Component
{
    #[Locked]
    public ?int $editingId = null;

    public string $labelEn = '';

    public string $labelAr = '';

    public string $scope = 'general';

    public ?int $programId = null;

    public int $sortOrder = 0;

    public bool $active = true;

    public function edit(int $id): void
    {
        $this->authorizeManage();
        $indicator = RecruitmentEvaluationIndicator::query()->findOrFail($id);
        $this->resetErrorBag();
        $this->editingId = $indicator->id;
        $this->labelEn = $indicator->label_en;
        $this->labelAr = $indicator->label_ar;
        $this->scope = $indicator->scope;
        $this->programId = $indicator->program_id;
        $this->sortOrder = $indicator->sort_order;
        $this->active = $indicator->is_active;
    }

    public function startNew(): void
    {
        $this->authorizeManage();
        $this->reset('editingId', 'labelEn', 'labelAr', 'scope', 'programId', 'sortOrder', 'active');
        $this->resetErrorBag();
    }

    public function save(ActivityLogger $activity): void
    {
        $this->authorizeManage();
        $this->labelEn = trim($this->labelEn);
        $this->labelAr = trim($this->labelAr);

        $rules = [
            'labelEn' => ['required', 'string', 'max:255'],
            'labelAr' => ['required', 'string', 'max:255'],
            'sortOrder' => ['required', 'integer', 'between:0,1000000'],
            'active' => ['required', 'boolean'],
        ];

        if ($this->editingId === null) {
            $rules['scope'] = ['required', Rule::in(RecruitmentEvaluationIndicator::SCOPES)];
            $rules['programId'] = ['exclude_unless:scope,programme', 'required', 'integer', 'exists:programs,id'];
        }

        $validated = $this->validate($rules);

        DB::transaction(function () use ($validated, $activity): void {
            $indicator = $this->editingId === null
                ? new RecruitmentEvaluationIndicator([
                    'key' => (string) Str::uuid(),
                    'scope' => $validated['scope'],
                    'program_id' => $validated['programId'] ?? null,
                ])
                : RecruitmentEvaluationIndicator::query()->lockForUpdate()->findOrFail($this->editingId);

            $indicator->fill([
                'label_en' => $validated['labelEn'],
                'label_ar' => $validated['labelAr'],
                'sort_order' => $validated['sortOrder'],
                'is_active' => $validated['active'],
            ]);

            $before = $indicator->exists ? $indicator->getRawOriginal() : [];
            $changes = $indicator->getDirty();
            if ($changes !== []) {
                $indicator->save();
                $activity->log('recruitment_evaluation_indicator.saved', subject: $indicator, causer: auth()->user(), properties: [
                    'before' => array_intersect_key($before, $changes),
                    'after' => $changes,
                ], logName: 'recruitment-evaluation-indicators');
            }
        });

        $this->startNew();
        session()->flash('catalogueSaved', __('recruitment-evaluation-indicators.saved'));
    }

    public function render(): View
    {
        $this->authorizeManage();

        return view('livewire.recruitment.indicators.evaluation-catalogue', [
            'indicators' => RecruitmentEvaluationIndicator::query()->with('program')->orderBy('sort_order')->orderBy('id')->get(),
            'programmes' => Program::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    private function authorizeManage(): void
    {
        abort_unless(auth()->user()?->hasActivePermission('recruitment-indicators.manage'), 403);
    }
}
