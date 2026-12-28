<div class="ltd-panel mb-3">
    <h2 class="ltd-panel__title">Import alerts</h2>
    @php
        $alertRows = [
            ['Failed sources', $importAlerts['failed_sources'] ?? null, route('importHistory')],
            ['Sources needing re-review', $importAlerts['needs_review'] ?? null, route('learningContent')],
            ['Failed AI screenings (all time, learning content and notices)', $importAlerts['failed_ai'] ?? null, route('learningContent')],
            ['Failed AI provider calls today', $importAlerts['failed_ai_today'] ?? null, route('admin.ai-usage')],
            ['Declined rate proposals', $importAlerts['declined_rates'] ?? null, route('admin.schools.index')],
            ['Notices expiring within 7 days', $importAlerts['expiring'] ?? null, route('allNotice', ['sort' => 'expires_at', 'direction' => 'asc', 'status' => 'Published'])],
        ];
        $alertTotal = collect($alertRows)->sum(fn ($row) => (int) ($row[1] ?? 0));
        $alertUnknown = collect($alertRows)->contains(fn ($row) => $row[1] === null);
    @endphp
    @if($alertTotal === 0 && !$alertUnknown)
        <p class="text-muted mb-2">Nothing needs attention here right now.</p>
    @else
        <div class="table-responsive" tabindex="0" role="region" aria-label="Import alerts table"><table class="table table-sm table-hover mb-2">
            <thead><tr><th scope="col">Alert</th><th scope="col">Count</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead>
            <tbody>
            @foreach($alertRows as [$label, $count, $url])
                <tr>
                    <td>{{ $label }}</td>
                    <td>@if($count === null)<span class="badge badge-secondary">Unavailable</span>@elseif($count > 0)<span class="badge badge-danger">{{ number_format($count) }}</span>@else<span class="badge badge-success">0</span>@endif</td>
                    <td><a href="{{ $url }}" aria-label="Open {{ $label }}">Open</a></td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    @endif
    <a href="{{ route('governmentNotices') }}">Review government notices</a>
</div>
