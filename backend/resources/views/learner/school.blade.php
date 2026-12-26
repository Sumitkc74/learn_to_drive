@extends('learner.layout')
@section('title', $school->name)
@section('description', __(':school in :address. See instructors, cars, class packages, and available courses.', ['school' => $school->name, 'address' => $school->address ?: 'Nepal']))
@section('content')
<div class="page-heading school-heading"><a class="school-back" href="{{ route('learn.schools') }}">← {{ __('Back to schools') }}</a><h1>{{ $school->name }}</h1>@if($school->address)<p class="muted">{{ $school->address }}</p>@endif
@include('learner.school-source', ['school' => $school])<p><a href="{{ route('learn.report', ['school', $school->id]) }}">{{ __('Report incorrect school information') }}</a></p></div>
<section class="card">
    <div class="school-detail-top">
    <div class="school-detail-media">
        @include('learner.school-carousel', ['school' => $school, 'eagerCarousel' => true])
    </div>
    <div class="school-detail-side">
    @auth
    @if($enrollment && $enrollment->isEnrollmentActive())
    <section class="school-detail-section">
    <p class="school-detail-note"><strong>{{ __('Enrolled') }} · {{ __('Active') }}</strong>@if($enrollment->isPracticeBooking()) · {{ __('Practice enrollment') }}@endif — {{ __('Premium access is included while your enrollment is active.') }}</p>
    </section>
    @elseif(!$isMember)
    <section class="school-detail-section">
    <form method="post" data-submit-once action="{{ route('learn.schools.enroll', $school->id) }}" class="stack">@csrf
        @include('learner.practice-notice', ['school' => $school])
        <p>{{ __('Enrollment') }}: Rs {{ rtrim(rtrim(number_format($school->effectiveEnrollmentFeePaisa() / 100, 2), '0'), '.') }} · {{ __('Premium access is included while your enrollment is active.') }}</p>
        <div><button class="button small">{{ __($school->isPracticeBooking() ? 'Enroll and simulate payment' : 'Enroll') }}</button></div>
    </form>
    </section>
    @endif
    @endauth
    @if($school->phone || $school->email || ($school->latitude !== null && $school->longitude !== null))
    <section class="school-detail-section">
        <h2 class="school-staff-heading">{{ __('Contact') }}</h2>
        <ul class="school-contact-list">
        @if($school->phone)<li class="school-phone"><a href="tel:{{ preg_replace('/[^+0-9]/', '', $school->phone) }}">{{ $school->phone }}</a> <a class="directory-pill school-call" href="tel:{{ preg_replace('/[^+0-9]/', '', $school->phone) }}" aria-label="{{ __('Call school') }}" title="{{ __('Call school') }}">@include('learner.icon', ['icon' => 'phone'])</a></li>@endif
        @if($school->email)<li><a href="mailto:{{ $school->email }}">{{ $school->email }}</a></li>@endif
        @if($school->latitude !== null && $school->longitude !== null)
        <li><a href="https://www.openstreetmap.org/directions?to={{ rawurlencode($school->latitude.','.$school->longitude) }}" target="_blank" rel="noopener noreferrer">{{ __('Get directions') }} &#8599;</a></li>
        @endif
        </ul>
    </section>
    @endif
    <section class="school-detail-section">
    @if(isset($upcomingCourseCount) && $upcomingCourseCount < 1)
    <p class="school-detail-note" role="status">{{ __('No upcoming courses at :school right now', ['school' => $school->name]) }}.</p>
    <div class="school-detail-actions"><a class="button" href="{{ route('learn.private-lessons', ['school' => $school->id]) }}">{{ __('Request a private session') }}</a></div>
    @else
    <div class="school-detail-actions"><a class="button" href="{{ route('learn.private-lessons', ['school' => $school->id]) }}">{{ __('Request a private session') }}</a><a class="button secondary" href="{{ route('learn.lessons', ['school' => $school->id]) }}">{{ __('View available courses') }}</a></div>
    @endif
    </section>
<section class="school-detail-section">
    <h2 class="school-staff-heading">{{ __('Instructors') }}</h2>
    @if($school->isPracticeBooking())<p class="directory-muted">{{ __('Practice mode: instructor names are demo staff for trying bookings. They are not confirmed by the school.') }}</p>@endif
    @if($instructors->isNotEmpty())
    <ul class="school-staff-list">
        @foreach($instructors as $instructor)
        @php $car = $vehicles->firstWhere('instructor_id', $instructor->id); @endphp
        <li><span class="school-staff-name">{{ $instructor->name }}</span>@if($car)<span class="school-staff-detail">{{ $car->name }}@if($car->transmission) · {{ __($car->transmission) }}@endif</span>@endif</li>
        @endforeach
    </ul>
    @else
    <p class="muted">{{ __('No instructors listed yet.') }}</p>
    @endif
</section>
<section class="school-detail-section">
    <h2 class="school-staff-heading">{{ __('Vehicles') }}</h2>
    @if($school->isPracticeBooking())<p class="directory-muted">{{ __('Practice mode: cars shown are demo vehicles, not the school\'s confirmed fleet.') }}</p>@endif
    @if($vehicles->isNotEmpty())
    <ul class="school-staff-list">
        @foreach($vehicles as $vehicle)
        {{-- Public profile shows the car, not its plate, like the booking pages. --}}
        <li><span class="school-staff-name">{{ $vehicle->name }}</span>@if($vehicle->transmission || $vehicle->instructor)<span class="school-staff-detail">{{ collect([$vehicle->transmission ? __($vehicle->transmission) : null, $vehicle->instructor?->name])->filter()->implode(' · ') }}</span>@endif</li>
        @endforeach
    </ul>
    @else
    <p class="muted">{{ __('No vehicles listed yet.') }}</p>
    @endif
</section>
    </div>
    </div>
</section>
<section class="card stack">
    <h2>{{ __('Class packages') }}</h2>
    @if($school->isPracticeBooking())<p class="directory-muted">{{ __('Practice mode: prices are demo prices. Payment is simulated and no real seat is reserved. Confirm the real price with the school.') }}</p>@endif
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
@unless($school->isPartner())
<section class="card stack">
    <h2>{{ __('Is this your school?') }}</h2>
    <p>{{ __('This is a directory listing. If you run this school, claim it so you can manage its page, instructors, cars and prices. An admin checks your claim first; nothing changes until it is approved.') }}</p>
    @auth
    <form method="post" action="{{ route('learn.schools.claim', $school->id) }}" class="stack">@csrf
        <label>{{ __('Your role at the school') }}<input type="text" name="claim_role" maxlength="80" required value="{{ old('claim_role') }}" autocomplete="organization-title"></label>
        <label>{{ __('Contact phone') }}<input type="tel" name="claim_phone" maxlength="30" required value="{{ old('claim_phone') }}" autocomplete="tel"></label>
        <label>{{ __('How can we check you represent this school?') }}<textarea name="claim_proof" rows="3" minlength="20" maxlength="1000" required aria-describedby="claim-proof-help">{{ old('claim_proof') }}</textarea><small class="field-help" id="claim-proof-help">{{ __('At least 20 characters.') }}</small></label>
        <p class="directory-muted">{{ __('For example: we can call the phone number on this listing, or you can show a registration document. Do not send passwords.') }}</p>
        <div><button class="button small" type="submit">{{ __('Claim this listing') }}</button></div>
    </form>
    @else
    <p><a href="{{ route('learn.login') }}">{{ __('Sign in to claim this listing') }}</a></p>
    @endauth
</section>
@endunless
<script src="{{ asset('js/school-dialog.js').'?v='.filemtime(public_path('js/school-dialog.js')) }}" defer></script>
@endsection
