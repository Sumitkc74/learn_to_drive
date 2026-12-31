@php
    $signupLabelsList = collect($signupLabels ?? [])->values();
    $signupCountsList = collect($signupCounts ?? [])->values();
    $signupPeriod = ($analyticsRange ?? 180) === 30 ? 'day' : (($analyticsRange ?? 180) === 90 ? 'week' : 'month');
    $signupKnown = $signupCountsList->filter(fn ($count) => $count !== null);
    $signupTotal = (int) $signupKnown->sum();
    $signupPeakIndex = $signupKnown->isEmpty() ? null : $signupCountsList->search($signupKnown->max());
    $signupLatestIndex = $signupCountsList->keys()->last(fn ($index) => $signupCountsList[$index] !== null);
    // No labels, or every bucket unknown/zero: say so in words instead
    // of drawing a blank or flat chart.
    $signupUnavailable = $signupLabelsList->isEmpty() || $signupKnown->isEmpty();
    $signupEmpty = ! $signupUnavailable && $signupTotal === 0;
    $signupSummary = $signupUnavailable
        ? 'Line chart of new user signups. Signup data is not available right now.'
        : 'Line chart of new user signups per ' . $signupPeriod . ' over the last ' . ($analyticsRange ?? 180) . ' days. '
            . number_format($signupTotal) . ' new ' . ($signupTotal === 1 ? 'user' : 'users') . ' in total. '
            . 'The busiest ' . $signupPeriod . ' was ' . $signupLabelsList[$signupPeakIndex] . ' with '
            . number_format((int) $signupCountsList[$signupPeakIndex]) . '. '
            . 'The latest ' . $signupPeriod . ' (' . $signupLabelsList[$signupLatestIndex] . ') had '
            . number_format((int) $signupCountsList[$signupLatestIndex]) . '. '
            . 'The full numbers are in the data table below the chart.';
@endphp
<div class="ltd-panel ltd-chart-panel">
    <h2 class="ltd-panel__title">User Signups (Last {{ $analyticsRange ?? 180 }} Days)</h2>
    <p class="text-muted small mb-2">@if($demoAdminScope ?? false)<span class="badge badge-warning">Demo copy only</span> Accounts created in your demo copy per {{ $signupPeriod }} in the selected range. Real signups are hidden in the demo.@else New registered users per {{ $signupPeriod }} in the selected range. Demo, test and admin/owner accounts are not counted.@endif</p>
    @if($signupUnavailable)
        <p class="text-muted mb-0" role="status">Signup data is not available right now. Please try again later.</p>
    @elseif($signupEmpty)
        <p class="text-muted mb-0" role="status">No new users signed up in this range yet.</p>
    @else
        <dl class="ltd-chart-summary">
            <div><dt>Total signups</dt><dd>{{ number_format($signupTotal) }}</dd></div>
            <div><dt>Peak &middot; {{ $signupLabelsList[$signupPeakIndex] }}</dt><dd>{{ number_format($signupCountsList[$signupPeakIndex]) }}</dd></div>
            <div><dt>Latest &middot; {{ $signupLabelsList[$signupLatestIndex] }}</dt><dd>{{ number_format($signupCountsList[$signupLatestIndex]) }}</dd></div>
        </dl>
        <canvas id="ltdSignupsChart" height="90" role="img" aria-label="{{ $signupSummary }}" aria-describedby="ltd-signups-data-summary">{{ $signupSummary }}</canvas>
    @endif
    @if($signupLabelsList->isNotEmpty())
        <details class="ltd-chart-data">
            <summary id="ltd-signups-data-summary">Signups data table</summary>
            <div class="table-responsive" tabindex="0" role="region" aria-label="User signups data table">
                <table class="table table-sm">
                    <caption class="ltd-visually-hidden">New user signups per {{ $signupPeriod }}, last {{ $analyticsRange ?? 180 }} days</caption>
                    <thead>
                        <tr><th scope="col">{{ ucfirst($signupPeriod) }}</th><th scope="col">New users</th></tr>
                    </thead>
                    <tbody>
                        @foreach($signupLabelsList as $index => $label)
                            <tr>
                                <th scope="row">{{ $label }}</th>
                                <td>{{ $signupCountsList[$index] === null ? 'Not available' : number_format((int) $signupCountsList[$index]) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endif
</div>
@if(! $signupUnavailable && ! $signupEmpty)
@push('scripts')
<script>
(function () {
    var canvas = document.getElementById('ltdSignupsChart');
    if (!canvas || typeof Chart === 'undefined') return;

    // Colours come from the admin theme variables, so ticks, gridlines
    // and points stay readable when body.ltd-theme-dark flips them.
    // The line uses --yellow-text (dark gold on light, bright gold
    // on dark): brand yellow #FFDE17 is only 1.3:1 on a white panel.
    function themeColors() {
        var styles = getComputedStyle(document.body);
        var read = function (name, fallback) {
            var value = styles.getPropertyValue(name).trim();
            return value || fallback;
        };
        return {
            tick: read('--text-muted', '#5f6b7a'),
            grid: read('--border', '#e7e7e5'),
            point: read('--charcoal', '#3B3B3B'),
            line: read('--yellow-text', '#6d5c00')
        };
    }

    var reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    var colors = themeColors();
    var chart = new Chart(canvas.getContext('2d'), {
        type: 'line',
        data: {
            labels: @json($signupLabelsList),
            datasets: [{
                label: 'New Users',
                data: @json($signupCountsList),
                borderColor: colors.line,
                backgroundColor: 'rgba(255,222,23,.15)',
                borderWidth: 2,
                pointBackgroundColor: colors.point,
                pointBorderColor: colors.point,
                pointRadius: 4,
                lineTension: .35,
                fill: true
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: reducedMotion.matches ? 0 : 1000 },
            legend: { display: false },
            scales: {
                yAxes: [{
                    ticks: { beginAtZero: true, precision: 0, fontColor: colors.tick },
                    gridLines: { color: colors.grid, zeroLineColor: colors.grid }
                }],
                xAxes: [{
                    ticks: { fontColor: colors.tick },
                    gridLines: { display: false }
                }]
            }
        }
    });

    // The master layout dispatches this from applyTheme on every toggle.
    document.addEventListener('ltd-theme-change', function () {
        var next = themeColors();
        var dataset = chart.data.datasets[0];
        dataset.borderColor = next.line;
        dataset.pointBackgroundColor = next.point;
        dataset.pointBorderColor = next.point;
        chart.options.scales.yAxes[0].ticks.fontColor = next.tick;
        chart.options.scales.yAxes[0].gridLines.color = next.grid;
        chart.options.scales.yAxes[0].gridLines.zeroLineColor = next.grid;
        chart.options.scales.xAxes[0].ticks.fontColor = next.tick;
        chart.update(reducedMotion.matches ? 0 : undefined);
    });
})();
</script>
@endpush
@endif
