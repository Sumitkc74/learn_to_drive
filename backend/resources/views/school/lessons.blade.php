@extends('learner.layout')
@section('title', __('My vehicles and lesson times'))
@section('content')
<div class="page-heading"><h1>{{ __('My vehicles and lesson times') }}</h1><a href="{{ route('learn.school.dashboard') }}">{{ __('My school') }}</a></div>
<nav class="section-links" aria-label="{{ __('My vehicles and lesson times') }}">
    <a href="{{ route('learn.calendar', ['scope' => 'teach']) }}">{{ __('Lesson calendar') }}</a>
    <a href="#lesson-schedule">{{ __('My lesson schedule') }}</a>
    @if($requests->isNotEmpty())<a href="#lesson-requests">{{ __('Private session requests') }} ({{ $requests->count() }})</a>@endif
    @if($vehicles->isNotEmpty())
        <a href="#publish-lesson">{{ __('Publish a lesson time') }}</a>
        <a href="#recurring">{{ __('Recurring schedule') }}</a>
    @endif
</nav>
<p>{{ __('Publish a course with your car, available time, price and meeting point. All entered times are Nepal time. Confirmed bookings appear below.') }}</p>
<section class="card"><h2>{{ __('My vehicles') }}</h2>@foreach($vehicles as $vehicle)<p>{{ $vehicle->name }} · {{ __($vehicle->transmission) }} · {{ $vehicle->registration }} · {{ $vehicle->school->name }}</p>@endforeach
<details @if($errors->has('registration')) open @endif><summary>{{ __('Add vehicle') }}</summary>
<form method="post" action="{{ route('learn.instructor.vehicles') }}" class="stack" data-edit-form>@csrf
    <label>{{ __('School') }}<select name="driving_school_id">@foreach($schools as $membership)<option value="{{ $membership->driving_school_id }}">{{ $membership->school->name }}</option>@endforeach</select></label>
    <label>{{ __('Car make and model') }}<input name="name" maxlength="100" value="{{ old('name') }}" required></label>
    <label>{{ __('Vehicle registration (private)') }}<input name="registration" maxlength="40" value="{{ old('registration') }}" required></label>
    <label>{{ __('Transmission') }}<select name="transmission"><option value="Manual">{{ __('Manual') }}</option><option value="Automatic">{{ __('Automatic') }}</option></select></label>
    <button class="button">{{ __('Add vehicle') }}</button>
</form></details></section>
@if($vehicles->isNotEmpty())
<section class="card"><h2 id="publish-lesson">{{ __('Publish a lesson time') }}</h2>
@include('school.publish-lesson')</section>
<section class="card"><h2 id="recurring">{{ __('Recurring schedule') }}</h2>
<p>{{ __('Set a weekly pattern and lesson times are published automatically for the next four weeks.') }}</p>
<form method="post" action="{{ route('learn.instructor.lesson-schedules.store') }}" class="stack" data-edit-form>@csrf
    <label>{{ __('Car') }}<select name="lesson_vehicle_id">@foreach($vehicles as $vehicle)<option value="{{ $vehicle->id }}" @selected(old('lesson_vehicle_id') == $vehicle->id)>{{ $vehicle->name }} · {{ $vehicle->registration }}</option>@endforeach</select></label>
    <fieldset><legend>{{ __('Days') }}</legend>
    @foreach([1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 0 => 'Sun'] as $value => $label)
    <label><input type="checkbox" name="days[]" value="{{ $value }}" @checked(in_array($value, old('days', [])))> {{ __($label) }}</label>
    @endforeach
    </fieldset>
    <label>{{ __('Start time (Nepal time)') }}<input name="start_time" type="time" value="{{ old('start_time', '09:00') }}" required></label>
    <label>{{ __('Duration in minutes') }}<input name="duration" type="number" min="15" max="180" value="{{ old('duration', 60) }}" required></label>
    <label>{{ __('Price (NPR)') }}<input name="price_npr" type="number" min="0" max="100000" value="{{ old('price_npr') }}" required></label>
    <label>{{ __('Meeting point') }}<input name="meeting_point" maxlength="255" value="{{ old('meeting_point') }}" required></label>
    <button class="button">{{ __('Create recurring schedule') }}</button>
</form>
@php($dayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'])
@forelse($schedules as $schedule)<article>
    <p><strong>{{ $schedule->vehicle->name }}</strong> · {{ collect($schedule->days_of_week)->sort()->map(fn ($d) => __($dayNames[$d]))->join(', ') }} · {{ substr($schedule->start_time, 0, 5) }} · {{ $schedule->duration_minutes }} {{ __('minutes') }} · {{ __('NPR') }} {{ number_format($schedule->price_npr) }} · {{ $schedule->meeting_point }} · <strong>{{ $schedule->active ? __('Active') : __('Paused') }}</strong></p>
    <form method="post" action="{{ route('learn.instructor.lesson-schedules.toggle', $schedule->id) }}">@csrf<button class="button">{{ $schedule->active ? __('Pause') : __('Resume') }}</button></form>
    <details><summary>{{ __('Delete recurring schedule') }}</summary><p>{{ __('Deleting stops future lesson times from being published. Already published times stay as they are.') }}</p><form method="post" action="{{ route('learn.instructor.lesson-schedules.destroy', $schedule->id) }}">@csrf @method('DELETE')<button class="button">{{ __('Delete recurring schedule') }}</button></form></details>
</article>@empty<p>{{ __('No recurring schedules yet.') }}</p>@endforelse
</section>
@endif
@if($requests->isNotEmpty())<h2 id="lesson-requests">{{ __('Private session requests') }}</h2>
@foreach($requests as $req)<article class="card">
    <p><strong>{{ $req->learner->name }}</strong> · {{ $req->school->name }} · {{ $req->vehicle->name }} · {{ $req->vehicle->registration }}</p>
    <p>{{ $req->starts_at->copy()->timezone('Asia/Kathmandu')->format('d M Y H:i') }} · {{ $req->duration_minutes }} {{ __('minutes') }} · {{ $req->meeting_point }}</p>
    @if($req->note)<p>{{ $req->note }}</p>@endif
    <p><strong>{{ __($req->status) }}</strong>@if($req->status === 'Declined' && $req->decline_reason) — {{ $req->decline_reason }}@endif</p>
    @if($req->status === 'PriceProposed')<p>{{ __('Proposed price') }}: {{ __('NPR') }} {{ number_format($req->proposed_price_npr) }} · {{ __('Waiting for the learner\'s answer.') }}</p>@endif
    @if($req->status === 'Pending')
    <form method="post" action="{{ route('learn.instructor.private-lesson-requests.accept', $req->id) }}" class="stack">@csrf
        <label>{{ __('Price (NPR)') }}<input name="price_npr" type="number" min="0" max="100000" required></label>
        <button class="button">{{ __('Accept') }}</button>
    </form>
    @endif
    @if(in_array($req->status, ['Pending', 'PriceProposed']))
    <details><summary>{{ __('Decline') }}</summary><form method="post" action="{{ route('learn.instructor.private-lesson-requests.decline', $req->id) }}" class="stack">@csrf
        <label>{{ __('Decline reason (optional)') }}<input name="decline_reason" maxlength="500"></label>
        <button class="button">{{ __('Decline') }}</button>
    </form></details>
    @endif
</article>@endforeach @endif
<h2 id="lesson-schedule">{{ __('My lesson schedule') }}</h2>
<form class="record-filters card" method="get" action="{{ route('learn.instructor.lessons') }}#lesson-schedule">
    <label>{{ __('Choose date') }} ({{ __('Nepal time') }})
        <input type="date" name="lesson_date" value="{{ request('lesson_date') }}">
    </label>
    <div class="actions">
        <button class="button small">{{ __('Apply') }}</button>
        @if(request()->filled('lesson_date'))
            <a class="text-link" href="{{ route('learn.instructor.lessons') }}#lesson-schedule">{{ __('Clear') }}</a>
        @endif
    </div>
</form>
@forelse($lessons as $lesson)<article class="card">@include('learner.lessons.details')
    @if($lesson->lesson_schedule_id)<p>{{ __('Recurring') }}</p>@endif
    @if($lesson->cancelled)<p><span class="badge">{{ __('Cancelled') }}</span></p>
    @elseif($lesson->bookings->isNotEmpty())@foreach($lesson->bookings as $booking)<p><span class="badge">{{ __('Booked') }}</span> {{ $booking->learner->name }} · {{ $booking->learner->email }}</p>@endforeach
    @else<p><span class="badge">{{ __('Available') }}</span></p>@endif
    @if(!$lesson->cancelled && $lesson->starts_at->isFuture())<details><summary>{{ __('Cancel lesson') }}</summary><p>{{ __('This also cancels its booking. Contact the learner if they have booked.') }}</p><form method="post" action="{{ route('learn.instructor.lessons.cancel', $lesson->id) }}">@csrf @method('DELETE')<button class="button">{{ __('Confirm cancellation') }}</button></form></details>@endif
</article>@empty<p>{{ request()->filled('lesson_date') ? __('No lessons on this date.') : __('No course times published yet.') }}</p>@endforelse
{{ $lessons->links('pagination::simple-default') }}
@endsection
