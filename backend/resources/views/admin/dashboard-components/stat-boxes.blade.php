@php($demoScope = $demoAdminScope ?? false)
<div class="ltd-stats">
    @foreach([
        ['fa-users', $users['total'], $demoScope ? 'Accounts in your demo copy' : 'Total users', route('allUser')],
        ['fa-crown', $users['premium'], $demoScope ? 'Premium in demo copy' : 'Premium users', route('allUser', ['premium' => '1'])],
        ['fa-user-plus', $users['new_this_month'], $demoScope ? 'New in demo copy this month' : 'New this month', route('allUser', ['joined' => 'this_month'])],
        ['fa-school', $operations['schools'], $demoScope ? 'Schools in demo copy' : 'Driving schools', route('admin.schools.index')],
        ['fa-clock', $operations['schools_pending'], $demoScope ? 'Pending schools in demo copy' : 'Pending schools', route('admin.schools.index', ['status' => 'Pending'])],
        ['fa-calendar-check', $operations['lesson_bookings'], $demoScope ? 'Sample lesson bookings' : 'Lesson bookings', route('admin.lesson-bookings.index')],
        ['fa-eye', $users['demo'] ?? null, $demoScope ? 'Demo accounts (sample)' : 'Demo accounts (not counted)', route('allUser', ['demo' => '1'])],
        // Demo money is simulated only: show the simulated total,
        // never a "real payments" figure for a demo copy.
        ['fa-money-bill-wave', $demoScope
            ? (isset($revenue['simulated_paisa']) && $revenue['simulated_paisa'] !== null ? 'Rs '.number_format($revenue['simulated_paisa'] / 100) : null)
            : (isset($revenue['total_paisa']) && $revenue['total_paisa'] !== null ? 'Rs '.number_format($revenue['total_paisa'] / 100) : null),
            $demoScope ? 'Simulated payments (demo)' : 'Revenue (real payments)', route('admin.premium-payments.index')],
    ] as [$icon, $value, $label, $url])
    <a href="{{ $url }}"><div class="ltd-stat-card"><div class="ltd-stat-card__icon"><i class="fas {{ $icon }}" aria-hidden="true"></i></div><div><div class="ltd-stat-card__value">{{ $value ?? '—' }}</div><div class="ltd-stat-card__label">{{ $label }}</div></div></div></a>
    @endforeach
</div>
