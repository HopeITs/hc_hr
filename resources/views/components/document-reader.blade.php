{{--
    "Read from a scanned file" panel (ReadsScannedDocuments). The files bind to
    the component's $documentScans; the button that reads them is the `action`
    slot (wire:click on a Livewire form), and the default slot is the notice
    after a reading.

      <x-document-reader :title="…" :hint="…" :files="$documentScans" reading="readIdCard">
          <x-slot:action><x-button wire:click="readIdCard" …>…</x-button></x-slot:action>
          …notice…
      </x-document-reader>

    files:   the attached scans, listed under the drop area with a way to take one out
    reading: the Livewire method that reads them, for the "reading…" line
--}}
@props(['title', 'hint', 'files' => [], 'reading' => null])

@php
    $max = \App\Services\DocumentExtractor::MAX_FILES;
    $error = $errors->first('documentScans') ?: $errors->first('documentScans.*');
@endphp

<section {{ $attributes->merge(['class' => 'rounded-surface border border-line-soft bg-card p-4 sm:p-5']) }}
    aria-labelledby="document-reader-title"
    x-data="{ over: false, uploading: false, progress: 0 }"
    x-on:livewire-upload-start="uploading = true; progress = 0"
    x-on:livewire-upload-progress="progress = $event.detail.progress"
    x-on:livewire-upload-finish="uploading = false"
    x-on:livewire-upload-error="uploading = false"
    x-on:livewire-upload-cancel="uploading = false">

    <div class="flex items-start gap-3">
        <span class="grid size-10 shrink-0 place-items-center rounded-control bg-soft text-ink">
            <x-ic name="file" class="size-5" />
        </span>
        <div class="min-w-0">
            <h2 id="document-reader-title" class="text-body font-bold text-ink">{{ $title }}</h2>
            <p class="mt-0.5 text-small text-ink-2">{{ $hint }}</p>
        </div>
    </div>

    {{-- The whole area is the file input's label: a click, a drop or the keyboard all reach it. --}}
    <label for="document-scans"
        class="mt-4 flex cursor-pointer flex-col items-center gap-1 rounded-surface border-2 border-dashed border-line bg-soft px-4 py-6 text-center
               transition-colors hover:border-ink hover:bg-hover focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-ink"
        x-bind:class="over && 'border-ink bg-hover'"
        x-on:dragover.prevent="over = true"
        x-on:dragleave.prevent="over = false"
        x-on:drop.prevent="over = false; $refs.input.files = $event.dataTransfer.files; $refs.input.dispatchEvent(new Event('change', { bubbles: true }))">
        <x-icons.upload class="size-7 text-ink-2" aria-hidden="true" />
        <span class="mt-1 text-body font-semibold text-ink">@lang('documents.reader.drop')</span>
        <span class="text-small text-ink underline underline-offset-2">@lang('documents.reader.choose')</span>
        <span class="mt-1 text-caption text-ink-3">@lang('documents.reader.limits', ['max' => $max])</span>
        <input type="file" id="document-scans" x-ref="input" wire:model="documentScans" multiple
            accept="image/jpeg,image/png,image/webp,application/pdf" class="sr-only"
            aria-describedby="document-reader-error" />
    </label>

    <div x-show="uploading" x-cloak class="mt-3" role="status">
        <div class="flex items-center justify-between text-small text-ink-2">
            <span>@lang('documents.reader.uploading')</span>
            <span class="num" x-text="progress + '%'"></span>
        </div>
        <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-surface">
            <div class="h-full rounded-full bg-ink transition-[width]" x-bind:style="'width:' + progress + '%'"></div>
        </div>
    </div>

    @if (count($files))
        <ul class="mt-3 grid gap-2 sm:grid-cols-2" aria-label="@lang('documents.reader.attached')">
            @foreach ($files as $i => $file)
                @php $name = $file->getClientOriginalName(); @endphp
                <li wire:key="document-scan-{{ $i }}-{{ $file->getFilename() }}"
                    class="flex items-center gap-3 rounded-control border border-line-soft bg-card p-2">
                    @if ($file->isPreviewable())
                        <img src="{{ $file->temporaryUrl() }}" alt="" class="size-12 shrink-0 rounded-control border border-line-soft object-cover" />
                    @else
                        <span class="grid size-12 shrink-0 place-items-center rounded-control bg-soft text-ink-2">
                            <x-ic name="file" class="size-5" />
                        </span>
                    @endif
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-small font-semibold text-ink" dir="auto">{{ $name }}</span>
                        <span class="num block text-caption text-ink-3" dir="ltr">{{ \Illuminate\Support\Number::fileSize($file->getSize(), 1) }}</span>
                    </span>
                    <button type="button" wire:click="removeDocumentScan({{ $i }})"
                        class="grid size-9 shrink-0 place-items-center rounded-control text-ink-2 hover:bg-hover hover:text-ink"
                        aria-label="@lang('documents.reader.remove', ['file' => $name])" title="@lang('documents.reader.remove', ['file' => $name])">
                        <x-ic name="x" class="size-4" />
                    </button>
                </li>
            @endforeach
        </ul>
    @endif

    <div class="mt-4 flex flex-wrap items-center gap-x-4 gap-y-2">
        {{ $action }}
        @if ($reading)
            <p wire:loading wire:target="{{ $reading }}" class="text-small text-ink-2" role="status">@lang('documents.reader.reading')</p>
        @endif
        @unless (count($files))
            <p class="text-small text-ink-3" x-show="! uploading" @if ($reading) wire:loading.remove wire:target="{{ $reading }}" @endif>@lang('documents.reader.add-first')</p>
        @endunless
    </div>

    {{-- Always in the page: a live region must exist before its text arrives. --}}
    <div id="document-reader-error" role="alert" aria-live="polite" data-inline-error>
        @if ($error)
            <div class="mt-3 flex items-start gap-2 rounded-control border border-primary px-3 py-2 text-small font-semibold text-ink">
                <x-ic name="alert" class="mt-0.5 size-4 shrink-0 text-primary" />
                <span>{{ $error }}</span>
            </div>
        @endif
    </div>

    {{ $slot }}
</section>
