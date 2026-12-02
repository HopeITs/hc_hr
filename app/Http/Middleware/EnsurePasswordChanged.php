<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Someone signed in with the temporary password HR handed them changes it
 * before anything else (decided 2026-12-02): every page sends them to the
 * password page until they do. Changing it (or using the reset link) clears
 * the flag (User::booted).
 *
 * Pages only. The Livewire updates of the password page itself, and of the
 * layout around it (the bell, the theme switch), must keep working; a
 * request from another page cannot happen, since no other page loads.
 */
class EnsurePasswordChanged
{
    /** Route names that stay open while the password is temporary. */
    private const OPEN = ['settings.password', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user?->must_change_password
            || $request->hasHeader('X-Livewire')
            || ! $request->isMethod('GET')
            || in_array($request->route()?->getName(), self::OPEN, true)) {
            return $next($request);
        }

        // The password page says why it opened (its own notice): no toast as well.
        return redirect()->route('settings.password');
    }
}
