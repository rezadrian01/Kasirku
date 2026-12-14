<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->is_admin) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            abort(403);
        }

        // The admin area is the only signed-in part of the app, so a
        // non-admin session has nothing to do: sign out and explain why,
        // instead of leaving them on a bare 403.
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors([
            'email' => 'This account does not have access to the admin area.',
        ]);
    }
}
