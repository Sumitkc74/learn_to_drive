@extends('admin.layout.master')
@section('title', 'AI Usage')
@section('content')
<div class="ltd-page-header">
    <div><span class="ltd-page-header__eyebrow">Monitoring</span><h1>AI Usage</h1>
    <p class="text-muted mb-0">Provider calls today ({{ $today }}, Nepal time). Failed calls are logged but do not burn daily caps. No prompt or response text is stored.</p></div>
</div>

@foreach($caps as $feature => $cap)
    @if($cap['alert'])
        <div class="alert alert-warning" role="alert">AI usage alert: {{ $feature }} is at {{ $cap['used'] }} of {{ $cap['global'] }} calls today (over {{ round(config('ai-usage.alert_threshold', 0.8) * 100) }}% of the daily cap).</div>
    @endif
@endforeach

<h2>Today by feature</h2>
<div class="table-responsive" tabindex="0" role="region" aria-label="AI usage today by feature table"><table class="table"><thead><tr><th scope="col">Feature</th><th scope="col">Used / global cap</th><th scope="col">Per-user cap</th><th scope="col">Success</th><th scope="col">Failed</th><th scope="col">Blocked</th><th scope="col">Tokens</th></tr></thead><tbody>
@foreach($caps as $feature => $cap)
    @php($rows = $byFeature->get($feature, collect()))
    <tr><td>{{ $feature }}</td><td>{{ $cap['used'] }} / {{ $cap['global'] ?? '—' }}</td><td>{{ $cap['per_user'] ?? '—' }}</td>
    <td>{{ $rows->firstWhere('status','success')->calls ?? 0 }}</td><td>{{ $rows->firstWhere('status','failed')->calls ?? 0 }}</td>
    <td>{{ $rows->firstWhere('status','blocked')->calls ?? 0 }}</td><td>{{ number_format($rows->sum('tokens')) }}</td></tr>
@endforeach
</tbody></table></div>

<h2>Last 7 days</h2>
<div class="table-responsive" tabindex="0" role="region" aria-label="AI usage last 7 days table"><table class="table"><thead><tr><th scope="col">Day (Nepal)</th><th scope="col">Success</th><th scope="col">Failed</th><th scope="col">Blocked</th><th scope="col">Tokens</th></tr></thead><tbody>
@forelse($byDay as $row)
    <tr><td>{{ \Illuminate\Support\Carbon::parse($row->day)->format('d M Y') }}</td><td>{{ $row->success }}</td><td>{{ $row->failed }}</td><td>{{ $row->blocked }}</td><td>{{ number_format($row->tokens) }}</td></tr>
@empty<tr><td colspan="5">No AI calls recorded yet.</td></tr>@endforelse
</tbody></table></div>

<h2>By model (7 days)</h2>
<div class="table-responsive" tabindex="0" role="region" aria-label="AI usage by model table"><table class="table"><thead><tr><th scope="col">Provider</th><th scope="col">Model</th><th scope="col">Calls</th><th scope="col">Tokens</th></tr></thead><tbody>
@forelse($byModel as $row)
    <tr><td>{{ $row->provider }}</td><td>{{ $row->model ?? '—' }}</td><td>{{ $row->calls }}</td><td>{{ number_format($row->tokens) }}</td></tr>
@empty<tr><td colspan="4">No AI calls recorded yet.</td></tr>@endforelse
</tbody></table></div>

<h2>Top users today</h2>
<div class="table-responsive" tabindex="0" role="region" aria-label="Top AI users today table"><table class="table"><thead><tr><th scope="col">User</th><th scope="col">Calls</th><th scope="col">Tokens</th></tr></thead><tbody>
@forelse($byUser as $row)
    <tr><td>{{ $row->user?->name }} ({{ $row->user?->email }})</td><td>{{ $row->calls }}</td><td>{{ number_format($row->tokens) }}</td></tr>
@empty<tr><td colspan="3">No signed-in AI calls today.</td></tr>@endforelse
</tbody></table></div>

<h2>Recent calls</h2>
<div class="table-responsive" tabindex="0" role="region" aria-label="Recent AI calls table"><table class="table"><thead><tr><th scope="col">When</th><th scope="col">Feature</th><th scope="col">User</th><th scope="col">Model</th><th scope="col">Status</th><th scope="col">Tokens</th><th scope="col">Error</th></tr></thead><tbody>
@forelse($recent as $log)
    <tr><td>{{ \App\Support\NepalTime::format($log->created_at, 'd M Y H:i') }}</td><td>{{ $log->feature }}</td>
    <td>{{ $log->user?->email ?? 'system' }}</td><td>{{ $log->model ?? $log->provider }}</td><td><span class="badge badge-{{ $log->status === 'failed' ? 'danger' : 'secondary' }}">{{ $log->status }}</span></td>
    <td>{{ $log->total_tokens ?? '—' }}</td><td>@if(in_array($log->status, ['failed', 'blocked'], true)){{ \App\Support\AiFailureReason::display($log->error) }}@endif</td></tr>
@empty<tr><td colspan="7">No AI calls recorded yet.</td></tr>@endforelse
</tbody></table></div>
@endsection
