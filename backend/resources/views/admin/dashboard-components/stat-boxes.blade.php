<div class="ltd-stats">
    @foreach([
        ['fa-users', $users['total'], 'Total users', route('allUser')],
        ['fa-crown', $users['premium'], 'Premium users', route('allUser', ['premium' => '1'])],
        ['fa-user-plus', $users['new_this_month'], 'New this month', route('allUser', ['joined' => 'this_month'])],
        ['fa-school', $operations['schools'], 'Driving schools', route('admin.schools.index')],
        ['fa-clock', $operations['schools_pending'], 'Pending schools', route('admin.schools.index', ['status' => 'Pending'])],
        ['fa-calendar-check', $operations['lesson_bookings'], 'Lesson bookings', route('admin.lesson-bookings.index')],
        ['fa-eye', $users['demo'] ?? null, ($demoAdminScope ?? false) ? 'Accounts in your demo copy' : 'Demo accounts (not counted)', route('allUser', ['demo' => '1'])],
        ['fa-money-bill-wave', isset($revenue['total_paisa']) && $revenue['total_paisa'] !== null ? 'Rs '.number_format($revenue['total_paisa'] / 100) : null, 'Revenue (real payments)', route('admin.premium-payments.index')],
    ] as [$icon, $value, $label, $url])
    <a href="{{ $url }}"><div class="ltd-stat-card"><div class="ltd-stat-card__icon"><i class="fas {{ $icon }}" aria-hidden="true"></i></div><div><div class="ltd-stat-card__value">{{ $value ?? '—' }}</div><div class="ltd-stat-card__label">{{ $label }}</div></div></div></a>
    @endforeach
</div>
