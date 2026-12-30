<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
/** One-click demo admins can look, never change: block every mutating
 *  request except signing out. Demo students are isolated accounts and
 *  may use learner features normally. */
class DemoReadOnly {
    public function handle(Request $request, Closure $next) {
        $user = $request->user();
        if ($user && ($user->is_demo ?? false) && $user->role === 'Admin'
            && !in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)
            && !$request->routeIs('learn.logout', 'admin.logout', 'logout', 'learn.demo-login.student', 'learn.demo-login.admin', 'learn.demo-login.role', 'learn.demo.switch', 'learn.demo.reset', 'learn.demo.exit')
            && !$request->is('api/auth/logout')) {
            abort(403, 'Demo admin accounts are read-only.');
        }
        return $next($request);
    }
}
