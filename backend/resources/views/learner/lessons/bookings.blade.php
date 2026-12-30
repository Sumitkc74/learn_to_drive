@extends('learner.layout')
@section('title', __('My driving bookings'))
@section('content')
<div class="page-heading"><h1>{{ __('My driving bookings') }}</h1><a href="{{ route('learn.lessons') }}">{{ __('Browse courses') }}</a></div>
<p><a class="button small secondary" href="{{ route('learn.calendar', ['scope' => 'mine']) }}">{{ __('Lesson calendar') }}</a></p>
@php($anyLiveBooking = $bookings->contains(fn ($b) => ! $b->isPracticeBooking()))
@if($anyLiveBooking)
<p>{{ __(config('schools.payments_enabled') ? 'Pay online using your booking receipt, or arrange payment with the school. Do not pay twice.' : 'Arrange payment directly with the school. Check this page for booking status before travelling.') }}</p>
@endif
@forelse($bookings as $booking)
<article class="card" id="booking-{{ $booking->id }}">@include('learner.lessons.details', ['lesson' => $booking->lesson])
    @php($practiceBooking = $booking->isPracticeBooking())
    <p><strong>{{ $booking->status === 'Booked' ? __($practiceBooking ? 'Practice booking confirmed' : 'Confirmed') : __($booking->status) }}</strong></p>
    @if($practiceBooking && $booking->status === 'Booked')
    @include('learner.practice-notice', ['forcePractice' => true])
    <p>{{ __('Next: no action needed. This practice booking does not reserve a real seat.') }}</p>
    @elseif($booking->status === 'Booked' && $booking->lesson->starts_at->isFuture() && ! $booking->provider_available)
    <p>{{ __('Next: contact the school or cancel this booking.') }}</p>
    @elseif($booking->status === 'Booked' && $booking->lesson->starts_at->isFuture())
    <p>{{ __('Next: attend on :date Nepal time. Reschedule or cancel before it starts.', ['date' => $booking->lesson->starts_at->copy()->timezone('Asia/Kathmandu')->locale(app()->getLocale())->translatedFormat('d M Y, H:i')]) }}</p>
    @elseif($booking->status === 'Booked')
    <p>{{ __('Next: no action needed. This lesson time has passed.') }}</p>
    @elseif($booking->status === 'Cancelled')
    <p>{{ __('Next: no action needed. Book another course if you still want a lesson.') }}</p>
    @else
    <p>{{ __('Next: no action needed.') }}</p>
    @endif
    @php($receipt=$practiceBooking ? null : $booking->payment)
    @if($receipt)<p><a href="{{ route('learn.lesson-payment.show',$receipt->id) }}">{{ __('Lesson receipt') }} · {{ __($receipt->status) }}</a></p>
    @if($receipt->status === 'Pending' && $booking->status === 'Booked' && $booking->lesson->starts_at->isFuture())
    <p>{{ __('Payment next: finish payment before :date Nepal time.', ['date' => $booking->lesson->starts_at->copy()->timezone('Asia/Kathmandu')->locale(app()->getLocale())->translatedFormat('d M Y, H:i')]) }}</p>
    @elseif($receipt->status === 'RefundRequested')
    <p>{{ __('Payment next: the school processes the refund. No action needed.') }}</p>
    @endif
    @elseif(! $practiceBooking && config('schools.payments_enabled') && $booking->status==='Booked' && $booking->lesson->price_npr>=10 && $booking->lesson->starts_at->isFuture())
    <form method="post" action="{{ route('learn.lesson-payment.checkout',$booking->id) }}">@csrf<select name="gateway" aria-label="{{ __('Payment method') }}">@foreach(['khalti'=>'Khalti','esewa'=>'eSewa'] as $value=>$label)@if(app(\App\Services\SchoolLessonGateway::class)->ready($value))<option value="{{ $value }}">{{ $label }}</option>@endif @endforeach</select><button class="button small">{{ __('Pay online') }}</button></form>
    @endif
    @if(! $practiceBooking && $booking->lesson->vehicle->school->phone)<p>{{ __('School phone') }}: {{ $booking->lesson->vehicle->school->phone }}</p>@endif
    @if($booking->status === 'Booked' && $booking->lesson->starts_at->isFuture())
        <p><a href="{{ route('learn.lessons.reschedule',$booking->id) }}">{{ __('Reschedule lesson') }}</a></p>
        @unless($practiceBooking || $booking->provider_available)<p role="alert">{{ __('This provider is currently unavailable. Contact the school or cancel your booking.') }}</p>@endunless
        <details><summary>{{ __('Cancel booking') }}</summary><form method="post" action="{{ route('learn.lessons.cancel', $booking->id) }}">@csrf @method('DELETE')<button class="button">{{ __('Confirm cancellation') }}</button></form></details>
    @endif
</article>
@empty<p>{{ __('You have no driving lesson bookings yet.') }}</p>@endforelse
@if(isset($waitlist) && $waitlist->isNotEmpty())
<h2>{{ __('Waitlist') }}</h2>
@foreach($waitlist as $entry)
<article class="card" id="waitlist-{{ $entry->id }}">@include('learner.lessons.details', ['lesson' => $entry->lesson])
    @if($entry->status === 'Offered')
    <p><strong>{{ __('Seat offered') }}</strong> · {{ __('Accept by :time Nepal time.', ['time' => \Carbon\Carbon::parse($entry->held_until)->timezone('Asia/Kathmandu')->format('d M Y H:i')]) }}</p>
    <p><a class="button" href="{{ route('learn.lessons', ['lesson' => $entry->lesson->id]) }}#lesson-{{ $entry->lesson->id }}">{{ __('Accept this seat') }}</a></p>
    @else
    <p><strong>{{ __('Waitlisted') }}</strong></p>
    <p>{{ __('Next: we will notify you if a seat opens. Offers hold a seat for up to 24 hours, or until the lesson starts, whichever comes first.') }}</p>
    @endif
</article>
@endforeach
@endif
{{ $bookings->links('pagination::simple-default') }}
@endsection
