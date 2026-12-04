<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{app()->getLocale() === 'en' ? 'ltr' : 'rtl'}}">
<head>
    @include('partials.head')
</head>
{{-- A column as tall as the window at least: the form centred in what is left, the footer
     after it. The footer was pinned (absolute bottom-0) and covered the Sign In button
     whenever the page was taller than a short window. --}}
<body class="font-SomarSans flex min-h-dvh flex-col bg-surface">

<main class="flex flex-1 items-center justify-center px-4 py-6">

    {{-- max-w-sm for every sign-in page; the login page asks for 20% more (data-auth-wide):
         a 422px card instead of 352px, with the page's 16px sides. --}}
    <div class="flex w-full max-w-sm flex-col gap-6 has-[[data-auth-wide]]:max-w-[28.4rem]">
        <header>
            <a href="{{ route('dashboard') }}" class="flex flex-col items-center gap-2 font-medium" wire:navigate>
                <span class="sr-only">{{ config('app.name', 'Laravel') }}</span>
            </a>
        </header>

        <div>
            {{ $slot }}
        </div>
    </div>

</main>

<x-layouts.app.footer class="w-full shrink-0"/>

{{--@fluxScripts--}}
</body>
</html>
