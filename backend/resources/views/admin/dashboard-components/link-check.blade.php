<div class="ltd-panel mb-3"><h2>External link check</h2>
@php($report = $importAlerts['link_check'] ?? null)
@if(empty($report))
@if($demoAdminScope ?? false)<p class="text-muted mb-0"><span class="badge badge-warning">Demo</span> Link-check results describe real tutorials and notices, so they are hidden in the demo.</p>@else<p class="text-muted mb-0">No link check has run yet. It runs every Sunday at 03:30, checking tutorial videos and notice source links.</p>@endif
@else
<p class="text-muted">Last checked {{ \Carbon\Carbon::parse($report['checked_at'])->diffForHumans() }} — {{ $report['checked'] }} links, {{ count($report['dead']) }} dead, {{ count($report['unknown']) }} unreachable.</p>
@if(!empty($report['dead']))
<ul class="mb-2">
@foreach($report['dead'] as $item)
<li><a href="{{ $item['type'] === 'tutorial' ? route('editTutorial', $item['id']) : route('editNotice', $item['id']) }}">{{ $item['title'] }}</a> ({{ $item['type'] }}) — <a href="{{ $item['url'] }}" target="_blank" rel="noopener">{{ $item['url'] }}</a> — {{ $item['detail'] }}</li>
@endforeach
</ul>
@else
<p class="mb-2">No dead links.</p>
@endif
@if(!empty($report['unknown']))
<p class="text-muted mb-0">Unreachable — could not verify, check again next run: {{ collect($report['unknown'])->map(fn ($item) => $item['title'])->implode(', ') }}.</p>
@endif
@endif
</div>
