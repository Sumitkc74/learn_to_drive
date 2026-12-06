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

    @include('admin.crud.partials.table-controls', [
        'items' => $payments,
        'sortOptions' => ['created_at' => 'Date', 'amount_paisa' => 'Amount', 'status' => 'Status', 'gateway' => 'Gateway'],
        'filters' => [
            'status' => ['label' => 'Status', 'options' => ['Pending' => 'Pending', 'Paid' => 'Paid', 'RefundRequested' => 'Refund requested', 'Refunded' => 'Refunded', 'Rejected' => 'Rejected', 'Initiation failed' => 'Initiation failed']],
            'gateway' => ['label' => 'Gateway', 'options' => ['khalti' => 'Khalti', 'esewa' => 'eSewa', 'manual' => 'Manual']],
        ],
    ])

    <div class="table-responsive">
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
                        <td>{{ $payment->user?->name ?? 'Unknown user' }}</td>
                        <td>
                            @if($payment->gateway === 'manual')
                                Manual ({{ $payment->manual_method === 'esewa' ? 'eSewa' : ($payment->manual_method === 'khalti' ? 'Khalti' : 'Bank transfer') }})@unless($payment->live) <span class="badge badge-secondary">demo</span>@endunless<br>
                                <small class="text-muted">
                                    @if($payment->provider_id)Ref: {{ $payment->provider_id }} · @endif
                                    From: @if($payment->manual_sender_name){{ $payment->manual_sender_name }} ({{ $payment->manual_sender }})@else{{ $payment->manual_sender }}@endif
                                </small>
                                @if($payment->manual_note)<br><small class="text-muted">{{ $payment->manual_note }}</small>@endif
                                @if($payment->manual_screenshot_path)<br><a href="{{ route('admin.payments.screenshot', $payment) }}" target="_blank">{{ __('View proof') }}</a>@endif
                            @else
                                {{ $payment->gateway === 'esewa' ? 'eSewa' : 'Khalti' }} {{ $payment->live ? '' : '(sandbox)' }}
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
                                    <button type="submit" class="btn btn-sm btn-success">Approve</button>
                                </form>
                                <form action="{{ route('admin.payments.manual-reject', $payment) }}" method="POST" class="d-flex align-items-center gap-2 mt-1" data-confirm="Reject this manual payment?">
                                    @csrf
                                    <input type="text" name="reason" class="form-control form-control-sm" placeholder="Rejection reason" aria-label="Rejection reason" maxlength="1000" style="min-width: 180px;">
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Reject</button>
                                </form>
                            @elseif(in_array($payment->status, ['Paid', 'RefundRequested'], true))
                                <form action="{{ route('admin.payments.refund', $payment) }}" method="POST" class="d-flex align-items-center gap-2" data-confirm="{{ $payment->gateway === 'khalti' ? 'Refund this payment through Khalti and recompute access?' : 'Record this refund? Return the money outside the app first; this only records it and recomputes access.' }}">
                                    @csrf
                                    <input type="text" name="reason" class="form-control form-control-sm" placeholder="Refund reason" aria-label="Refund reason" maxlength="1000" style="min-width: 180px;">
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Refund</button>
                                </form>
                            @else
                                <span class="text-muted">—</span>
                            @endif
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
