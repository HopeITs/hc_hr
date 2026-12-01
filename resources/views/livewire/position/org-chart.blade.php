@php
    $compact = $density === 'compact';
    $isTech = $manager_type === 'tech';
    $chartLabels = [
        'service' => __('general.service-agreement-short'),
        'critical' => __('critical-positions.critical'),
        'vacant' => __('general.vacant-position'),
        'more' => __('general.show-more'),
        'collapse' => __('general.collapse'),
        'expand' => __('general.expand'),
        'reports' => __('general.direct-reports'),
        'viewProfile' => __('general.view-profile-of', ['name' => ':name']),
    ];
@endphp

<x-slot:title>
    {{ __('general.orgn-chart') }}
</x-slot:title>

<div class="pb-8 space-y-4"
     x-data="{
        filtersOpen: false,
        exporting: false,
        async exportChart(format) {
            const node = document.getElementById('org-chart-export')
            if (!node || this.exporting) return
            this.exporting = true
            try {
                const { toPng } = await import('https://esm.sh/html-to-image@1.11.11')
                const dataUrl = await toPng(node, { backgroundColor: getComputedStyle(document.documentElement).getPropertyValue('--color-card').trim() || '#ffffff', pixelRatio: 2, cacheBust: true })
                if (format === 'png') {
                    const a = document.createElement('a')
                    a.href = dataUrl; a.download = 'org-chart.png'; a.click()
                } else {
                    const { jsPDF } = await import('https://esm.sh/jspdf@2.5.1')
                    const img = new Image(); img.src = dataUrl
                    await new Promise(r => { img.onload = r })
                    const pdf = new jsPDF({ orientation: img.width >= img.height ? 'l' : 'p', unit: 'pt', format: [img.width, img.height] })
                    pdf.addImage(dataUrl, 'PNG', 0, 0, img.width, img.height)
                    pdf.save('org-chart.pdf')
                }
            } catch (e) {
                console.error('Org chart export failed', e)
            } finally {
                this.exporting = false
            }
        }
     }"
     x-on:keydown.escape.window="filtersOpen = false">

    <section class="isolate overflow-hidden bg-card border border-line-soft shadow-e1 rounded-surface">
        {{-- ---------- Header + stats ---------- --}}
        <div class="flex flex-col gap-4 px-4 pt-5 sm:px-6 lg:flex-row lg:items-end lg:justify-between">
            <div class="min-w-0">
                <h1 class="text-h1 font-extrabold text-ink">@lang('general.orgn-chart')</h1>
                <p class="mt-1 max-w-[64ch] text-small text-ink-2">@lang('general.org-chart-subtitle')</p>
            </div>

            <dl data-tour="org.stats" class="oc-stats">
                @foreach([
                    ['value' => $stats['positions'], 'label' => __('general.total-positions'), 'accent' => false],
                    ['value' => $stats['employees'], 'label' => __('general.filled-positions'), 'accent' => false],
                    ['value' => $stats['vacancies'], 'label' => __('general.vacant-positions'), 'accent' => true],
                    ['value' => $stats['managers'], 'label' => __('general.top-level-managers'), 'accent' => false],
                ] as $stat)
                    <div class="oc-stats__item">
                        <dd class="num text-h4 font-bold leading-none {{ $stat['accent'] && $stat['value'] > 0 ? 'text-primary' : 'text-ink' }}">{{ number_format($stat['value']) }}</dd>
                        <dt class="text-caption font-medium text-ink-2">{{ $stat['label'] }}</dt>
                    </div>
                @endforeach
            </dl>
        </div>

        {{-- ---------- View switcher ---------- --}}
        <div data-tour="org.views" class="flex items-center gap-1 px-4 pt-3 sm:px-6 border-b border-line-soft">
            @foreach(['chart' => 'chart-view', 'directory' => 'directory-view'] as $key => $label)
                <button type="button" wire:click="$set('view', '{{ $key }}')"
                        class="flex items-center gap-2 border-b-2 px-3 py-2 text-body font-semibold transition {{ $view === $key ? 'border-primary text-ink' : 'border-transparent text-ink-3 hover:text-ink' }}">
                    @if($key === 'chart')
                        <x-icons.code-fork class="size-4" />
                    @else
                        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 5h18M3 12h18M3 19h18"/></svg>
                    @endif
                    @lang('general.'.$label)
                </button>
            @endforeach
        </div>

        @if($view === 'directory')
            <livewire:position.directory />
        @else
        <div wire:key="org-chart-{{ $density }}-{{ md5(json_encode($payload)) }}"
             x-data="orgChart({ payload: @js($payload), rtl: document.documentElement.dir === 'rtl', density: @js($density), labels: @js($chartLabels) })">

            {{-- ---------- Toolbar ---------- --}}
            <div class="sticky top-0 z-20 flex flex-wrap items-center justify-between gap-2 border-b border-line-soft bg-card/95 px-4 py-2 backdrop-blur sm:px-6">
                <div class="flex flex-wrap items-center gap-2">
                    <div class="relative" data-tour="org.search">
                        <span class="pointer-events-none absolute inset-y-0 start-2.5 flex items-center text-ink-3">
                            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path stroke-linecap="round" d="m20 20-3-3"/></svg>
                        </span>
                        <input type="search" x-model="query" x-on:input="search()"
                               x-on:keydown.enter.prevent="goToMatch(matchIndex + 1)"
                               placeholder="{{ __('general.search-name-or-position') }}"
                               aria-label="{{ __('general.search-name-or-position') }}"
                               class="w-48 py-2 text-small font-medium border border-line-soft sm:w-56 rounded-surface bg-soft ps-8 pe-3 text-ink placeholder:text-ink-3 focus:bg-card" />
                    </div>
                    <div x-cloak x-show="query.trim() && started" class="flex items-center gap-1 text-small text-ink-2">
                        <button type="button" x-on:click="goToMatch(matchIndex - 1)" x-bind:disabled="!matches.length" aria-label="{{ __('general.previous') }}" class="oc-iconbtn"><svg class="size-4 rtl:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m15 6-6 6 6 6"/></svg></button>
                        <span class="num min-w-12 text-center" x-text="matches.length ? (matchIndex + 1) + ' / ' + matches.length : '0'"></span>
                        <button type="button" x-on:click="goToMatch(matchIndex + 1)" x-bind:disabled="!matches.length" aria-label="{{ __('general.next') }}" class="oc-iconbtn"><svg class="size-4 rtl:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m9 6 6 6-6 6"/></svg></button>
                    </div>

                    <x-button variant="outline" size="sm" :loading="false" x-on:click="filtersOpen = true" data-tour="org.filters" class="relative">
                        <x-icons.cog class="size-4" />
                        @lang('general.filters')
                        @if($this->activeFilterCount > 0)
                            <span class="flex size-5 items-center justify-center rounded-full bg-ink text-caption font-bold text-on-ink">{{ $this->activeFilterCount }}</span>
                        @endif
                    </x-button>

                    <x-mail-list-menu :suggested="$filterList" />

                    <button type="button" wire:click="toggleVacancies" data-tour="org.vacancies"
                            aria-pressed="{{ $showVacancies ? 'false' : 'true' }}"
                            @unless($showVacancies) title="{{ __('general.vacancies-kept-help') }}" @endunless
                            class="flex items-center gap-2 rounded-surface border px-3 py-1.5 text-small font-semibold transition {{ $showVacancies ? 'border-line bg-card text-ink hover:border-ink-2 hover:bg-hover' : 'border-ink bg-ink text-on-ink' }}">
                        {{ $showVacancies ? __('general.hide-vacancies') : __('general.show-vacancies') }}
                    </button>

                    <button type="button" wire:click="toggleDensity" class="hidden items-center gap-2 rounded-surface border border-line bg-card px-3 py-1.5 text-small font-semibold text-ink transition hover:border-ink-2 hover:bg-hover md:flex">
                        {{ $compact ? __('general.comfortable-view') : __('general.compact-view') }}
                    </button>
                </div>

                <div class="hidden flex-wrap items-center gap-2 md:flex" data-tour="org.controls">
                    <div class="flex items-center overflow-hidden border border-line-soft rounded-surface bg-soft">
                        <button type="button" x-on:click="zoomBy(1 / 1.2)" title="{{ __('general.zoom-out') }}" aria-label="{{ __('general.zoom-out') }}" class="flex items-center justify-center transition size-9 text-ink-2 hover:bg-card hover:text-ink"><span class="text-h4 font-bold" aria-hidden="true">−</span></button>
                        <span class="num min-w-12 border-x border-line-soft bg-card px-1 py-1.5 text-center text-small font-semibold text-ink" x-text="Math.round(scale * 100) + '%'"></span>
                        <button type="button" x-on:click="zoomBy(1.2)" title="{{ __('general.zoom-in') }}" aria-label="{{ __('general.zoom-in') }}" class="flex items-center justify-center transition size-9 text-ink-2 hover:bg-card hover:text-ink"><span class="text-h4 font-bold" aria-hidden="true">+</span></button>
                    </div>
                    <x-button variant="outline" size="sm" :loading="false" x-on:click="fit()">@lang('general.fit-to-screen')</x-button>
                    <x-button variant="quiet" size="sm" :loading="false" x-on:click="reset()">@lang('general.reset-view')</x-button>
                    <x-button variant="outline" size="sm" :loading="false" x-on:click="setAll(true)">@lang('general.expand-all')</x-button>
                    <x-button variant="outline" size="sm" :loading="false" x-on:click="setAll(false)">@lang('general.collapse-all')</x-button>

                    {{-- Export menu --}}
                    <div class="relative" x-data="{ menu: false }" x-on:click.outside="menu = false" data-tour="org.export">
                        <x-button variant="outline" size="sm" :loading="false" x-on:click="menu = !menu" x-bind:disabled="exporting">
                            <svg x-show="!exporting" class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v12m0 0 4-4m-4 4-4-4M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/></svg>
                            <x-icons.spinner x-show="exporting" x-cloak class="size-4 animate-spin" />
                            @lang('general.export')
                        </x-button>
                        <div x-show="menu" x-cloak x-transition class="absolute z-30 py-1 mt-1 overflow-hidden bg-card border border-line-soft shadow-e3 end-0 w-36 rounded-surface">
                            <button type="button" x-on:click="menu = false; exportChart('png')" class="flex items-center w-full gap-2 px-3 py-2 text-small font-semibold transition text-ink hover:bg-hover">@lang('general.export-png')</button>
                            <button type="button" x-on:click="menu = false; exportChart('pdf')" class="flex items-center w-full gap-2 px-3 py-2 text-small font-semibold transition text-ink hover:bg-hover">@lang('general.export-pdf')</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="relative">
                <div wire:loading.flex
                     wire:target="city_id,program_id,center_id,department_id,job_level_id,focus_manager_id,manager_type,critical_only,resetFilters,toggleDensity,toggleVacancies"
                     class="absolute inset-0 z-30 items-center justify-center bg-card/75 backdrop-blur-[1px]">
                    <div class="flex items-center gap-2 px-4 py-3 text-body font-semibold bg-card border border-line-soft shadow-e3 rounded-surface text-ink-2">
                        <x-icons.spinner class="size-5 animate-spin text-ink-2" />
                        @lang('general.updating-chart')
                    </div>
                </div>

                {{-- ---------- Canvas (tablet and up) ---------- --}}
                <div x-ref="viewport" data-tour="org.canvas" dir="ltr"
                     class="oc-viewport hidden md:block"
                     :class="dragging ? 'is-dragging' : ''"
                     x-on:wheel.prevent="onWheel($event)"
                     x-on:pointerdown="onPointerDown($event)"
                     x-on:pointermove="onPointerMove($event)"
                     x-on:pointerup="onPointerUp($event)"
                     x-on:pointercancel="onPointerUp($event)">
                    <p class="pointer-events-none absolute bottom-3 start-3 z-10 rounded-surface border border-line-soft bg-card/90 px-2 py-1 text-caption font-medium text-ink-3 backdrop-blur-sm">
                        @lang('general.org-chart-nav-hint')
                    </p>

                    @if($payload === null)
                        <div class="absolute inset-0 flex items-center justify-center p-6">
                            <div class="max-w-md px-8 py-12 text-center border border-line border-dashed rounded-surface bg-card/90">
                                <span class="flex items-center justify-center mx-auto size-14 rounded-surface bg-surface text-ink-3">
                                    <x-icons.code-fork class="size-7" />
                                </span>
                                <h2 class="mt-4 text-h4 font-semibold text-ink">@lang('general.no-org-chart-data')</h2>
                                <p class="max-w-xs mx-auto mt-2 text-body leading-relaxed text-ink-3">@lang('general.no-org-chart-data-help')</p>
                            </div>
                        </div>
                    @endif

                    <div class="oc-stage" :class="animate ? 'is-animated' : ''" :style="'transform:' + transform()">
                        <div id="org-chart-export" class="oc-canvas" :style="`width:${width}px;height:${height}px`" data-density="{{ $density }}">
                            <svg class="oc-edges {{ $isTech ? 'oc-edges--tech' : '' }}" :width="width" :height="height" aria-hidden="true">
                                <path :d="edgesPath(false)" />
                                <path :d="edgesPath(true)" class="is-active" />
                            </svg>

                            <template x-for="n in nodes" :key="n.id">
                                <div class="oc-node" :class="dimmed(n.id) ? 'is-dim' : ''"
                                     :style="`left:${n.x}px;top:${n.y}px;width:${n.w}px;height:${n.h}px`"
                                     :dir="rtl ? 'rtl' : 'ltr'">
                                    <template x-for="(row, i) in n.rows" :key="n.id + ':' + i + ':' + row.kind">
                                        <div class="contents">
                                            <button type="button" x-show="row.kind === 'person'" data-org-card data-tour="org.node"
                                                    class="oc-card" :style="`height:${size.row}px`"
                                                    :class="{ 'is-selected': selected === n.id, 'is-match': isMatch(n.id) }"
                                                    :aria-label="row.holder ? labels.viewProfile.replace(':name', row.holder.name) : null"
                                                    x-on:click="openProfile(row.holder, n)">
                                                <img class="oc-card__avatar" :src="row.holder?.avatar" alt="" loading="lazy" draggable="false">
                                                <span class="oc-card__text">
                                                    <span class="oc-card__name" x-text="row.holder?.name"></span>
                                                    <span class="oc-card__title" x-text="n.data.title"></span>
                                                    <span class="oc-card__unit" x-text="unit(n.data)"></span>
                                                </span>
                                                <span class="oc-card__tag" x-show="row.holder?.isService" x-text="labels.service"></span>
                                                <span class="oc-card__tag" x-show="n.data.isCritical" x-text="labels.critical"></span>
                                            </button>
                                            <div x-show="row.kind === 'vacant'" class="oc-card oc-card--vacant" :style="`height:${size.row}px`" :class="{ 'is-match': isMatch(n.id) }">
                                                <span class="oc-card__avatar oc-card__avatar--empty" aria-hidden="true"></span>
                                                <span class="oc-card__text">
                                                    <span class="oc-card__name" x-text="row.count > 1 && n.data.holders.length ? row.count + ' ' + labels.vacant : labels.vacant"></span>
                                                    <span class="oc-card__title" x-text="n.data.title"></span>
                                                    <span class="oc-card__unit" x-text="unit(n.data)"></span>
                                                </span>
                                                <span class="oc-card__tag" x-show="n.data.isCritical" x-text="labels.critical"></span>
                                            </div>
                                            <button type="button" x-show="row.kind === 'more'" data-no-pan class="oc-more" x-on:click="showMore(n.id)">
                                                <span x-text="'+' + row.count + ' ' + labels.more"></span>
                                            </button>
                                        </div>
                                    </template>

                                    <button type="button" x-show="n.data.children.length" data-no-pan class="oc-expander"
                                            x-on:click.stop="toggle(n.id)" :aria-expanded="n.open"
                                            :title="n.open ? labels.collapse : labels.expand"
                                            :aria-label="(n.open ? labels.collapse : labels.expand) + ' — ' + n.data.directReports + ' ' + labels.reports">
                                        <span class="num" x-text="n.data.directReports"></span>
                                        <svg class="size-3 transition-transform" :class="n.open ? 'rotate-180' : ''" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m6 9 6 6 6-6"/></svg>
                                    </button>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>

                {{-- ---------- Phones: nested, expandable list ---------- --}}
                <ul id="org-tree-list" class="p-3 space-y-1 md:hidden">
                    @if($payload !== null)
                        <x-org-tree-item :node="$payload" :open="true" />
                    @else
                        <li class="py-8 text-center text-body text-ink-3">@lang('general.no-org-chart-data')</li>
                    @endif
                </ul>
            </div>
        </div>
        @endif
    </section>

    {{-- ---------- Off-canvas filter drawer ---------- --}}
    <div x-cloak x-show="filtersOpen" class="fixed inset-0 z-40" x-transition.opacity>
        <div class="absolute inset-0 bg-backdrop backdrop-blur-[1px]" x-on:click="filtersOpen = false"></div>

        <div class="absolute inset-y-0 flex flex-col w-full max-w-sm bg-card shadow-e3 end-0"
             x-show="filtersOpen"
             x-transition:enter="transition ease-out duration-200"
             x-transition:enter-start="translate-x-full rtl:-translate-x-full"
             x-transition:enter-end="translate-x-0"
             x-transition:leave="transition ease-in duration-150"
             x-transition:leave-start="translate-x-0"
             x-transition:leave-end="translate-x-full rtl:-translate-x-full">

            <div class="flex items-center justify-between px-4 py-4 border-b border-line-soft">
                <div class="flex items-center gap-2 text-body font-semibold text-ink">
                    <x-icons.cog class="size-4 text-ink-2" />
                    @lang('general.chart-filters')
                </div>
                <button type="button" x-on:click="filtersOpen = false" aria-label="{{ __('access.close') }}"
                        class="flex items-center justify-center transition rounded-surface size-11 text-ink-3 hover:bg-hover hover:text-ink">
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 6l12 12M18 6L6 18"/>
                    </svg>
                </button>
            </div>

            <div class="flex-1 px-4 py-4 space-y-4 overflow-y-auto">
                <label class="block space-y-1">
                    <span class="text-small font-semibold text-ink-2">{{ trans_choice('general.city', 1) }}</span>
                    <x-forms.select-input wire:model.live="city_id">
                        <option value="">@lang('general.all-cities')</option>
                        @foreach($cities as $city)
                            <option value="{{ $city->id }}">{{ $city->name }}</option>
                        @endforeach
                    </x-forms.select-input>
                </label>

                <label class="block space-y-1">
                    <span class="text-small font-semibold text-ink-2">{{ trans_choice('general.program', 1) }}</span>
                    <x-forms.select-input wire:model.live="program_id">
                        <option value="">@lang('general.all-programs')</option>
                        @foreach($programs as $program)
                            <option value="{{ $program->id }}">{{ $program->name }}</option>
                        @endforeach
                    </x-forms.select-input>
                </label>

                <label class="block space-y-1">
                    <span class="text-small font-semibold text-ink-2">{{ trans_choice('general.job-level', 1) }}</span>
                    <x-forms.select-input wire:model.live="job_level_id">
                        <option value="">@lang('general.all-job-levels')</option>
                        @foreach($jobLevels as $level)
                            <option value="{{ $level->id }}">{{ $level->name }}</option>
                        @endforeach
                    </x-forms.select-input>
                </label>

                <label class="block space-y-1">
                    <span class="text-small font-semibold text-ink-2">
                        @lang('general.direct-manager')
                    </span>
                    <x-forms.select-input wire:model.live="focus_manager_id">
                        <option value="">@lang('general.all-managers')</option>
                        @foreach($managers as $manager)
                            <option value="{{ $manager->id }}">
                                {{ $manager->activeContracts->first()?->employee?->name }} — {{ $manager->title }}
                            </option>
                        @endforeach
                    </x-forms.select-input>
                </label>

                <label class="block space-y-1">
                    <span class="text-small font-semibold text-ink-2">{{ trans_choice('general.center', 1) }}</span>
                    <x-forms.select-input wire:model.live="center_id">
                        <option value="">@lang('general.all-centers')</option>
                        @foreach($centers as $center)
                            <option value="{{ $center->id }}">{{ $center->name }}</option>
                        @endforeach
                    </x-forms.select-input>
                </label>

                <label class="block space-y-1">
                    <span class="text-small font-semibold text-ink-2">{{ trans_choice('general.department', 1) }}</span>
                    <x-forms.select-input wire:model.live="department_id">
                        <option value="">@lang('general.all-departments')</option>
                        @foreach($departments as $department)
                            <option value="{{ $department->id }}">{{ $department->name }}</option>
                        @endforeach
                    </x-forms.select-input>
                </label>

                @if ($this->canSeeCritical())
                    <label class="flex items-center gap-2 text-small font-semibold text-ink-2">
                        <input type="checkbox" wire:model.live="critical_only" class="rounded border-line">
                        {{ __('critical-positions.only-critical') }}
                    </label>
                @endif

            </div>

            <div class="flex items-center gap-2 px-4 py-4 border-t border-line-soft">
                <x-button variant="outline" class="flex-1" wire:click="resetFilters" x-on:click="filtersOpen = false">
                    @lang('general.reset-filters')
                </x-button>
                <x-button class="flex-1" :loading="false" x-on:click="filtersOpen = false">
                    @lang('general.apply')
                </x-button>
            </div>
        </div>
    </div>
</div>
