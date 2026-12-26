@extends('admin.layout.master')
@section('title', 'Question Review History')
@section('content')
<div class="ltd-page-header"><h1>Review history — Question #{{ $question->id }}</h1><a href="{{ route('previewQuestion', $question->id) }}" class="btn btn-outline-secondary">Back to preview</a></div>
<div class="ltd-panel mb-3">
<p>{{ $question->question }}</p>
<p class="mb-0">Visibility: <strong>{{ $question->status }}</strong> · Review state: <strong>{{ $question->review_state ?? 'draft' }}</strong>
@if($question->source_document)<br>Source: {{ $question->source_document }}@if($question->source_page), page {{ $question->source_page }}@endif @if($question->source_url) (<a href="{{ $question->source_url }}" rel="noopener noreferrer" target="_blank">source link</a>)@endif @endif</p>
</div>
<div class="ltd-panel">
@if($events->isEmpty())<p class="mb-0">No review transitions recorded yet. History starts when a question is submitted, approved, sent back, or published through the review workflow.</p>
@else<ul class="mb-0">@foreach($events as $event)<li>{{ \App\Support\NepalTime::format($event->created_at, 'M j, Y H:i') }} — {{ $event->from_state ?? 'new' }} → <strong>{{ $event->to_state }}</strong> by {{ $event->actor?->name ?? 'system' }}@if($event->note): {{ $event->note }}@endif</li>@endforeach</ul>@endif
</div>
@endsection
