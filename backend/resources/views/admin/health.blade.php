@extends('admin.layout.master')
@section('title', 'Health')
@section('content')
<div class="ltd-page-header">
    <div><span class="ltd-page-header__eyebrow">Monitoring</span><h1>Health</h1>
    <p class="text-muted mb-0">Queue failures, recent errors and external-service status. A configured service with recent recorded failures reads Degraded, not Configured; no secret values are displayed and no live provider probe is made.</p></div>
</div>

<h2>Queue</h2>
<p>Default connection: <strong>{{ $health['queue']['connection'] }}</strong>
· Pending jobs: <strong>{{ $health['queue']['pending'] ?? '—' }}</strong>
· PDF extraction queued: <strong>{{ $health['queue']['pdf_pending'] ?? '—' }}</strong>
· Failed jobs: <strong>{{ $health['queue']['failed_count'] }}</strong></p>
<div class="table-responsive" tabindex="0" role="region" aria-label="Failed jobs table"><table class="table"><thead><tr><th scope="col">Failed at</th><th scope="col">Job</th><th scope="col">Connection / queue</th><th scope="col">Exception</th></tr></thead><tbody>
@forelse($health['queue']['failed'] as $job)
    <tr><td>{{ $job['failed_at'] }}</td><td>{{ $job['job'] }}</td><td>{{ $job['connection'] }} / {{ $job['queue'] }}</td><td>{{ $job['exception'] }}</td></tr>
@empty<tr><td colspan="4">No failed jobs recorded.</td></tr>@endforelse
</tbody></table></div>

<h2>External services</h2>
<div class="table-responsive" tabindex="0" role="region" aria-label="External services table"><table class="table"><thead><tr><th scope="col">Service</th><th scope="col">Status</th><th scope="col">Last recorded failure</th></tr></thead><tbody>
@foreach($health['external']['services'] as $service)
    <tr><td>{{ $service['name'] }}</td>
    <td>{{ $service['status'] }}@if(!empty($service['detail']))<div class="small text-muted">{{ $service['detail'] }}</div>@endif</td>
    <td>@if($service['last_failure_at']){{ $service['last_failure_at'] }} — {{ $service['last_failure'] }}@else None recorded @endif</td></tr>
@endforeach
</tbody></table></div>

@if($health['system'])
<h2>Workers and sources</h2>
<p>PDF worker: <strong>{{ $health['system']['worker_status'] }}</strong>
· Failed extractions: <strong>{{ $health['system']['failed'] }}</strong>
· Stalled extractions: <strong>{{ $health['system']['stalled'] }}</strong>
· Storage writable: <strong>{{ $health['system']['storage_writable'] ? 'Yes' : 'No' }}</strong></p>
<div class="table-responsive" tabindex="0" role="region" aria-label="Official source checks table"><table class="table"><thead><tr><th scope="col">Official source</th><th scope="col">Status</th><th scope="col">Checked at</th></tr></thead><tbody>
@forelse($health['system']['sources'] as $source)
    <tr><td>{{ $source['name'] }}</td><td>{{ $source['status'] }}</td><td>{{ $source['checked_at'] ?? '—' }}</td></tr>
@empty<tr><td colspan="3">No official sources configured.</td></tr>@endforelse
</tbody></table></div>
@endif

<h2>Recent errors</h2>
<div class="table-responsive" tabindex="0" role="region" aria-label="Recent errors table"><table class="table"><thead><tr><th scope="col">When</th><th scope="col">Level</th><th scope="col">Exception</th><th scope="col">Message</th></tr></thead><tbody>
@forelse($health['recent_errors'] as $entry)
    <tr><td>{{ $entry['datetime'] }}</td><td>{{ $entry['level'] }}</td><td>{{ $entry['context']['exception'] ?? $entry['message'] }}</td><td>{{ $entry['context']['message'] ?? '' }}</td></tr>
@empty<tr><td colspan="4">No errors recorded on the errors channel.</td></tr>@endforelse
</tbody></table></div>

<h2>Recent job failures</h2>
<div class="table-responsive" tabindex="0" role="region" aria-label="Recent job failures table"><table class="table"><thead><tr><th scope="col">When</th><th scope="col">Job</th><th scope="col">Queue</th><th scope="col">Message</th></tr></thead><tbody>
@forelse($health['recent_job_failures'] as $entry)
    <tr><td>{{ $entry['datetime'] }}</td><td>{{ $entry['context']['job'] ?? '—' }}</td><td>{{ $entry['context']['queue'] ?? '—' }}</td><td>{{ $entry['context']['message'] ?? '' }}</td></tr>
@empty<tr><td colspan="4">No job failures recorded on the jobs channel.</td></tr>@endforelse
</tbody></table></div>

<h2>Recent external failures</h2>
<div class="table-responsive" tabindex="0" role="region" aria-label="Recent external failures table"><table class="table"><thead><tr><th scope="col">When</th><th scope="col">Service</th><th scope="col">Operation</th><th scope="col">Message</th></tr></thead><tbody>
@forelse($health['external']['recent_failures'] as $entry)
    <tr><td>{{ $entry['datetime'] }}</td><td>{{ $entry['context']['service'] ?? '—' }}</td><td>{{ $entry['context']['operation'] ?? '—' }}</td><td>{{ $entry['context']['message'] ?? '' }}</td></tr>
@empty<tr><td colspan="4">No external failures recorded on the external channel.</td></tr>@endforelse
</tbody></table></div>
@endsection
