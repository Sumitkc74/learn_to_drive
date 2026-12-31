@extends($admin ? 'admin.layout.master' : 'learner.layout')
@section('title', __('Lesson calendar'))
@section($admin ? 'page-style' : 'head')
<link rel="stylesheet" href="{{ asset('css/calendar.css').'?v='.filemtime(public_path('css/calendar.css')) }}">
@endsection
@section('content')
@php
    $anchor = \Carbon\CarbonImmutable::parse($date, 'Asia/Kathmandu')->locale(app()->getLocale());
    $first = $anchor->modify($start);
    $last = $anchor->modify($end)->subDay();
    $step = match($view) {'week'=>'Week', 'day'=>'Day', default=>'MonthNoOverflow'};
    $url = fn ($changes = []) => route($admin ? 'admin.lessons.calendar' : 'learn.calendar',
        array_replace(['date'=>$date,'view'=>$view,'scope'=>$scope,'reschedule'=>$moving?->id], $filters, $changes));
    $titles = ['browse'=>__('Available courses'),'mine'=>__('My calendar'),'school'=>__('My school'),'teach'=>__('Teaching'),'admin'=>__('Lessons')];
    $views = ['month'=>__('Month'),'week'=>__('Week'),'day'=>__('Day'),'agenda'=>__('Agenda')];
    $byDate = $events->groupBy(fn ($event) => substr($event['start'],0,10));
    $selected = $byDate->get($date, collect());
    $days = $view === 'agenda' ? $byDate : collect([$date=>$selected]);
    $dateLink = fn ($key) => $url(['date'=>$key]).'#cal-details';
    $statuses = ['Available','Booked','Pending','Recurring','Completed','Cancelled','Scheduled','Seat held','Past'];
    // Next upcoming event inside the displayed period, after filters:
    // start strings are Nepal-time 'Y-m-d H:i', so they compare
    // directly against the current Nepal time. Cancelled, completed
    // and past events are never "next", even later today.
    $nowNepal = \Carbon\CarbonImmutable::now('Asia/Kathmandu')->format('Y-m-d H:i');
    $upcoming = $events->filter(fn ($event) => $event['start'] > $nowNepal
        && ! in_array($event['status'], ['Cancelled', 'Completed', 'Past'], true))->values();
    $nextEvent = $upcoming->first();
    $nextDay = $nextEvent ? substr($nextEvent['start'], 0, 10) : null;
    $nextEventKey = $nextEvent ? $nextEvent['kind'].'-'.$nextEvent['id'].'-'.$nextEvent['start'] : null;
@endphp
<div class="lesson-cal">
    <div class="cal-heading">
        <div><small>{{ __('Nepal time') }} · UTC+05:45</small><h1>{{ __('Lesson calendar') }}</h1></div>
        @if($moving)
            <a href="{{ route('learn.calendar', array_merge(['scope'=>'mine','view'=>$view,'date'=>$moving->lesson->starts_at->copy()->timezone('Asia/Kathmandu')->toDateString()], array_diff_key($filters, array_flip(['school','status'])))) }}">{{ __('My calendar') }}</a>
        @elseif($admin)
            <a href="{{ route('admin.lessons.index') }}">{{ __('Lessons') }}</a>
        @else
            <nav class="cal-links" aria-label="{{ __('Lesson calendar') }}">
                @foreach($scopes as $key)
                    {{-- Keep school/instructor/car filters across scopes;
                         status is cleared because a status that exists in
                         one scope (e.g. Available) may not in another. --}}
                    <a href="{{ $url(['scope'=>$key,'status'=>null]) }}" @if($scope===$key) aria-current="page" @endif>{{ $titles[$key] }}</a>
                @endforeach
            </nav>
        @endif
    </div>
    @if($moving)
        <div class="cal-panel">
            <h2>{{ __('Reschedule lesson') }} &middot; {{ $moving->lesson->vehicle->school->name }}</h2>
            <p>{{ $moving->lesson->starts_at->copy()->timezone('Asia/Kathmandu')->format('Y-m-d H:i') }} &middot; {{ __('NPR') }} {{ number_format($moving->lesson->price_npr) }}</p>
            <p>{{ __('Choose an available lesson at the same school and price. Your receipt and payment stay attached to your booking.') }}</p>
        </div>
    @endif
    <section class="cal-panel cal-next-summary" aria-labelledby="cal-next-title">
        <div>
            <h2 id="cal-next-title">{{ __('Next upcoming') }}</h2>
            @if($nextEvent)
                <p><strong>{{ $anchor->modify($nextDay)->translatedFormat('D, j M Y') }} · {{ substr($nextEvent['start'], 11) }}–{{ substr($nextEvent['end'], 11) }}</strong>
                <span class="cal-tag" data-status="{{ $nextEvent['status'] }}">{{ __($nextEvent['status']) }}</span></p>
                <p>{{ $nextEvent['title'] }} · {{ $nextEvent['schoolName'] }}@if($nextEvent['teacher']) · {{ $nextEvent['teacher'] }}@endif</p>
                <p class="cal-next-count">{{ trans_choice(':count upcoming in this view|:count upcoming in this view', $upcoming->count(), ['count' => $upcoming->count()]) }}</p>
            @else
                <p>{{ __('No upcoming lessons in this view.') }}</p>
            @endif
        </div>
        @if($nextEvent)
            <a class="cal-primary cal-next-open" href="{{ $url(['date' => $nextDay, 'view' => 'day']) }}#cal-details">{{ __('Open next upcoming') }}</a>
        @endif
    </section>
    <section class="cal-panel" aria-label="{{ $views[$view] }}">
        <div class="cal-tools">
            <div class="cal-switch">
                <a aria-label="{{ __('Previous') }}" href="{{ $url(['date'=>$anchor->{'sub'.$step}()->toDateString()]) }}">‹</a>
                <a href="{{ $url(['date'=>$today]) }}">{{ __('Today') }}</a>
                <a aria-label="{{ __('Next') }}" href="{{ $url(['date'=>$anchor->{'add'.$step}()->toDateString()]) }}">›</a>
            </div>
            <h2>{{ match($view) {'week'=>$first->translatedFormat('j M').' – '.$last->translatedFormat('j M Y'), 'day'=>$anchor->translatedFormat('D, j M Y'), default=>$anchor->translatedFormat('F Y')} }}</h2>
            <nav class="cal-switch" aria-label="{{ __('Calendar view') }}">
                @foreach($views as $key=>$label)
                    <a href="{{ $url(['view'=>$key]) }}" @if($view===$key) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
        </div>
        <details class="cal-filter-panel">
            <summary>{{ __('Filters') }} &middot; {{ $anchor->translatedFormat('j M Y') }}
                @foreach($filters as $key=>$value)
                    <strong>{{ $key==='status' ? __($value) : ($options[$key][$value] ?? '#'.$value) }}</strong>
                @endforeach
            </summary>
            <form class="cal-filters" method="get" action="{{ url()->current() }}">
                @if($moving)<input type="hidden" name="reschedule" value="{{ $moving->id }}">@endif
                <input type="hidden" name="view" value="{{ $view }}"><input type="hidden" name="scope" value="{{ $scope }}">
                <label>{{ __('Choose date') }}<input name="date" type="date" value="{{ $date }}" required></label>
                @foreach(['school'=>__('School'),'instructor'=>__('Instructor'),'car'=>__('Car'),'status'=>__('Status')] as $key=>$label)
                    @continue($moving && in_array($key,['school','status']))
                    @php $choices = $key === 'status' ? array_combine($statuses, array_map(fn ($s) => __($s), $statuses)) : $options[$key]; @endphp
                    <label>{{ $label }}<select name="{{ $key }}">
                        <option value="">{{ __('All') }}</option>
                        @if(isset($filters[$key]) && !isset($choices[$filters[$key]]))
                            <option selected value="{{ $filters[$key] }}">#{{ $filters[$key] }}</option>
                        @endif
                        @foreach($choices as $id=>$name)<option value="{{ $id }}" @selected(($filters[$key] ?? '') == $id)>{{ $name }}</option>@endforeach
                    </select></label>
                @endforeach
                <button class="cal-primary">{{ __('Apply') }}</button>
                @if($moving ? isset($filters['car']) || isset($filters['instructor']) : $filters)<a href="{{ $url(array_fill_keys(array_keys($filters),null)) }}">{{ __('Clear') }}</a>@endif
            </form>
        </details>
        @if($truncated)<p role="alert">{{ __('Some events are hidden. Open a week or day to see more.') }}</p>@endif
        @if($view==='month')
            <div class="cal-month">
                @for($i=0;$i<7;$i++)<strong>{{ $first->startOfWeek(0)->addDays($i)->translatedFormat('D') }}</strong>@endfor
                @for($d=$first->startOfWeek(0);$d<=$last->endOfWeek(6);$d=$d->addDay())
                    @php
                        $key = $d->toDateString();
                        $items = $byDate->get($key,collect());
                    @endphp
                    <a href="{{ $dateLink($key) }}" @class(['cal-cell','cal-out'=>$d->month!==$anchor->month,'cal-selected'=>$key===$date,'cal-next-cell'=>$key===$nextDay])
                       aria-label="{{ $d->translatedFormat('l, j F Y') }}{{ $items->count() ? ', '.$items->count().' '.__('Lessons') : '' }}{{ $key===$nextDay ? ', '.__('next upcoming') : '' }}" @if($key===$today) aria-current="date" @endif>
                        <span><b>{{ $d->day }}</b>@if($items->count())<small>{{ $items->count() }}</small>@endif</span>
                        @foreach($items->take(2) as $item)
                            <em class="cal-tag" data-status="{{ $item['status'] }}">{{ substr($item['start'],11) }} {{ $item['title'] }}</em>
                        @endforeach
                    </a>
                @endfor
            </div>
        @elseif($view==='week')
            <div class="cal-scroll" role="region" aria-label="{{ __('Week') }}" tabindex="0">
                <table class="cal-week">
                    <thead><tr><th scope="col">{{ __('Nepal time') }}</th>
                        @for($d=$first;$d<=$last;$d=$d->addDay())
                            <th scope="col"><a href="{{ $dateLink($d->toDateString()) }}" @if($d->toDateString()===$date) aria-current="date" @endif>{{ $d->translatedFormat('D j') }}</a></th>
                        @endfor
                    </tr></thead>
                    <tbody>
                    @foreach($events->groupBy(fn ($e)=>substr($e['start'],11,2))->sortKeys() as $hour=>$group)
                        <tr><th scope="row">{{ $hour }}:00</th>
                        @for($d=$first;$d<=$last;$d=$d->addDay())
                            <td>@foreach($group as $item)
                                @if(str_starts_with($item['start'],$d->toDateString()))
                                    <a @class(['cal-tag','cal-next-tag'=>($item['kind'].'-'.$item['id'].'-'.$item['start'])===$nextEventKey]) data-status="{{ $item['status'] }}" href="{{ $dateLink($d->toDateString()) }}">{{ substr($item['start'],11) }} {{ $item['title'] }}</a>
                                @endif
                            @endforeach</td>
                        @endfor</tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @if(in_array($view,['month','week']))
            <div class="cal-key">
                @foreach($events->pluck('status')->unique() as $status)<span class="cal-tag" data-status="{{ $status }}">{{ __($status) }}</span>@endforeach
            </div>
        @endif
    </section>
    <div id="cal-details" tabindex="-1">
        @if($scope==='teach')
            @if($vehicles->isNotEmpty() && $date >= $today)
                <details class="cal-panel" @if(old('lesson_vehicle_id')) open @endif>
                    <summary>{{ __('Publish a lesson time') }} &middot; {{ $anchor->translatedFormat('j M Y') }}</summary>
                    @include('school.publish-lesson', ['initialSlot'=>$date.'T09:00', 'initialCar'=>$filters['car'] ?? null])
                </details>
            @endif
            <nav class="cal-links" aria-label="{{ __('Teaching') }}">
                <a href="{{ route('learn.instructor.lessons') }}">{{ __('My vehicles and lesson times') }}</a>
                <a href="{{ route('learn.instructor.lessons') }}#recurring">{{ __('Recurring schedule') }}</a>
            </nav>
        @endif
        @if($date >= $today)
            @foreach($batches as $schoolId=>$group)
                <details class="cal-panel" @if($group->contains('id',old('batch_id'))) open @endif>
                    <summary>{{ __('Schedule class') }} &middot; {{ $group->first()->school_name }} &middot; {{ $anchor->translatedFormat('j M Y') }}</summary>
                    <form class="stack" method="post" action="{{ route('learn.school.action',[$schoolId,'session']) }}" data-edit-form>
                        @csrf
                        <label>{{ __('Batch') }}<select name="batch_id" required>
                            @foreach($group as $batch)<option value="{{ $batch->id }}" @selected(old('batch_id')==$batch->id)>{{ $batch->name }}</option>@endforeach
                        </select></label>
                        <label>{{ __('Start (Nepal time)') }}<input type="datetime-local" name="starts_at" required value="{{ old('starts_at',$date.'T09:00') }}"></label>
                        <label>{{ __('Duration in minutes') }}<input type="number" name="duration" min="15" max="240" value="{{ old('duration',60) }}" required></label>
                        <label>{{ __('Weekly occurrences (1–12)') }}<input type="number" name="weeks" min="1" max="12" value="{{ old('weeks',1) }}" required></label>
                        <label>{{ __('Meeting point') }}<input name="location" maxlength="255" required value="{{ old('location') }}"></label>
                        <button class="cal-primary">{{ __('Schedule class') }}</button>
                    </form>
                </details>
            @endforeach
        @endif
        @if($scope==='school')
            <a href="{{ route('learn.school.centre') }}">{{ __('School centre') }}</a>
        @endif
        @forelse($days as $day=>$items)
            <h2>{{ $anchor->modify($day)->translatedFormat('l, j F Y') }} · {{ $items->count() }}</h2>
            @forelse($items as $event)
                @include('calendar-event')
            @empty
                <p>{{ __('No lessons on this date.') }}</p>
                @if($scope==='mine')<a href="{{ $url(['scope'=>'browse','status'=>null]) }}">{{ __('Browse courses') }}</a>@endif
            @endforelse
        @empty
            <p>{{ __('No lessons match these filters.') }}</p>
        @endforelse
    </div>
</div>
@endsection
