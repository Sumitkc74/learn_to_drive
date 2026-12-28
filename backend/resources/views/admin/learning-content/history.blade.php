@extends('admin.layout.master')
@section('title','Import History')
@section('content')
<div class="ltd-panel mb-3"><h1>Import History</h1>
<p>Today's AI screening requests: <strong>{{ $usage->requests ?? 0 }} / {{ config('content-screening.daily_limit') }}</strong>. Reported tokens: {{ number_format($usage->tokens ?? 0) }}.</p>
<p class="text-muted">Usage includes failed provider requests. Tokens are counted when returned by Gemini; this is not a billing estimate. Limits reset at midnight Nepal time.</p>
<p>Daily check times are configured in Scraping Sources (Nepal time). The computer must be awake and signed in.</p>
@foreach($latest as $source)<p class="mb-1"><strong>{{ $source->source }}</strong>: {{ $source->status }} — {{ \App\Support\NepalTime::format($source->finished_at ?? $source->started_at,'Y-m-d H:i') }}</p>@endforeach
</div>
<div class="ltd-panel"><form method="GET" class="mb-3"><label for="history-status">Result</label> <select name="status" id="history-status"> <option value="">All</option>@foreach(['Success','Failed','Running'] as $status)<option @selected(request('status')===$status)>{{ $status }}</option>@endforeach</select> <button class="btn btn-sm btn-primary">Filter</button></form>
<div class="table-responsive" tabindex="0" role="region" aria-label="Import history table"><table class="table"><thead><tr><th scope="col">Source</th><th scope="col">Started (Nepal time)</th><th scope="col">Result</th><th scope="col">New</th><th scope="col">Known</th><th scope="col">Details</th></tr></thead><tbody>
@forelse($runs as $run)<tr><td>{{ $run->source }}</td><td>{{ \App\Support\NepalTime::format($run->started_at,'Y-m-d H:i') }}</td><td><span class="badge badge-{{ $run->status === 'Failed' ? 'danger' : ($run->status === 'Success' ? 'success' : 'secondary') }}">{{ $run->status }}</span></td><td>{{ $run->added }}</td><td>{{ $run->known }}</td><td>{{ $run->error }}</td></tr>@empty<tr><td colspan="6">History will appear after the next source check.</td></tr>@endforelse
</tbody></table></div>{{ $runs->links() }}</div>
@endsection
