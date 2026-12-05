<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateAdmin
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->user()) {
            return redirect()->route('login');
        }

        // A suspended admin must lose access immediately, including in a
        // web session opened before the suspension (suspension itself
        // only revokes API tokens). Mirror LearnerSession: end the
        // session rather than leaving a signed-in but blocked account.
        if ($request->user()->is_active === false) {
            Auth::logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return redirect()->route('login')
                ->withErrors(['email' => 'Your account is suspended. Contact support.']);
        }

        if ($request->user()->role !== 'Admin') {
            abort(403, 'Administrator access is required.');
        }

        return $next($request);
    }
}
