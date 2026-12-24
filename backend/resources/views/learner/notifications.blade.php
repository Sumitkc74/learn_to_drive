@extends('learner.layout')
@section('title',__('Notifications'))
@section('content')
<div class="page-heading"><h1>{{ __('Notifications') }}</h1><p>{{ __('Only things about you: your bookings, Premium and payments, ticket replies, exam notices and app updates.') }}</p></div>
@if(\App\Services\WebPushSender::publicKey())
<div class="empty" data-push-panel data-vapid-public-key="{{ \App\Services\WebPushSender::publicKey() }}" data-endpoint="{{ route('learn.push-subscriptions.store') }}" data-csrf="{{ csrf_token() }}" data-on-label="{{ __('Turn on device notifications') }}" data-off-label="{{ __('Turn off device notifications') }}" data-on-text="{{ __('Device notifications are on for this device.') }}" data-denied-text="{{ __('Notifications are blocked in your browser settings.') }}">
<p>{{ __('Get booking and reminder alerts on this device, even when the site is closed. You can turn this off any time.') }}</p>
<button class="button secondary" type="button" data-push-button>{{ __('Turn on device notifications') }}</button>
<p data-push-status role="status"></p>
</div>
<script src="{{ asset('js/push-notifications.js').'?v='.filemtime(public_path('js/push-notifications.js')) }}" defer></script>
@endif
<form method="post" action="{{ route('learn.notifications.read-all') }}">@csrf<button class="button secondary" type="submit">{{ __('Mark all as read') }}</button></form>
@forelse($notifications as $n)<a class="notice-row @if(is_null($n->read_at)) unread @endif" href="{{ route('learn.notifications.open',$n->id) }}"><span class="notice-row-title">{{ $n->message }}@if(is_null($n->read_at))<span class="notice-new">{{ __('New') }}</span>@endif</span><span class="notice-row-date">{{ \Carbon\Carbon::parse($n->created_at)->timezone('Asia/Kathmandu')->format('d M Y') }}</span></a>@empty<div class="empty">{{ __('No notifications yet.') }}</div>@endforelse
{{ $notifications->links('pagination::simple-default') }}
@endsection
