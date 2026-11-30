<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PremiumPayment;
use App\Models\SupportTicket;
use App\Services\PremiumGateway;
use Illuminate\Http\Request;

class PaymentRefundController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->role === 'Admin', 403);

        $payments = PremiumPayment::with('user')->latest()->paginate(25);

        return view('admin.payments.index', compact('payments'));
    }

    public function refund(Request $request, PremiumPayment $payment, PremiumGateway $gateway)
    {
        abort_unless($request->user()?->role === 'Admin', 403);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($payment->status !== 'Paid') {
            return redirect()->back()->with('error', __('This payment cannot be refunded.'));
        }

        try {
            $gateway->refund($payment, $data['reason'] ?? null);
            $payment->refund($data['reason'] ?? null);
            return redirect()->back()->with('success', __('The payment has been refunded and access was removed.'));
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    // Manual payment review: the admin has checked the learner's
    // reference against the receiving account. Approving grants Premium
    // and closes any open Premium upgrade request from that learner.
    public function approveManual(Request $request, PremiumPayment $payment, PremiumGateway $gateway)
    {
        abort_unless($request->user()?->role === 'Admin', 403);

        if ($payment->gateway !== 'manual' || $payment->status !== 'Pending') {
            return redirect()->back()->with('error', __('Only a pending manual payment can be approved.'));
        }

        try {
            $gateway->grantManual($payment, $payment->provider_id ?? $payment->id);
            SupportTicket::where('user_id', $payment->user_id)
                ->where('subject', 'Premium upgrade request')
                ->whereIn('status', ['New', 'In Progress'])
                ->update(['status' => 'Resolved']);
            return redirect()->back()->with('success', __('Manual payment approved. Premium access is active.'));
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function rejectManual(Request $request, PremiumPayment $payment)
    {
        abort_unless($request->user()?->role === 'Admin', 403);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($payment->gateway !== 'manual' || $payment->status !== 'Pending') {
            return redirect()->back()->with('error', __('Only a pending manual payment can be rejected.'));
        }

        $payment->update(['status' => 'Rejected', 'review_note' => $data['reason'] ?? null]);

        $message = 'Your manual payment was rejected. No Premium access was added.';
        if (!empty($data['reason'])) $message .= ' Reason: '.\Illuminate\Support\Str::limit($data['reason'], 200);
        \App\Services\SchoolNotifications::send($payment->user_id, $message, 'payment', route('learn.payments'));

        return redirect()->back()->with('success', __('Manual payment rejected. No Premium access was added.'));
    }
}
