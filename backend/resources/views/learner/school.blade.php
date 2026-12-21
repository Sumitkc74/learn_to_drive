@extends('learner.layout')
@section('title', $school->name)
@section('content')
<p><a href="{{ route('learn.schools') }}">← {{ __('Back to schools') }}</a></p>
<div class="page-heading"><h1>{{ $school->name }}</h1>@if($school->address)<p class="muted">{{ $school->address }}</p>@endif</div>
<style>.school-logo{width:min(640px,100%);aspect-ratio:4/3;object-fit:cover;border-radius:12px;display:block;margin-bottom:12px}.school-logo-fallback{display:grid;place-items:center;width:64px;height:64px;border-radius:12px;background:#ffde17;color:#292929;font-size:28px;font-weight:800;margin-bottom:12px}.school-gallery{display:flex;overflow-x:auto;scroll-snap-type:x mandatory;gap:10px;margin-top:16px;padding-bottom:8px}.school-gallery img,.school-gallery video{flex:0 0 min(82%,520px);height:300px;object-fit:cover;border-radius:12px;scroll-snap-align:start}.school-phone{display:flex;align-items:center;gap:10px}.school-call{display:inline-grid;place-items:center;width:38px;height:38px;border:1px solid var(--line,#ddd);border-radius:50%;color:inherit}.school-call svg{width:18px;height:18px}</style>
<section class="card stack">
    @if($school->logoUrl())<img class="school-logo" src="{{ $school->logoUrl() }}" alt="{{ $school->name }} logo" loading="lazy">@else<span class="school-logo-fallback" aria-hidden="true">{{ mb_strtoupper(mb_substr($school->name, 0, 1)) }}</span>@endif
    @auth
    @if($enrollment && $enrollment->isEnrollmentActive())
    <p><strong>{{ __('Enrolled') }} · {{ __('Active') }}</strong>@if($enrollment->isPracticeBooking()) · {{ __('Practice enrollment') }}@endif — {{ __('Premium access is included while your enrollment is active.') }}</p>
    @elseif(!$isMember)
    <form method="post" data-submit-once action="{{ route('learn.schools.enroll', $school->id) }}" class="stack">@csrf
        @include('learner.practice-notice', ['school' => $school])
        <p>{{ __('Enrollment') }}: Rs {{ rtrim(rtrim(number_format($school->effectiveEnrollmentFeePaisa() / 100, 2), '0'), '.') }} · {{ __('Premium access is included while your enrollment is active.') }}</p>
        <div><button class="button small">{{ __($school->isPracticeBooking() ? 'Enroll and simulate payment' : 'Enroll') }}</button></div>
    </form>
    @endif
    @endauth
    @if($school->phone)<p class="school-phone"><a href="tel:{{ preg_replace('/[^+0-9]/', '', $school->phone) }}">{{ $school->phone }}</a> <a class="school-call" href="tel:{{ preg_replace('/[^+0-9]/', '', $school->phone) }}" aria-label="{{ __('Call school') }}" title="{{ __('Call school') }}">@include('learner.icon', ['icon' => 'phone'])</a></p>@endif
    @if($school->email)<p><a href="mailto:{{ $school->email }}">{{ $school->email }}</a></p>@endif
    @if($school->latitude !== null && $school->longitude !== null)
        <p><a href="https://www.openstreetmap.org/directions?to={{ rawurlencode($school->latitude.','.$school->longitude) }}" target="_blank" rel="noopener noreferrer">{{ __('Get directions') }} &#8599;</a></p>
    @endif
    @if($school->getMedia(\App\Support\SchoolMedia::GALLERY_COLLECTION)->isNotEmpty())
    <div class="school-gallery">
        @foreach($school->getMedia(\App\Support\SchoolMedia::GALLERY_COLLECTION) as $media)
            @if(\App\Support\SchoolMedia::isVideo($media))
                <video src="{{ $media->getUrl() }}" controls preload="none"></video>
            @else
                <img src="{{ $media->getUrl() }}" alt="" loading="lazy">
            @endif
        @endforeach
    </div>
    @endif
    @if(isset($upcomingCourseCount) && $upcomingCourseCount < 1)
    <p class="muted" role="status">{{ __('No upcoming courses at :school right now', ['school' => $school->name]) }}.</p>
    <p><a class="button" href="{{ route('learn.private-lessons', ['school' => $school->id]) }}">{{ __('Request a private session') }}</a></p>
    @else
    <p><a class="button" href="{{ route('learn.private-lessons', ['school' => $school->id]) }}">{{ __('Request a private session') }}</a> <a class="button secondary" href="{{ route('learn.lessons', ['school' => $school->id]) }}">{{ __('View available courses') }}</a></p>
    @endif
</section>
<section class="card stack">
    <h2>{{ __('Class packages') }}</h2>
    <p>{{ __('14 days') }} — @if($school->packagePricePaisa(14) === null)<span class="muted">{{ __('Price not set yet') }}</span>@elseif($school->packagePricePaisa(14) === 0){{ __('Free') }}@else Rs {{ rtrim(rtrim(number_format($school->packagePricePaisa(14) / 100, 2), '0'), '.') }}@endif
    · {{ __('30 days') }} — @if($school->packagePricePaisa(30) === null)<span class="muted">{{ __('Price not set yet') }}</span>@elseif($school->packagePricePaisa(30) === 0){{ __('Free') }}@else Rs {{ rtrim(rtrim(number_format($school->packagePricePaisa(30) / 100, 2), '0'), '.') }}@endif</p>
    <p>{{ trans_choice(':count seat per class|:count seats per class', $effectiveSeats, ['count' => $effectiveSeats]) }} · {{ $school->classWindowStart() }}–{{ $school->classWindowEnd() }}@foreach($school->classBreaksList() as $break) · {{ __('Break') }} {{ $break['start'] }}–{{ $break['end'] }}@endforeach</p>
    <p class="muted">{{ __('Pick a daily time and it is locked in as your appointment every day of the package. Book at least 24 hours before your first session. Your instructor may vary by availability.') }}</p>
    <form method="get" action="{{ route('learn.schools.show', $school->id) }}" class="stack">
        <label>{{ __('Package') }}
            <select name="package_days">
                <option value="14" @selected($packageDays === 14)>{{ __('14-day package') }}</option>
                <option value="30" @selected($packageDays === 30)>{{ __('30-day package') }}</option>
            </select></label>
        <label>{{ __('Session length') }}
            <select name="package_minutes">
                <option value="30" @selected($packageMinutes === 30)>{{ __('30 minutes') }}</option>
                <option value="60" @selected($packageMinutes === 60)>{{ __('1 hour') }}</option>
            </select></label>
        <label>{{ __('Start date') }}
            <input type="date" name="package_start" value="{{ $packageStart }}" min="{{ now('Asia/Kathmandu')->addDay()->toDateString() }}"></label>
        <div><button class="button small secondary" type="submit">{{ __('Check availability') }}</button></div>
    </form>
    @auth
    <form method="post" action="{{ route('learn.schools.packages', $school->id) }}" class="stack">@csrf
        @include('learner.practice-notice', ['school' => $school])
        <input type="hidden" name="days" value="{{ $packageDays }}">
        <input type="hidden" name="session_minutes" value="{{ $packageMinutes }}">
        <input type="hidden" name="start_date" value="{{ $packageStart }}">
        <fieldset>
            <legend>{{ __('Daily time') }}</legend>
            @foreach($slots as $slot)
            <label><input type="radio" name="daily_time" value="{{ $slot['time'] }}" @disabled($slot['locked'])> {{ $slot['time'] }}@if($slot['locked']) — {{ __('Locked') }}@else — {{ trans_choice(':count seat left|:count seats left', $slot['seats_left'], ['count' => $slot['seats_left']]) }}@endif</label>
            @endforeach
        </fieldset>
        <div><button class="button small">{{ __('Book package') }}</button></div>
    </form>
    @if($alternatives)
    <div class="card stack">
        <h3>{{ __('That time is locked — your options') }}</h3>
        <p>{{ __('You asked for :time (:minutes minutes) from :date.', ['time' => $alternatives['daily_time'], 'minutes' => $alternatives['session_minutes'], 'date' => $alternatives['start_date']]) }}</p>
        <ol>
            <li>
                @if($alternatives['swap_possible'])
                <form method="post" action="{{ route('learn.schools.packages.swap', $school->id) }}">@csrf
                    <input type="hidden" name="days" value="{{ $alternatives['days'] }}">
                    <input type="hidden" name="start_date" value="{{ $alternatives['start_date'] }}">
                    <input type="hidden" name="daily_time" value="{{ $alternatives['daily_time'] }}">
                    <input type="hidden" name="session_minutes" value="{{ $alternatives['session_minutes'] }}">
                    <button class="button small secondary">{{ __('Request the other learner to move') }}</button>
                </form>
                @else{{ __('Request the other learner to move') }} — {{ __('not available for this time') }}@endif
            </li>
            <li>@if($alternatives['other_vehicle_available']){{ __('Another vehicle is free, but no instructor can fit the full session at that time.') }}@else{{ __('Another vehicle was checked — none can fit the full session at that time.') }}@endif</li>
            <li>
                @if($alternatives['split_times'])
                <form method="post" action="{{ route('learn.schools.packages', $school->id) }}">@csrf
                    @include('learner.practice-notice', ['school' => $school])
                    <input type="hidden" name="days" value="{{ $alternatives['days'] }}">
                    <input type="hidden" name="start_date" value="{{ $alternatives['start_date'] }}">
                    <input type="hidden" name="daily_time" value="{{ $alternatives['daily_time'] }}">
                    <input type="hidden" name="session_minutes" value="{{ $alternatives['session_minutes'] }}">
                    <input type="hidden" name="allow_split" value="1">
                    <input type="hidden" name="split_times" value="{{ implode(',', $alternatives['split_times']) }}">
                    <button class="button small">{{ __('Book split session around the existing booking') }} ({{ $alternatives['split_times'][0] }} + {{ $alternatives['split_times'][1] }})</button>
                </form>
                @else{{ __('Split session around the existing booking is not possible for this time.') }}@endif
            </li>
            <li>
                @if($alternatives['next_available_time'])
                <form method="post" action="{{ route('learn.schools.packages', $school->id) }}">@csrf
                    @include('learner.practice-notice', ['school' => $school])
                    <input type="hidden" name="days" value="{{ $alternatives['days'] }}">
                    <input type="hidden" name="start_date" value="{{ $alternatives['start_date'] }}">
                    <input type="hidden" name="daily_time" value="{{ $alternatives['next_available_time'] }}">
                    <input type="hidden" name="session_minutes" value="{{ $alternatives['session_minutes'] }}">
                    <button class="button small secondary">{{ __('Book the next available class time') }} ({{ $alternatives['next_available_time'] }})</button>
                </form>
                @endif
                <a href="{{ route('learn.private-lessons', ['school' => $school->id]) }}">{{ __('Or request a private session') }}</a>
            </li>
        </ol>
    </div>
    @endif
    @if($myPackages->isNotEmpty())
    <h3>{{ __('My packages at this school') }}</h3>
    <ul>
        @foreach($myPackages as $myPackage)
        <li>{{ __(':days-day package', ['days' => $myPackage->days]) }}@if($myPackage->isPracticeBooking()) · {{ __('Practice package') }}@endif · {{ $myPackage->start_date->toDateString() }} · {{ $myPackage->daily_time }} {{ __('Nepal time') }} · {{ $myPackage->session_minutes }} {{ __('minutes') }} · {{ __($myPackage->status) }}
        @php($nextAppt = $myPackage->appointments->first(fn ($a) => $a->status === 'Booked' && $a->starts_at->isFuture()))
        @if($nextAppt && $nextAppt->instructor) · {{ $nextAppt->instructor->name }}@endif
        @if($nextAppt && $nextAppt->vehicle) · {{ $nextAppt->vehicle->name }}@endif
        @if($myPackage->status === 'Active')
        <form method="post" action="{{ route('learn.schools.packages.cancel', [$school->id, $myPackage->id]) }}" style="display:inline">@csrf
            <button class="button small secondary">{{ __('Cancel package') }}</button>
        </form>
        @endif</li>
        @endforeach
    </ul>
    @endif
    @if($incomingSwapRequests->isNotEmpty())
    <h3>{{ __('Swap requests for you') }}</h3>
    <ul>
        @foreach($incomingSwapRequests as $swapRequest)
        <li>
            {{ __(':name asked to book :time (:minutes minutes, :days days from :date). Your current daily time is :current.', [
                'name' => explode(' ', $swapRequest->requester->name)[0],
                'time' => $swapRequest->daily_time,
                'minutes' => $swapRequest->session_minutes,
                'days' => $swapRequest->days,
                'date' => $swapRequest->start_date->toDateString(),
                'current' => $swapRequest->conflictingPackage?->daily_time ?? '—',
            ]) }}
            <form method="post" action="{{ route('learn.schools.packages.swap.accept', [$school->id, $swapRequest->id]) }}" style="display:inline">@csrf
                <button class="button small">{{ __('Accept and move my class') }}</button>
            </form>
            <form method="post" action="{{ route('learn.schools.packages.swap.decline', [$school->id, $swapRequest->id]) }}" style="display:inline">@csrf
                <button class="button small secondary">{{ __('Decline request') }}</button>
            </form>
        </li>
        @endforeach
    </ul>
    @endif
    @if($outgoingSwapRequests->isNotEmpty())
    <h3>{{ __('Your swap requests') }}</h3>
    <ul>
        @foreach($outgoingSwapRequests as $swapRequest)
        <li>{{ __('Requested :time (:minutes minutes, :days days from :date) — :status', [
            'time' => $swapRequest->daily_time,
            'minutes' => $swapRequest->session_minutes,
            'days' => $swapRequest->days,
            'date' => $swapRequest->start_date->toDateString(),
            'status' => __($swapRequest->status),
        ]) }}</li>
        @endforeach
    </ul>
    @endif
    @else
    <p><a href="{{ route('learn.login') }}">{{ __('Sign in to book a package') }}</a></p>
    @endauth
</section>
<section class="card stack">
    <h2>{{ __('Instructors') }}</h2>
    @if($instructors->isNotEmpty())
    <ul>
        @foreach($instructors as $instructor)
        <li>{{ $instructor->name }}</li>
        @endforeach
    </ul>
    @else
    <p class="muted">{{ __('No instructors listed yet.') }}</p>
    @endif
</section>
<section class="card stack">
    <h2>{{ __('Vehicles') }}</h2>
    @if($vehicles->isNotEmpty())
    <ul>
        @foreach($vehicles as $vehicle)
        <li>{{ $vehicle->name }}@if($vehicle->registration) · {{ $vehicle->registration }}@endif @if($vehicle->transmission) · {{ $vehicle->transmission }}@endif @if($vehicle->instructor) · {{ $vehicle->instructor->name }}@endif</li>
        @endforeach
    </ul>
    @else
    <p class="muted">{{ __('No vehicles listed yet.') }}</p>
    @endif
</section>
@endsection
