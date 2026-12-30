@extends('learner.layout')
@section('title', __('Available courses'))
@section('description', __('Browse available driving courses and book a lesson with a driving school in Nepal.'))
@section('content')
<div class="page-heading"><h1>{{ __('Available courses') }}</h1><p>{{ __('Book a course with a car and instructor together. Each course is one driving session: the time shown is when it starts and ends in Nepal time, and the price is for that one session.') }}</p></div>
@if($lessons->contains(fn ($l) => ($l->vehicle->school->booking_mode ?? 'practice') !== 'live'))@include('learner.practice-notice')@endif
@if(auth()->user()?->is_demo && $lessons->contains(fn($l)=>!$l->vehicle->school->isPartner()))<p class="directory-muted">{{ __('Sample data, not provided by this school') }}</p>@endif

<p><a class="button small secondary" href="{{ route('learn.calendar', ['scope' => 'browse']) }}">{{ __('Lesson calendar') }}</a></p>
@auth<p><a href="{{ route('learn.lessons.bookings') }}">{{ __('My driving bookings') }}</a></p>@endauth
@php($schoolHasNoCourses = $school && $lessons->isEmpty() && !collect(['transmission', 'date', 'car', 'instructor'])->contains(fn ($key) => request()->filled($key)) && request('availability') !== 'booked')
@if($schoolHasNoCourses)
<section class="card" role="status">
    <p>{{ __('No upcoming courses at :school right now', ['school' => $school->name]) }}.</p>
    <p><a class="button" href="{{ route('learn.private-lessons', ['school' => $school->id]) }}">{{ __('Request a private session') }}</a></p>
</section>
@endif
<form method="get" class="filters">
    <label>{{ __('Institute') }}<select name="school"><option value="">{{ __('All institutes') }}</option>@foreach($schools as $s)<option value="{{ $s->id }}" @selected(request('school') == $s->id)>{{ $s->name }}</option>@endforeach</select></label>
    <label>{{ __('Starting date (Nepal time)') }}<input type="date" name="date" value="{{ request('date') }}"></label>
    <label>{{ __('Car') }}<select name="car"><option value="">{{ __('All cars') }}</option>@foreach($cars as $car)<option value="{{ $car->id }}" @selected((string) request('car') === (string) $car->id)>{{ $car->name }}{{ $school ? '' : ' — '.$car->school->name }}</option>@endforeach</select></label>
    <label>{{ __('Instructor') }}<select name="instructor"><option value="">{{ __('All instructors') }}</option>@foreach($instructors as $instructor)<option value="{{ $instructor->id }}" @selected((string) request('instructor') === (string) $instructor->id)>{{ $instructor->name }}</option>@endforeach</select></label>
    <label>{{ __('Availability') }}<select name="availability"><option value="available">{{ __('Available') }}</option><option value="booked" @selected(request('availability')==='booked')>{{ __('Booked — join waitlist') }}</option></select></label>
    <label>{{ __('Transmission') }}<select name="transmission"><option value="">{{ __('All') }}</option>@foreach(['Manual','Automatic'] as $type)<option value="{{ $type }}" @selected(request('transmission') === $type)>{{ __($type) }}</option>@endforeach</select></label>
    <button class="button">{{ __('Search') }}</button> <a href="{{ route('learn.lessons', $school ? ['school' => $school->id] : []) }}">{{ __('Clear') }}</a>
</form>
<nav class="directory-chips" aria-label="{{ __('View') }}"><a class="directory-pill" href="{{ request()->fullUrlWithQuery(['view' => 'list']) }}" @if(request('view') !== 'calendar') aria-current="page" @endif>{{ __('List') }}</a><a class="directory-pill" href="{{ request()->fullUrlWithQuery(['view' => 'calendar']) }}" @if(request('view') === 'calendar') aria-current="page" @endif>{{ __('Agenda') }}</a></nav>
<div class="lesson-list" id="lesson-results">@php($prevDay = null)@forelse($lessons as $lesson)
@if(request('view') === 'calendar' && $lesson->starts_at->timezone('Asia/Kathmandu')->format('Y-m-d') !== $prevDay)<h2 class="notice-date-group">{{ $lesson->starts_at->timezone('Asia/Kathmandu')->format('l, d M Y') }}</h2>@php($prevDay = $lesson->starts_at->timezone('Asia/Kathmandu')->format('Y-m-d'))@endif
<article class="card lesson-row" id="lesson-{{ $lesson->id }}">{{-- The public listing shows the car, not its plate: test-looking registrations read as fake data to visitors. --}}@include('learner.lessons.details', ['hideVehicleRegistration' => true])
    <div class="lesson-action">
    @auth
    @if(auth()->user()->id === $lesson->vehicle->instructor_id)
    <p>{{ __('You\'re teaching this course.') }}</p>
    @elseif(request('availability')==='booked')
    @if($waiting->has($lesson->id))
    <p>{{ __('You are number :position in the waitlist queue.', ['position' => $waiting[$lesson->id]['position']]) }}</p>
    @else
    <p>{{ __('Join the waitlist to be offered the seat in turn. Offers hold a seat for up to 24 hours, or until the lesson starts, whichever comes first.') }}</p>
    @endif
    @unless($waiting->has($lesson->id))
    @include('learner.practice-notice', ['school' => $lesson->vehicle->school])
    @endunless
    <form method="post" action="{{ route('learn.lessons.waitlist',$lesson->id) }}">@csrf<input type="hidden" name="action" value="{{ $waiting->has($lesson->id)?'leave':'join' }}"><button class="button">{{ $waiting->has($lesson->id)?__('Leave waitlist'):__('Join waitlist') }}</button></form>
    @else
    @php($heldForMe = isset($heldOffers[$lesson->id]) && (int) $heldOffers[$lesson->id]->user_id === auth()->id())
    @if($heldForMe)
    <p>{{ __('This seat is held for you until :time Nepal time.', ['time' => \Carbon\Carbon::parse($heldOffers[$lesson->id]->held_until)->timezone('Asia/Kathmandu')->format('d M Y H:i')]) }}</p>
    @elseif(isset($heldOffers[$lesson->id]))
    <p role="alert">{{ __('This seat is held for the next learner in line until :time Nepal time.', ['time' => \Carbon\Carbon::parse($heldOffers[$lesson->id]->held_until)->timezone('Asia/Kathmandu')->format('d M Y H:i')]) }}</p>
    @endif
    @if(isset($heldOffers[$lesson->id]) && ! $heldForMe)
    <span class="button" aria-disabled="true">{{ __('Seat held') }}</span>
    @else
    <details{{ ($openLessonId ?? null) === $lesson->id ? ' open' : '' }}><summary>{{ __($heldForMe ? 'Accept seat offer' : 'Book this course') }}</summary><p>{{ __('Confirm this course time and price before booking. The price covers this one session with the listed car and instructor. You can cancel before the course starts.') }}</p>
    @include('learner.practice-notice', ['school' => $lesson->vehicle->school])
    <form method="post" data-submit-once action="{{ route('learn.lessons.book', $lesson->id) }}">@csrf<button class="button">{{ __('Confirm course booking') }}</button></form></details>
    @endif
    @endif
    @else
    @if(isset($heldOffers[$lesson->id]) && request('availability') !== 'booked')
    <p role="alert">{{ __('This seat is held for the next learner in line until :time Nepal time.', ['time' => \Carbon\Carbon::parse($heldOffers[$lesson->id]->held_until)->timezone('Asia/Kathmandu')->format('d M Y H:i')]) }}</p>
    <span class="button" aria-disabled="true">{{ __('Seat held') }}</span>
    @else
    <a class="button" href="{{ route('learn.login', ['redirect' => request()->fullUrlWithQuery(['lesson' => $lesson->id]).'#lesson-'.$lesson->id]) }}">{{ request('availability') === 'booked' ? __('Sign in to join the waitlist') : __('Sign in to book this course') }}</a>
    @endif
    @endauth
    </div>
</article>
@empty
@if(!($schoolHasNoCourses ?? false))
@php($activeFilters = collect(['transmission','date','car','instructor'])->contains(fn ($key) => request()->filled($key)) || request('availability') === 'booked')
@php($showClear = collect(['transmission','date','car','instructor','availability'])->contains(fn ($key) => request()->filled($key)))
<section class="card">
    @if($school)
        @if(request('transmission') === 'Automatic')
        <p>{{ __('No automatic courses match your filters') }}</p>
        @elseif(request()->filled('transmission'))
        <p>{{ __('No manual courses match your filters') }}</p>
        @elseif(request('availability') === 'booked')
        <p>{{ __('No booked courses are available to join the waitlist right now.') }}</p>
        @elseif($activeFilters)
        <p>{{ __('No courses match your filters') }}</p>
        @else
        <p>{{ __('No upcoming courses at :school right now', ['school' => $school->name]) }}</p>
        @endif
        <p><a class="button" href="{{ route('learn.private-lessons', ['school' => $school->id]) }}">{{ __('Request a private session') }}</a></p>
        @if($showClear)
        <p><a href="{{ route('learn.lessons', ['school' => $school->id]) }}">{{ __('Clear filters') }}</a></p>
        @endif
        @elseif(request('availability') === 'booked')
        <p>{{ __('No booked courses are available to join the waitlist right now.') }}</p>
        <p><a href="{{ route('learn.lessons') }}">{{ __('Clear filters') }}</a></p>
    @elseif(collect(['school','transmission','date','car','instructor','availability'])->contains(fn ($key) => request()->filled($key)))
        <p>{{ __('No course times are available. Try another date or transmission.') }}</p>
        <p><a href="{{ route('learn.lessons') }}">{{ __('Clear filters') }}</a></p>
    @else
        <p>{{ __('No upcoming courses are available right now') }}</p>
        <p><a class="button" href="{{ route('learn.private-lessons') }}">{{ __('Request a private session') }}</a></p>
    @endif
</section>
@endif
@endforelse</div>
@include('learner.directory-pagination', ['page' => $lessons, 'anchor' => 'lesson-results'])
@endsection
