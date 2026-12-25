@isset($revenue)
<div class="ltd-panel mb-4">
    <div class="ltd-panel__title">Revenue breakdown</div>
    <p class="text-muted mb-2">Real completed payments only. Demo, test and admin/owner accounts and simulated/practice payments are not counted as revenue.</p>
    <ul class="mb-0">
        <li>Premium — manual: Rs {{ number_format(($revenue['premium_manual_paisa'] ?? 0) / 100) }}</li>
        <li>Premium — eSewa: Rs {{ number_format(($revenue['premium_esewa_paisa'] ?? 0) / 100) }}</li>
        <li>Premium — Khalti: Rs {{ number_format(($revenue['premium_khalti_paisa'] ?? 0) / 100) }}</li>
        <li>School session bookings (gross): Rs {{ number_format(($revenue['session_bookings_paisa'] ?? 0) / 100) }}</li>
        <li>Private sessions (gross): Rs {{ number_format(($revenue['private_sessions_paisa'] ?? 0) / 100) }}</li>
        <li>Platform commission on bookings: Rs {{ number_format(($revenue['commission_paisa'] ?? 0) / 100) }}</li>
        <li>School payout (not platform revenue): Rs {{ number_format(($revenue['school_payout_paisa'] ?? 0) / 100) }}</li>
        <li>Enrollment fees charged to schools: Rs {{ number_format(($revenue['enrollment_fees_paisa'] ?? 0) / 100) }}</li>
        <li>Class/package bookings: Rs {{ number_format(($revenue['class_packages_paisa'] ?? 0) / 100) }} <span class="text-muted">(no package checkout yet)</span></li>
        <li><strong>Total platform revenue: Rs {{ number_format(($revenue['total_paisa'] ?? 0) / 100) }}</strong></li>
        <li class="text-muted">Simulated/practice payments (not revenue): Rs {{ number_format(($revenue['simulated_paisa'] ?? 0) / 100) }}</li>
    </ul>
</div>
@endisset
