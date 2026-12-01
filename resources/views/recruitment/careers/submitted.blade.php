@extends('layouts.public-recruitment')

@section('title', __('careers.submitted_title'))
@section('meta_description', __('careers.submitted_message'))
@section('robots', 'noindex, nofollow')

@section('content')
<main dir="{{ $locale === 'ar' ? 'rtl' : 'ltr' }}" class="flex min-h-screen items-center justify-center px-4 py-10 sm:px-6">
    <section class="flex min-h-[292px] w-full max-w-[540px] flex-col items-center rounded-[16px] border border-neutral-200 bg-white p-10 text-center shadow-e1">
        <x-recruitment.public-brand-logo />
        <h1 class="mt-7 text-title font-bold text-neutral-900">{{ __('careers.submitted_title') }}</h1>
        <p class="mt-1 max-w-md text-body leading-5 text-neutral-600">{{ __('careers.submitted_message') }}</p>
        @if ($application)
            <p class="mt-4 font-semibold">{{ __('careers.reference') }} <bdi>{{ $application->referenceNumber() }}</bdi></p>
            @if ($replayed)
                <p class="mt-2 text-small text-ink-2">{{ __('careers.submitted_replay') }}</p>
            @endif
            <h2 class="mt-6 self-start font-semibold">{{ __('careers.responses') }}</h2>
            <dl class="mt-2 w-full divide-y divide-line-soft text-start">
                @foreach ($responses as $response)
                    <div class="py-2">
                        <dt class="text-small text-ink-2">{{ $response['label'] }}</dt>
                        <dd class="whitespace-pre-wrap break-words">{{ $response['value'] }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif
        <div class="mt-7 flex size-11 items-center justify-center rounded-full bg-primary text-white" aria-hidden="true">
            <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="m5 12 4 4L19 6" />
            </svg>
        </div>
    </section>
</main>
@endsection
