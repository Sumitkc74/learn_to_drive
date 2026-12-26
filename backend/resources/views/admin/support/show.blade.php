@extends('admin.layout.master')
@section('title', 'Support Ticket')
@section('content')
<div class="ltd-page-header"><h1>Ticket #{{ $ticket->id }}</h1><a href="{{ route('support.index') }}" class="btn btn-outline-secondary">Back to Inbox</a></div>
<div class="ltd-panel mb-3" style="overflow-wrap:anywhere">
<h2>{{ $ticket->subject }}</h2><p>{{ $ticket->type }} · {{ $ticket->status }}@if($ticket->resolution_type) · Resolution: {{ str_replace('_', ' ', $ticket->resolution_type) }}@if($ticket->resolved_at) ({{ \App\Support\NepalTime::format($ticket->resolved_at, 'M j, Y H:i') }})@endif @endif</p>
<p>{{ $ticket->user?->name ?? ($ticket->requester_email ? 'Public request (unverified)' : 'Former user') }} · {{ $ticket->user?->email ?? $ticket->requester_email }}</p>
@if($ticket->requester_email && !$ticket->user_id)<p class="text-muted">Submitted without signing in. Verify identity by email before deleting or disclosing anything.</p>@endif
@if($ticket->content_type)<p>Related content: {{ $ticket->content_type }} #{{ $ticket->content_id }}
@php($related = \App\Support\ReportableContent::TYPES[$ticket->content_type] ?? null)
@if($related && $related[0]::whereKey($ticket->content_id)->exists())<a href="{{ route($related[1],$ticket->content_id) }}">Open content</a>@else<span class="text-muted">Content unavailable</span>@endif</p>@endif
<p style="white-space:pre-wrap">{{ $ticket->message }}</p>
</div>
@foreach($replies as $reply)<div class="ltd-panel mb-3" style="overflow-wrap:anywhere"><strong>{{ $reply->author_role }} · {{ \App\Support\NepalTime::format($reply->created_at, 'M j, Y H:i') }}</strong><p style="white-space:pre-wrap">{{ $reply->message }}</p></div>@endforeach
{{ $replies->links() }}
<form class="ltd-panel" method="POST" action="{{ route('support.update', $ticket) }}">@csrf
@error('message')<div class="alert alert-danger" role="alert">{{ $message }}</div>@enderror
@error('status')<div class="alert alert-danger" role="alert">{{ $message }}</div>@enderror
<div class="form-group"><label for="reply">Reply to user (optional)</label><textarea id="reply" name="message" maxlength="5000" rows="5" class="form-control">{{ old('message') }}</textarea><small>Replies are visible to the user.</small></div>
@if($ticket->type === 'Content report')
<div class="form-group"><label for="resolution_type">Resolution outcome (required to resolve a content report)</label><select id="resolution_type" name="resolution_type" class="form-control"><option value="">Choose outcome…</option>@foreach(\App\Models\SupportTicket::RESOLUTIONS as $resolution)<option value="{{ $resolution }}" @selected(old('resolution_type', $ticket->resolution_type) === $resolution)>{{ str_replace('_', ' ', ucfirst($resolution)) }}</option>@endforeach</select>@error('resolution_type')<div class="alert alert-danger" role="alert">{{ $message }}</div>@enderror</div>
@if($ticket->content_type === 'question')<div class="form-group form-check"><input type="checkbox" class="form-check-input" id="unpublish_question" name="unpublish_question" value="1"><label class="form-check-label" for="unpublish_question">Also unpublish the reported question and send it back for review</label></div>@endif
@endif
<div class="form-group"><label for="status">Status</label><select id="status" name="status" class="form-control">@foreach(\App\Models\SupportTicket::STATUSES as $status)<option @selected(old('status', $ticket->status) === $status)>{{ $status }}</option>@endforeach</select></div>
<button class="btn btn-primary">Save Update</button>
</form>
@endsection
