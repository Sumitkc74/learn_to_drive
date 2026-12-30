<div class="ltd-panel ltd-activity mb-4">
    <div class="d-flex justify-content-between align-items-center"><h2 class="ltd-panel__title">Failed Study Chats @if($chatFailures->isNotEmpty())<span class="badge badge-danger">{{ $chatFailures->count() }} shown</span>@endif</h2></div>
    <p class="text-muted small mb-2">Learner Premium chat turns that failed, with the reason the chat gave up. The live site has no readable log, so this is where a failure explains itself.</p>
    @if($chatFailures->isEmpty())<p class="ltd-activity__empty">No failed study chats.</p>@else
    <ul class="ltd-activity__list">@foreach($chatFailures as $turn)<li><span class="ltd-activity__item"><span class="ltd-activity__icon"><i class="fas fa-comment-slash"></i></span><span class="ltd-activity__body"><span class="ltd-activity__type">{{ $turn->user?->name ?? 'Unknown learner' }} · {{ $turn->user?->email ?? '' }}</span><span class="ltd-activity__label">{{ $turn->message }}</span><span class="d-block small text-danger">{{ \App\Support\AiFailureReason::display($turn->error) }}</span></span><span class="ltd-activity__time">{{ \App\Support\NepalTime::format($turn->created_at, 'M j, Y g:i A') }}</span></span></li>@endforeach</ul>
    @endif
</div>
