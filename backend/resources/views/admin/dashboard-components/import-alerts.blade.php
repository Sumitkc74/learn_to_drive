<div class="ltd-panel ltd-import-alerts mb-3">
    <div class="ltd-import-alerts__head">
        <h2 class="ltd-panel__title">Import alerts</h2>
        <a href="{{ route('governmentNotices') }}">Review government notices</a>
    </div>
    @php
        $alertRows = [
            ['Failed sources', $importAlerts['failed_sources'] ?? null, route('importHistory'), 'View failed sources'],
            ['Sources needing re-review', $importAlerts['needs_review'] ?? null, route('learningContent'), 'Review sources needing re-review'],
            ['Failed AI screenings (all time, learning content and notices)', $importAlerts['failed_ai'] ?? null, route('learningContent'), 'View failed AI screenings'],
            ['Failed AI provider calls today', $importAlerts['failed_ai_today'] ?? null, route('admin.ai-usage'), 'View failed AI provider calls'],
            ['Declined rate proposals', $importAlerts['declined_rates'] ?? null, route('admin.schools.index'), 'View declined rate proposals'],
            ['Notices expiring within 7 days', $importAlerts['expiring'] ?? null, route('allNotice', ['sort' => 'expires_at', 'direction' => 'asc', 'status' => 'Published']), 'View notices expiring soon'],
        ];
        // Compact: only checks needing attention (or unavailable) get
        // a row; clear checks collapse into one summary line.
        $attentionRows = array_values(array_filter($alertRows, fn ($row) => $row[1] === null || (int) $row[1] > 0));
        $clearCount = count($alertRows) - count($attentionRows);
    @endphp
    @if($demoAdminScope ?? false)
        <p class="text-muted mb-0"><span class="badge badge-warning">Demo</span> Import alerts describe real content operations, so they are hidden in the demo. Your demo copy has no import queue.</p>
    @elseif($attentionRows === [])
        <p class="text-muted mb-0">Nothing needs attention here right now.</p>
    @else
        <div class="table-responsive" tabindex="0" role="region" aria-label="Import alerts table"><table class="table table-sm table-hover mb-0">
            <thead><tr><th scope="col">Alert</th><th scope="col">Count</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead>
            <tbody>
            @foreach($attentionRows as [$label, $count, $url, $action])
                <tr>
                    <td>{{ $label }}</td>
                    <td class="ltd-import-alerts__count">@if($count === null)<span class="badge badge-secondary">Unavailable</span>@else<span class="badge badge-danger">{{ number_format($count) }}</span>@endif</td>
                    <td class="ltd-import-alerts__action"><a href="{{ $url }}">{{ $action }}</a></td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        @if($clearCount > 0)
            <p class="small text-muted mb-0 mt-2">{{ $clearCount }} other {{ $clearCount === 1 ? 'check is' : 'checks are' }} clear.</p>
        @endif
    @endif
</div>
