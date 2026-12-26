<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Public uptime probe for external monitors: proves the app booted and
 * can reach its database. Returns no versions, counts or config, so it
 * is safe unauthenticated. Admin detail stays on /admin/health.
 */
class HealthzController extends Controller
{
    public function __invoke(): JsonResponse
    {
        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['status' => 'error'], 503);
        }

        return response()->json(['status' => 'ok']);
    }
}
