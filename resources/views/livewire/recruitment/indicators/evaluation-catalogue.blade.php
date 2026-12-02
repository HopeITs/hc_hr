<div class="mx-auto max-w-6xl space-y-4 p-4 sm:p-6">
    <x-page-header :title="__('recruitment-evaluation-indicators.catalogue')" />
    @if (session('catalogueSaved'))
        <p role="status">{{ session('catalogueSaved') }}</p>
    @endif
    <x-card>
        <form wire:submit="save" class="grid gap-4 sm:grid-cols-2">
            @foreach (['labelEn', 'labelAr', 'sortOrder'] as $field)
                <div>
                    <x-forms.input-label :for="$field" :value="__('recruitment-evaluation-indicators.'.$field)" required />
                    <input id="{{ $field }}" wire:model="{{ $field }}" type="{{ $field === 'sortOrder' ? 'number' : 'text' }}" class="w-full rounded-control border border-line bg-card p-2" required>
                    <x-forms.input-error :field="$field" :input-id="$field" />
                </div>
            @endforeach
            @if ($editingId === null)
                <div>
                    <x-forms.input-label for="scope" :value="__('recruitment-evaluation-indicators.scope')" required />
                    <select id="scope" wire:model.live="scope" class="w-full rounded-control border border-line bg-card p-2">
                        @foreach (\App\Models\RecruitmentEvaluationIndicator::SCOPES as $option)
                            <option value="{{ $option }}">{{ __('recruitment-evaluation-indicators.scopes.'.$option) }}</option>
                        @endforeach
                    </select>
                    <x-forms.input-error field="scope" input-id="scope" />
                </div>
                @if ($scope === 'programme')
                    <div>
                        <x-forms.input-label for="programId" :value="__('recruitment-evaluation-indicators.scopes.programme')" required />
                        <select id="programId" wire:model="programId" class="w-full rounded-control border border-line bg-card p-2">
                            <option value=""></option>
                            @foreach ($programmes as $programme)
                                <option value="{{ $programme->id }}">{{ $programme->name }}</option>
                            @endforeach
                        </select>
                        <x-forms.input-error field="programId" input-id="programId" />
                    </div>
                @endif
            @endif
            <label class="flex items-center gap-2"><input type="checkbox" wire:model="active"> {{ __('recruitment-evaluation-indicators.active') }}</label>
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <x-button type="submit">{{ __('recruitment-evaluation-indicators.save') }}</x-button>
                @if ($editingId !== null)
                    <x-button type="button" variant="outline" wire:click="startNew">{{ __('recruitment-evaluation-indicators.new') }}</x-button>
                @endif
            </div>
        </form>
    </x-card>
    <x-card>
        <ul class="divide-y divide-line-soft">
            @foreach ($indicators as $indicator)
                <li wire:key="catalogue-{{ $indicator->id }}" class="flex flex-wrap items-center justify-between gap-2 py-2">
                    <div>
                        <span class="font-medium">{{ $indicator->label() }}</span>
                        <span class="text-sm text-ink-2">{{ __('recruitment-evaluation-indicators.scopes.'.$indicator->scope) }} {{ $indicator->program?->name }} · {{ $indicator->sort_order }}</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <x-status :tone="$indicator->is_active ? 'done' : 'stop'" :label="__('recruitment-evaluation-indicators.'.($indicator->is_active ? 'active' : 'inactive'))" />
                        <x-button type="button" variant="outline" wire:click="edit({{ $indicator->id }})">{{ __('recruitment-evaluation-indicators.edit') }}</x-button>
                    </div>
                </li>
            @endforeach
        </ul>
    </x-card>
</div>
