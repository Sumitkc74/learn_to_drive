@extends('learner.layout')
@section('title',__('Lesson receipt'))
@section('content')
<section class="card"><h1>{{ __('Lesson receipt') }}</h1><p>{{ $payment->id }}</p><p>Rs {{ number_format($payment->amount_paisa/100) }} · {{ $payment->gateway }} · {{ __($payment->status) }}</p>
@unless($payment->live)<p>{{ __('Test payment — no live settlement.') }}</p>@endunless
<p>{{ __('Cancellation before the lesson starts requests a full refund of a verified online payment. Refunds are processed through the merchant and are not instant.') }}</p>
@if($payment->status==='Expired')<p>{{ __('This checkout expired. Start a new checkout below, or verify if you already paid it.') }}</p>
@if($payment->booking->status==='Booked' && $payment->booking->lesson->starts_at->isFuture())<form method="post" action="{{ route('learn.lesson-payment.checkout',$payment->booking->id) }}">@csrf<select name="gateway" aria-label="{{ __('Payment method') }}">@foreach(['khalti'=>'Khalti','esewa'=>'eSewa'] as $value=>$label)@if(app(\App\Services\SchoolLessonGateway::class)->ready($value))<option value="{{ $value }}" @selected($payment->gateway===$value)>{{ $label }}</option>@endif @endforeach</select><button class="button small">{{ __('Start new checkout') }}</button></form>@endif
<form method="post" action="{{ route('learn.lesson-payment.verify',$payment->id) }}">@csrf<button class="button small">{{ __('Verify payment') }}</button></form>
@endif
@if($payment->status==='Pending')
@if($payment->booking->status==='Booked' && $payment->booking->lesson->starts_at->isFuture())<form method="post" action="{{ route('learn.lesson-payment.start',$payment->id) }}">@csrf<button class="button">{{ __('Continue to payment provider') }}</button></form>
<form method="post" action="{{ route('learn.lesson-payment.checkout',$payment->booking->id) }}">@csrf<select name="gateway" aria-label="{{ __('Payment method') }}">@foreach(['khalti'=>'Khalti','esewa'=>'eSewa'] as $value=>$label)@if(app(\App\Services\SchoolLessonGateway::class)->ready($value))<option value="{{ $value }}" @selected($payment->gateway===$value)>{{ $label }}</option>@endif @endforeach</select><button class="button small secondary">{{ __('Change payment method') }}</button></form>@endif
<form method="post" action="{{ route('learn.lesson-payment.verify',$payment->id) }}">@csrf<button class="button small">{{ __('Verify payment') }}</button></form>
@endif
@if($payment->refund_reference)<p>{{ __('Refund reference') }}: {{ $payment->refund_reference }}</p>@endif
<a href="{{ route('learn.lessons.bookings') }}">{{ __('My driving bookings') }}</a></section>
@endsection
