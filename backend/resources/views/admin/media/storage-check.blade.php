@extends('admin.layout.master')
@section('title','Storage Check')
@section('content')
<div class="ltd-panel"><h1>Storage Check</h1><p>Find missing files, missing owners, and possibly unused uploads. Results are advisory; nothing is deleted.</p>
<form method="POST" action="{{ route('storageCheck.scan') }}">@csrf<button class="btn btn-primary">Run storage check</button> <a href="{{ route('mediaLibrary') }}" class="btn btn-outline-secondary">Media Library</a></form>
@if($report)<p class="mt-3">Checked: {{ \App\Support\NepalTime::format($report['checked_at'],'Y-m-d H:i') }} Nepal time. Findings: {{ count($report['issues']) }}.</p><div class="table-responsive" tabindex="0" role="region" aria-label="Storage findings table"><table class="table"><thead><tr><th scope="col">Finding</th><th scope="col">Disk</th><th scope="col">Path</th><th scope="col">Reference</th></tr></thead><tbody>@forelse($report['issues'] as $issue)<tr>@foreach(['type','disk','path','record'] as $key)<td style="overflow-wrap:anywhere">{{ $issue[$key] }}</td>@endforeach</tr>@empty<tr><td colspan="4">No issues found in the checked storage.</td></tr>@endforelse</tbody></table></div>@endif
<p class="small text-muted">Checks public media, protected question media and private learning resources. Existing media folders may contain generated variants, which are retained. Backups and temporary processing files are excluded. Confirm usage before removing anything.</p></div>
@endsection
