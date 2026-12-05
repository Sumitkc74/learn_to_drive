<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\DemoScenarioReset;
use Illuminate\Http\Request;

class DemoScenarioResetController extends Controller
{
    // Admin-only (route sits in the auth+admin group). Resets only the
    // reviewer sample data; see DemoScenarioReset for the guard rails.
    public function store(Request $request, DemoScenarioReset $reset)
    {
        try {
            $report = $reset->reset($request->user()->id);
        } catch (\Throwable $e) {
            return back()->withErrors(['demo_reset' => $e->getMessage()]);
        }

        return back()->with('success', 'Demo sample data reset: '
            .$report['scenario_lessons_reset'].' scenario courses and '
            .$report['private_proposal_reset'].' private-session proposal restored to fresh dates; cleared '
            .$report['demo_notifications_cleared'].' demo notifications, '
            .$report['demo_payments_cleared'].' demo payments, '
            .$report['demo_bookings_cancelled'].' demo bookings, '
            .$report['demo_waitlist_cleared'].' demo waitlist entries, '
            .$report['demo_memberships_cleared'].' demo memberships. '
            .'Real schools, learner accounts, and content were not touched.');
    }
}
