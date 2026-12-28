@isset($revenue)
<div class="ltd-panel mb-4">
    <div class="ltd-panel__title">Revenue breakdown</div>
    <p class="text-muted mb-2">Real completed payments only. Demo, test and admin/owner accounts and simulated/practice payments are not counted as revenue.</p>
    <div class="table-responsive"><table class="table table-sm table-hover mb-0">
        <thead><tr><th scope="col">Source</th><th scope="col" class="text-right">Amount</th></tr></thead>
        <tbody>
        @foreach([
            ['Premium — manual', $revenue['premium_manual_paisa'] ?? 0, ''],
            ['Premium — eSewa', $revenue['premium_esewa_paisa'] ?? 0, ''],
            ['Premium — Khalti', $revenue['premium_khalti_paisa'] ?? 0, ''],
            ['School session bookings (gross)', $revenue['session_bookings_paisa'] ?? 0, ''],
            ['Private sessions (gross)', $revenue['private_sessions_paisa'] ?? 0, ''],
            ['Platform commission on bookings', $revenue['commission_paisa'] ?? 0, ''],
            ['School payout (not platform revenue)', $revenue['school_payout_paisa'] ?? 0, ''],
            ['Enrollment fees charged to schools', $revenue['enrollment_fees_paisa'] ?? 0, ''],
            ['Class/package bookings', $revenue['class_packages_paisa'] ?? 0, '(no package checkout yet)'],
        ] as [$label, $paisa, $note])
            <tr><td>{{ $label }} @if($note)<span class="text-muted">{{ $note }}</span>@endif</td><td class="text-right">Rs {{ number_format($paisa / 100) }}</td></tr>
        @endforeach
            <tr><td><strong>Total platform revenue</strong></td><td class="text-right"><strong>Rs {{ number_format(($revenue['total_paisa'] ?? 0) / 100) }}</strong></td></tr>
            <tr class="text-muted"><td>Simulated/practice payments (not revenue)</td><td class="text-right">Rs {{ number_format(($revenue['simulated_paisa'] ?? 0) / 100) }}</td></tr>
        </tbody>
    </table></div>
</div>
@endisset
