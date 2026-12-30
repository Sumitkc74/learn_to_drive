<details class="notice-bell">
<summary aria-label="{{ __('Notifications') }}@if(!is_null($learnerNotifications['unread']) && $learnerNotifications['unread'] > 0) — {{ trans_choice(':count unread notification|:count unread notifications', $learnerNotifications['unread'], ['count' => $learnerNotifications['unread']]) }}@endif">@include('learner.icon',['icon'=>'bell'])@if(!is_null($learnerNotifications['unread']) && $learnerNotifications['unread'] > 0)<span class="notice-badge">{{ $learnerNotifications['unread'] > 99 ? '99+' : $learnerNotifications['unread'] }}</span>@endif</summary>
<div class="account-menu-panel notice-panel">
<div class="notice-panel-head"><strong>{{ __('Notifications') }}</strong>@auth<form method="post" action="{{ route('learn.notifications.read-all') }}">@csrf<button type="submit">{{ __('Mark all as read') }}</button></form>@endauth</div>
@auth
@forelse($learnerNotifications['notifications'] as $n)<a class="notice-row @if(is_null($n->read_at)) unread @endif" href="{{ route('learn.notifications.open',$n->id) }}"><span class="notice-row-title">{{ $n->message }}@if(is_null($n->read_at))<span class="notice-new">{{ __('New') }}</span>@endif</span><span class="notice-row-date">{{ \Carbon\Carbon::parse($n->created_at)->timezone('Asia/Kathmandu')->format('d M Y') }}</span></a>@empty<p class="muted notice-empty">{{ __('No notifications yet.') }}</p>@endforelse
<a class="notice-view-all" href="{{ route('learn.notifications') }}">{{ __('View all notifications') }} →</a>
@else
@forelse($learnerNotifications['notices'] as $notice)<a class="notice-row" href="{{ route('learn.detail',['notice',$notice->id]) }}"><span class="notice-row-title">{{ \App\Support\LearnerContent::text($notice,'title') }}</span><span class="notice-row-date">{{ $notice->displayDate() ? $notice->displayDate()->copy()->timezone('Asia/Kathmandu')->format('d M Y') : __($notice->displayDateLabel()) }}</span><span class="notice-row-snippet">{{ \Illuminate\Support\Str::limit(strip_tags(\App\Support\LearnerContent::text($notice,'description')),90) }}</span></a>@empty<p class="muted notice-empty">{{ __('No notices yet.') }}</p>@endforelse
<a class="notice-view-all" href="{{ route('learn.library','notice') }}">{{ __('View all notices') }} →</a>
@endauth
</div>
</details>
