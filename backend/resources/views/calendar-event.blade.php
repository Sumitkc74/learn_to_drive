@php($isNextEvent = isset($nextEventKey) && $nextEventKey !== null && ($event['kind'].'-'.$event['id'].'-'.$event['start']) === $nextEventKey)
<article @class(['cal-event','cal-next-event'=>$isNextEvent])>
    <div>
        <strong>{{ substr($event['start'],11) }} – {{ substr($event['end'],0,10)===$day ? substr($event['end'],11) : $event['end'] }}</strong>
        @if($isNextEvent)<span class="cal-tag cal-next-tag" data-status="{{ $event['status'] }}">{{ __('Next upcoming') }}</span>@endif
        <span class="cal-tag" data-status="{{ $event['status'] }}">{{ __($event['status']) }}</span>
        @if(!empty($event['recurring']))<span class="cal-tag" data-status="Recurring">{{ __('Recurring') }}</span>@endif
    </div>
    <div>
        @if($event['kind']!=='lesson')
            <small>{{ match($event['kind']) {'class'=>__('Batch class'),'package'=>__('Package appointment'),'request'=>__('Private session request')} }}</small>
        @endif
        <h3>{{ $event['title'] }} @if(isset($event['price'])) · {{ __('NPR') }} {{ number_format($event['price']) }}@endif</h3>
        <p>{{ $event['schoolName'] }} @if($event['teacher']) · {{ $event['teacher'] }}@endif</p>
        @if(!empty($event['sample']))<small>{{ __('Sample data, not provided by this school') }}</small>@endif
        @if(!empty($event['practice']))<small>{{ __('Practice mode') }}</small>@endif
    </div>
    <div class="cal-actions">
        @if($event['kind']==='lesson' && $event['future'] && $event['status']!=='Cancelled' && ($scope!=='browse' || $event['canBook']))
            @if($moving)
                <details><summary>{{ __('Reschedule lesson') }}</summary>
                    <form method="post" data-submit-once action="{{ route('learn.lessons.reschedule.save',$moving->id) }}">
                        @csrf
                        <input type="hidden" name="lesson_id" value="{{ $event['id'] }}">
                        <button class="cal-primary">{{ __('Confirm new time') }}</button>
                    </form>
                </details>
            @elseif($scope==='browse' && $event['status']==='Available')
                <details><summary>{{ __('Book this course') }}</summary>
                    @if($event['practice'])@include('learner.practice-notice',['forcePractice'=>true])@endif
                    <form method="post" data-submit-once action="{{ route('learn.lessons.book',$event['id']) }}">@csrf
                        <button class="cal-primary">{{ __('Confirm course booking') }}</button>
                    </form>
                </details>
            @elseif($scope==='browse' && !$event['own'])
                <a href="{{ route('learn.lessons',['date'=>$day,'availability'=>'booked','car'=>$event['car']]) }}#lesson-results">{{ __('Join waitlist') }}</a>
            @elseif(($scope==='mine' || ($scope==='browse' && $event['own'])) && $event['status']==='Booked')
                @if($scope==='mine')
                    <a href="{{ route('learn.calendar', array_merge(['reschedule'=>$event['booking'],'date'=>$day,'view'=>$view ?? 'month'], array_diff_key($filters ?? [], array_flip(['school','status'])))) }}">{{ __('Reschedule lesson') }}</a>
                    <details><summary>{{ __('Cancel booking') }}</summary>
                        <form method="post" action="{{ route('learn.lessons.cancel',$event['booking']) }}">@csrf @method('DELETE')
                            <button>{{ __('Confirm cancellation') }}</button>
                        </form>
                    </details>
                @else
                    <a href="{{ route('learn.calendar', array_merge(['date'=>$day,'view'=>'day','scope'=>'mine'], array_diff_key($filters ?? [], array_flip(['status'])))) }}">{{ __('My driving bookings') }}</a>
                @endif
            @elseif($scope==='teach' || ($admin && !\App\Support\DemoPrivacy::isDemoAdmin()))
                <details><summary>{{ __('Cancel lesson') }}</summary>
                    <p>{{ __('Cancel this lesson? Its booking and waitlist are cancelled too, and affected learners are notified.') }}</p>
                    <form method="post" action="{{ route($admin?'admin.lessons.cancel':'learn.instructor.lessons.cancel',$event['id']) }}">@csrf @method('DELETE')
                        <button>{{ __('Confirm cancellation') }}</button>
                    </form>
                </details>
            @endif
        @elseif($event['kind']==='request' && in_array($scope,['teach','mine']))
            <a href="{{ route($scope==='teach'?'learn.instructor.lessons':'learn.private-lessons') }}">{{ __('Private session requests') }}</a>
        @endif
        @if($event['kind']==='class' && $event['future'] && $event['status']!=='Cancelled' && in_array($scope,['teach','school']))
            <details><summary>{{ __('Cancel class') }}</summary>
                <form method="post" action="{{ route('learn.school.action',[$event['school'],'cancel-session']) }}">
                    @csrf
                    <input type="hidden" name="session_id" value="{{ $event['id'] }}">
                    <button>{{ __('Confirm cancellation') }}</button>
                </form>
            </details>
        @endif
        @if($scope==='school' || ($scope==='teach' && $event['kind']==='class'))
            <a href="{{ route('learn.school.partner',$event['school']) }}">{{ __('My school') }}</a>
        @endif
    </div>
</article>
