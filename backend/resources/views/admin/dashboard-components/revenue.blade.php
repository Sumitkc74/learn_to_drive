@isset($revenue)
@php
    $money = fn ($paisa) => $paisa === null
        ? '—'
        : 'Rs '.number_format($paisa / 100, $paisa % 100 === 0 ? 0 : 2);
    $total = $revenue['total_paisa'] ?? null;
    $premiumTotal = $total === null ? null
        : ($revenue['premium_manual_paisa'] ?? 0) + ($revenue['premium_esewa_paisa'] ?? 0) + ($revenue['premium_khalti_paisa'] ?? 0);
    $share = fn ($paisa) => ($total === null || $total <= 0 || $paisa === null)
        ? null
        : round($paisa / $total * 100, 1);
    $platformRows = [
        ['Premium — manual', $revenue['premium_manual_paisa'] ?? null, ''],
        ['Premium — eSewa', $revenue['premium_esewa_paisa'] ?? null, ''],
        ['Premium — Khalti', $revenue['premium_khalti_paisa'] ?? null, ''],
        ['Platform commission on bookings', $revenue['commission_paisa'] ?? null, 'Only the commission slice of booking money'],
        ['Enrollment fees charged to schools', $revenue['enrollment_fees_paisa'] ?? null, ''],
        ['Class/package bookings', $revenue['class_packages_paisa'] ?? null, 'No package checkout yet'],
    ];
    $bookingRows = [
        ['School session bookings (gross)', $revenue['session_bookings_paisa'] ?? null],
        ['Private sessions (gross)', $revenue['private_sessions_paisa'] ?? null],
        ['School payout (not platform revenue)', $revenue['school_payout_paisa'] ?? null],
    ];
@endphp
@if($demoAdminScope ?? false)
{{-- Demo revenue is synthesized from the visitor copy only: one
     simulated total, no real-revenue breakdown to misread. --}}
<div class="ltd-panel mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-start">
        <div>
            <h3 class="ltd-panel__title mb-1">Demo money <span class="badge badge-warning">Simulated only</span></h3>
            <p class="text-muted mb-2">Payments in your demo copy are simulated and never count as revenue. Real revenue is hidden in the demo.</p>
        </div>
        <div class="text-right mb-2">
            <div class="ltd-stat-card__label">Simulated payments in demo copy</div>
            <div class="ltd-stat-card__value">{{ $money($revenue['simulated_paisa'] ?? null) }}</div>
        </div>
    </div>
    <p class="text-muted mb-3">Real platform revenue from this demo copy: <strong>Rs 0</strong> — demo and simulated payments are not counted as revenue.</p>
    <div class="d-flex flex-wrap">
        <a class="btn btn-sm btn-outline-secondary mr-2 mb-2" href="{{ route('admin.premium-payments.index') }}">Premium payments</a>
        <a class="btn btn-sm btn-outline-secondary mb-2" href="{{ route('admin.school-payments') }}">School payments</a>
    </div>
</div>
@else
<div class="ltd-panel mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-start">
        <div>
            <h3 class="ltd-panel__title mb-1">Revenue breakdown</h3>
            <p class="text-muted mb-2">Real completed payments only. Demo, test and admin/owner accounts and simulated/practice payments are not counted as revenue.</p>
        </div>
        <div class="text-right mb-2">
            <div class="ltd-stat-card__label">Total platform revenue</div>
            <div class="ltd-stat-card__value">{{ $money($total) }}</div>
        </div>
    </div>

    @if($total === null)
        <p class="mb-0"><span class="badge badge-secondary">Unavailable</span> <span class="text-muted">Revenue could not be loaded just now, so no amounts are shown rather than a guessed zero.</span></p>
    @else
        @if($total === 0)
            <p class="text-muted">No real revenue yet. The rows below stay at Rs 0 until a real payment is completed.</p>
        @endif

        <div class="row mb-3">
            @foreach([
                ['Premium', $premiumTotal],
                ['Booking commission', $revenue['commission_paisa'] ?? null],
                ['Enrollment fees', $revenue['enrollment_fees_paisa'] ?? null],
                ['Class/packages', $revenue['class_packages_paisa'] ?? null],
            ] as [$label, $paisa])
                <div class="col-12 col-sm-6 col-md-3 mb-2 mb-md-0">
                    <div class="ltd-revenue-summary">
                        <div class="ltd-stat-card__label">{{ $label }}</div>
                        <div class="ltd-revenue-summary__value">{{ $money($paisa) }}
                            @if($share($paisa) !== null)<span class="text-muted small font-weight-normal">({{ $share($paisa) }}% of total)</span>@endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="table-responsive" tabindex="0" role="region" aria-label="Revenue breakdown table"><table class="table table-sm table-hover mb-0">
            <caption class="ltd-visually-hidden">Revenue by source. Booking gross and school payout are shown for context and are not added to total platform revenue.</caption>
            <thead><tr><th scope="col">Source</th><th scope="col">Share of total</th><th scope="col" class="text-right">Amount</th></tr></thead>
            <tbody>
                <tr class="ltd-revenue-group"><th scope="colgroup" colspan="3">Counts toward platform revenue</th></tr>
                @foreach($platformRows as [$label, $paisa, $note])
                    <tr>
                        <td>{{ $label }}@if($note)<br><span class="text-muted small">{{ $note }}</span>@endif</td>
                        <td class="ltd-revenue-share">
                            @if($share($paisa) !== null)
                                <div class="d-flex align-items-center">
                                    <div class="progress flex-grow-1 mr-2" style="height:8px" role="progressbar" aria-label="{{ $label }} share of total platform revenue" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $share($paisa) }}" aria-valuetext="{{ $share($paisa) }} percent"><div class="progress-bar bg-success" style="width:{{ min(100, $share($paisa)) }}%"></div></div>
                                    <span class="text-muted small">{{ $share($paisa) }}%</span>
                                </div>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td class="text-right">{{ $money($paisa) }}</td>
                    </tr>
                @endforeach
                <tr>
                    <td><strong>Total platform revenue</strong><br><span class="text-muted small">Premium + booking commission + enrollment fees + class/packages</span></td>
                    <td><span class="text-muted">{{ $total > 0 ? '100%' : '—' }}</span></td>
                    <td class="text-right"><strong>{{ $money($total) }}</strong></td>
                </tr>

                <tr class="ltd-revenue-group"><th scope="colgroup" colspan="3">Booking money — already split above, not added again</th></tr>
                @foreach($bookingRows as [$label, $paisa])
                    <tr><td>{{ $label }}</td><td><span class="text-muted">—</span></td><td class="text-right">{{ $money($paisa) }}</td></tr>
                @endforeach

                <tr class="ltd-revenue-group"><th scope="colgroup" colspan="3">Not counted</th></tr>
                <tr class="text-muted"><td>Simulated/practice payments (not revenue)</td><td>—</td><td class="text-right">{{ $money($revenue['simulated_paisa'] ?? null) }}</td></tr>
            </tbody>
        </table></div>

        <div class="d-flex flex-wrap mt-3">
            <a class="btn btn-sm btn-outline-secondary mr-2 mb-2" href="{{ route('admin.premium-payments.index') }}">Premium payments</a>
            <a class="btn btn-sm btn-outline-secondary mb-2" href="{{ route('admin.school-payments') }}">School payments</a>
        </div>
    @endif
</div>
@endif
@endisset
