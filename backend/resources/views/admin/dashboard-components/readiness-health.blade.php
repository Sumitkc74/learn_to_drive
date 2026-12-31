<section class="ltd-panel mb-4">
<div class="ltd-section-heading"><h2 class="ltd-panel__title">Content Readiness</h2><a href="{{ route('contentReadiness') }}">Review questions</a></div>
@if($contentReadiness)
@if(($contentReadiness['verification'] ?? 0) > 0)
<div class="alert alert-warning" role="alert"><strong>{{ number_format($contentReadiness['verification']) }} answers are not verified yet</strong>@if(($contentReadiness['verification_published'] ?? 0) > 0) — {{ number_format($contentReadiness['verification_published']) }} of them are published and already visible to learners, so check those first @endif. <a href="{{ route('contentReadiness',['issue'=>'verification']) }}">Review unverified answers</a></div>
@endif
<p>{{ number_format($contentReadiness['drafts']) }} draft and {{ number_format($contentReadiness['published'] ?? 0) }} published questions. Counts can overlap; these checks do not automatically approve content for publication. A published count above zero is already visible to learners, so fix those first.</p>
<div class="table-responsive" tabindex="0" role="region" aria-label="Content readiness table"><table class="table table-sm table-hover mb-2">
<thead><tr><th scope="col">Check</th><th scope="col">Draft</th><th scope="col">Published</th><th scope="col">Total</th></tr></thead>
<tbody>
@foreach(\App\Services\ContentReadiness::LABELS as $key=>$label)
<tr>
<td><a href="{{ route('contentReadiness',['issue'=>$key]) }}">{{ $label }}</a></td>
<td>{{ number_format($contentReadiness[$key.'_draft'] ?? 0) }}</td>
<td>@if(($contentReadiness[$key.'_published'] ?? 0) > 0)<span class="badge badge-danger">{{ number_format($contentReadiness[$key.'_published']) }}</span>@else<span class="badge badge-success">0</span>@endif</td>
<td><strong>{{ number_format($contentReadiness[$key]) }}</strong></td>
</tr>
@endforeach
</tbody></table></div>
<p class="small text-muted mb-0">Image checks cover Road Signs and imported questions flagged for diagrams. Explanations are recommended; neither check changes publishing rules.</p>
@else
@if(\App\Support\DemoPrivacy::isDemoAdmin())<p class="text-muted mb-0"><span class="badge badge-warning">Demo</span> Content readiness counts real questions waiting for checks, so they are hidden in the demo. Your demo copy has no readiness queue.</p>@else<p class="text-muted mb-0">Content readiness could not be loaded just now. Try reloading the dashboard.</p>@endif
@endif
</section>
<details class="ltd-panel mb-4" @if($systemHealth && (!$systemHealth['worker_recent'] || !$systemHealth['storage_writable'] || $systemHealth['failed'] || $systemHealth['stalled'])) open @endif><summary class="ltd-panel__title">System Health <span class="small text-muted">— background processing and storage</span></summary>
@if($systemHealth)
<div class="row">
<div class="col-md-6 mb-3"><h3 class="h6">PDF extraction worker</h3><strong class="{{ $systemHealth['worker_recent'] ? 'text-success' : 'text-warning' }}">{{ $systemHealth['worker_status'] }}</strong>
@if($systemHealth['worker_seen_at'])<p class="small">Last seen {{ \Carbon\Carbon::createFromTimestamp($systemHealth['worker_seen_at'])->diffForHumans() }}</p>@else<p class="small text-muted">Worker availability is unknown until it sends a heartbeat.</p>@endif
<p>{{ $systemHealth['queued'] }} queued jobs · {{ $systemHealth['failed'] }} failed runs · {{ $systemHealth['stalled'] }} runs without progress for 5 minutes</p>
<a href="{{ route('learningContent') }}">Open learning-content review</a></div>
<div class="col-md-6 mb-3"><h3 class="h6">Storage</h3>
<p>{{ $systemHealth['storage_writable'] ? 'Private storage is writable' : 'Private storage is not writable' }}</p>
@if($systemHealth['storage_free'] !== null && $systemHealth['storage_total'])
<p>{{ number_format($systemHealth['storage_free']/1073741824,1) }} GB free of {{ number_format($systemHealth['storage_total']/1073741824,1) }} GB on the storage volume.</p>
@else<p>Disk capacity is unavailable.</p>@endif
<p class="small text-muted">Tracked source downloads: {{ number_format($systemHealth['resource_bytes']/1048576,1) }} MB. This excludes previews, OCR tools and logs.</p>
</div></div>
<h3 class="h6">Official source checks</h3><div class="table-responsive" tabindex="0" role="region" aria-label="Official source checks table"><table class="table table-sm"><thead><tr><th scope="col">Source</th><th scope="col">Last result</th><th scope="col">Checked</th><th scope="col">Resources found</th></tr></thead><tbody>
@forelse($systemHealth['sources'] as $source)<tr><td>{{ $source['name'] }}</td><td><span class="badge {{ $source['status'] === 'Failed' ? 'badge-danger' : ($source['status'] === 'Success' ? 'badge-success' : 'badge-secondary') }}">{{ $source['status'] }}</span></td><td>{{ $source['checked_at'] ? \Carbon\Carbon::parse($source['checked_at'])->diffForHumans() : 'Not recorded' }}</td><td>{{ $source['found'] ?? '—' }}</td></tr>@empty<tr><td colspan="4" class="text-muted text-center">No official sources recorded yet.</td></tr>@endforelse
</tbody></table></div><p class="small text-muted mb-0">Results are recorded when you check a source. Loading this dashboard does not contact external websites. No earlier check history is assumed.</p>
@else
@if(\App\Support\DemoPrivacy::isDemoAdmin())<p class="text-muted mb-0"><span class="badge badge-warning">Demo</span> System health describes the real server, worker and storage, so it is hidden in the demo.</p>@else<p class="text-muted mb-0">System health could not be loaded just now. Try reloading the dashboard.</p>@endif
@endif
</details>
