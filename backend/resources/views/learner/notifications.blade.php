@extends('learner.layout')
@section('title',__('Notifications'))
@section('content')
<div class="page-heading"><h1>{{ __('Notifications') }}</h1><p>{{ __('Only things about you: your bookings, Premium and payments, ticket replies, exam notices and app updates.') }}</p></div>
<form method="post" action="{{ route('learn.notifications.read-all') }}">@csrf<button class="button secondary" type="submit">{{ __('Mark all as read') }}</button></form>
@forelse($notifications as $n)<a class="notice-row @if(is_null($n->read_at)) unread @endif" href="{{ route('learn.notifications.open',$n->id) }}"><span class="notice-row-title">{{ $n->message }}@if(is_null($n->read_at))<span class="notice-new">{{ __('New') }}</span>@endif</span><span class="notice-row-date">{{ \Carbon\Carbon::parse($n->created_at)->timezone('Asia/Kathmandu')->format('d M Y') }}</span></a>@empty<div class="empty">{{ __('No notifications yet.') }}</div>@endforelse
{{ $notifications->links('pagination::simple-default') }}
@endsection
