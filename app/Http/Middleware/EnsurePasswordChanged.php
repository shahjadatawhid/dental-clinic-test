<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P2-a: someone whose password an administrator set (a new account, or a reset) must
 * choose their own before using the app. Until then every page leads to the password page;
 * that page, its Livewire updates and signing out still work.
 */
class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && $user->must_change_password
            && ! $request->routeIs('settings.password', 'logout')
            && ! $request->is('livewire/*', 'livewire-*/*')) {
            return redirect()->route('settings.password')
                ->with('status', __('Choose your own password before you continue.'));
        }

        return $next($request);
    }
}
