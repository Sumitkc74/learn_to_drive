@extends('admin.layout.master')

@section('title', 'Premium Payments')

@section('content')
<div class="ltd-page-header">
    <div>
        <span class="ltd-page-header__eyebrow">Admin Panel</span>
        <h1>Premium Payments</h1>
    </div>
</div>

<div class="ltd-panel">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <h2 class="ltd-panel__title mb-0">Payment history</h2>
    </div>


    <div class="row mb-3">
        <div class="col-md-6">
            <form action="{{ route('admin.payments.grant-free') }}" method="POST" class="border rounded p-3 h-100" data-confirm="Grant free Premium to this learner?">
                @csrf
                <h3 class="h6">{{ __('Grant Premium free') }}</h3>
                <p class="text-muted small">{{ __('For compensation or goodwill. Recorded as Rs 0 and never counted as revenue.') }}</p>
                <input type="email" name="email" class="form-control form-control-sm mb-2" placeholder="{{ __('Learner email') }}" aria-label="{{ __('Learner email') }}" required>
                <input type="number" name="access_days" class="form-control form-control-sm mb-2" min="0" max="3650" placeholder="{{ __('Access days (blank = standard, 0 = lifetime)') }}" aria-label="{{ __('Access days (blank = standard, 0 = lifetime)') }}">
                <input type="text" name="reason" class="form-control form-control-sm mb-2" maxlength="255" placeholder="{{ __('Reason') }}" aria-label="{{ __('Reason') }}" required>
                <button type="submit" class="btn btn-sm btn-primary">{{ __('Grant free Premium') }}</button>
            </form>
        </div>
        <div class="col-md-6">
            <form action="{{ route('admin.payments.record-manual') }}" method="POST" class="border rounded p-3 h-100" data-confirm="Record this manual payment and activate Premium?">
                @csrf
                <h3 class="h6">{{ __('Record manual payment') }}</h3>
                <p class="text-muted small">{{ __('Money received outside the app. Counts in revenue and activates Premium.') }}</p>
                <input type="email" name="email" class="form-control form-control-sm mb-2" placeholder="{{ __('Learner email') }}" aria-label="{{ __('Learner email') }}" required>
                <div class="d-flex gap-2 mb-2">
                    <input type="number" name="amount_rs" class="form-control form-control-sm" min="1" step="0.01" placeholder="{{ __('Amount (Rs)') }}" aria-label="{{ __('Amount (Rs)') }}" required>
                    <select name="method" class="form-control form-control-sm" aria-label="{{ __('Payment method') }}">
                        <option value="bank">{{ __('Bank transfer') }}</option>
                        <option value="esewa">eSewa</option>
                        <option value="khalti">Khalti</option>
                    </select>
                </div>
                <input type="text" name="reference" class="form-control form-control-sm mb-2" maxlength="255" placeholder="{{ __('Transaction reference (optional)') }}" aria-label="{{ __('Transaction reference (optional)') }}">
                <input type="text" name="note" class="form-control form-control-sm mb-2" maxlength="255" placeholder="{{ __('Note (optional)') }}" aria-label="{{ __('Note (optional)') }}">
                <button type="submit" class="btn btn-sm btn-success">{{ __('Record payment') }}</button>
            </form>
        </div>
    </div>

    @include('admin.crud.partials.table-controls', [
        'items' => $payments,
        'sortOptions' => ['created_at' => 'Date', 'amount_paisa' => 'Amount', 'status' => 'Status', 'gateway' => 'Gateway'],
        'filters' => [
            'status' => ['label' => 'Status', 'options' => ['Pending' => 'Pending', 'Paid' => 'Paid', 'RefundRequested' => 'Refund requested', 'Refunded' => 'Refunded', 'Rejected' => 'Rejected', 'Initiation failed' => 'Initiation failed']],
            'gateway' => ['label' => 'Gateway', 'options' => ['khalti' => 'Khalti', 'esewa' => 'eSewa', 'manual' => 'Manual', 'admin_grant' => 'Admin grant (free)']],
            'excluded' => ['label' => 'Revenue', 'options' => ['no' => 'Counted in revenue', 'yes' => 'Excluded from revenue']],
        ],
    ])

    <div class="table-responsive" tabindex="0" role="region" aria-label="Premium payments table">
        <table class="table table-hover align-middle">
            <thead>
                <tr>
                    <th scope="col">User</th>
                    <th scope="col">Gateway</th>
                    <th scope="col">Amount</th>
                    <th scope="col">Submitted</th>
                    <th scope="col">Status</th>
                    <th scope="col">Paid</th>
                    <th scope="col">Access</th>
                    <th scope="col">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($payments as $payment)
                    <tr>
                        <td>{{ $payment->user?->name ?? 'Unknown user' }}<br><small class="text-muted">{{ $payment->user?->email }}</small></td>
                        <td>
                            @if($payment->gateway === 'manual')
                                Manual ({{ $payment->manual_method === 'esewa' ? 'eSewa' : ($payment->manual_method === 'khalti' ? 'Khalti' : 'Bank transfer') }})@unless($payment->live) <span class="badge badge-secondary">demo</span>@endunless<br>
                                <small class="text-muted">
                                    @if($payment->provider_id)Ref: {{ $payment->provider_id }} · @endif
                                    From: @if($payment->manual_sender_name){{ $payment->manual_sender_name }} ({{ $payment->manual_sender }})@else{{ $payment->manual_sender }}@endif
                                </small>
                                @if($payment->manual_note)<br><small class="text-muted">{{ $payment->manual_note }}</small>@endif
                                @if($payment->manual_screenshot_path)<br><a href="{{ route('admin.payments.screenshot', $payment) }}" target="_blank" aria-label="View proof for payment {{ $payment->id }} from {{ $payment->user?->name ?? 'unknown user' }}">{{ __('View proof') }}</a>@endif
                            @elseif($payment->gateway === 'admin_grant')
                                {{ __('Admin grant (free)') }}
                                @if($payment->manual_note)<br><small class="text-muted">{{ $payment->manual_note }}</small>@endif
                            @else
                                {{ $payment->gateway === 'esewa' ? 'eSewa' : 'Khalti' }} {{ $payment->live ? '' : '(sandbox)' }}
                            @endif
                            @if($payment->excluded_from_revenue_at)
                                <br><span class="badge badge-dark">{{ __('Excluded from revenue') }}</span>
                                <br><small class="text-muted">{{ $payment->excluded_from_revenue_reason }}</small>
                            @endif
                        </td>
                        <td>NPR {{ number_format($payment->amount_paisa / 100, 2) }}</td>
                        <td>{{ \App\Support\NepalTime::format($payment->created_at, 'M j, Y H:i') }}</td>
                        <td>
                            <span class="badge badge-{{ $payment->status === 'Paid' ? 'success' : ($payment->status === 'Refunded' ? 'secondary' : ($payment->status === 'Rejected' ? 'danger' : 'warning')) }}">
                                {{ $payment->status }}
                            </span>
                        </td>
                        <td>{{ \App\Support\NepalTime::format($payment->paid_at, 'M j, Y H:i') ?? '—' }}</td>
                        <td>{{ \App\Support\NepalTime::format($payment->access_until, 'M j, Y H:i') ?? '—' }}</td>
                        <td>
                            @if($payment->gateway === 'manual' && $payment->status === 'Pending')
                                <form action="{{ route('admin.payments.manual-approve', $payment) }}" method="POST" class="d-inline" data-confirm="Approve this manual payment and activate Premium?">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-success" aria-label="Approve payment {{ $payment->id }} from {{ $payment->user?->name ?? 'unknown user' }}">Approve</button>
                                </form>
                                <form action="{{ route('admin.payments.manual-reject', $payment) }}" method="POST" class="d-flex align-items-center gap-2 mt-1" data-confirm="Reject this manual payment?">
                                    @csrf
                                    <input type="text" name="reason" class="form-control form-control-sm" placeholder="Rejection reason" aria-label="Rejection reason for payment {{ $payment->id }} from {{ $payment->user?->name ?? 'unknown user' }}" maxlength="1000" style="min-width: 180px;">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Reject payment {{ $payment->id }} from {{ $payment->user?->name ?? 'unknown user' }}">Reject</button>
                                </form>
                            @elseif(in_array($payment->status, ['Paid', 'RefundRequested'], true))
                                <form action="{{ route('admin.payments.refund', $payment) }}" method="POST" class="d-flex align-items-center gap-2" data-confirm="{{ $payment->gateway === 'khalti' ? 'Refund this payment through Khalti and recompute access?' : 'Record this refund? Return the money outside the app first; this only records it and recomputes access.' }}">
                                    @csrf
                                    <input type="text" name="reason" class="form-control form-control-sm" placeholder="Refund reason" aria-label="Refund reason for payment {{ $payment->id }} from {{ $payment->user?->name ?? 'unknown user' }}" maxlength="1000" style="min-width: 180px;">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Refund payment {{ $payment->id }} from {{ $payment->user?->name ?? 'unknown user' }}">Refund</button>
                                </form>
                            @endif
                            <form action="{{ route('admin.payments.revenue-exclusion', $payment) }}" method="POST" class="d-flex align-items-center gap-2 mt-1" data-confirm="{{ $payment->excluded_from_revenue_at ? 'Include this payment in revenue again?' : 'Exclude this payment from revenue? Premium access will not change.' }}">
                                @csrf
                                <input type="hidden" name="excluded" value="{{ $payment->excluded_from_revenue_at ? 0 : 1 }}">
                                @unless($payment->excluded_from_revenue_at)
                                    <input type="text" name="reason" class="form-control form-control-sm" placeholder="{{ __('Reason (test, demo, owner, free…)') }}" aria-label="Revenue exclusion reason for payment {{ $payment->id }} from {{ $payment->user?->name ?? 'unknown user' }}" maxlength="255" required style="min-width: 180px;">
                                @endunless
                                <button type="submit" class="btn btn-sm btn-outline-secondary" aria-label="{{ $payment->excluded_from_revenue_at ? 'Include in revenue' : 'Exclude from revenue' }} payment {{ $payment->id }} from {{ $payment->user?->name ?? 'unknown user' }}">{{ $payment->excluded_from_revenue_at ? __('Include in revenue') : __('Exclude from revenue') }}</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="text-muted text-center">No premium payments found.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @include('admin.crud.partials.table-pagination', ['items' => $payments])
</div>
@endsection
