@extends('learner.layout')
@section('title',__('My learning'))
@section('content')
<div class="page-heading"><p class="eyebrow">{{ __('MY LEARNING') }}</p><h1>{{ __('Hello,') }} {{ auth()->user()->name }}.</h1><p class="lead">{{ __('Keep taking small steps forward.') }}</p></div>
@include('learner.phone-number-nudge')
<section class="card next-step" aria-labelledby="next-step-title"><h2 id="next-step-title">{{ __('Recommended next step') }}</h2><p>{{ __($nextStep['reason'],['topic'=>$nextStep['topic'] ?? '']) }}</p><a class="button" href="{{ $nextStep['url'] }}">{{ __($nextStep['label']) }}</a></section>
<section class="card" aria-labelledby="enrollment-title"><h2 id="enrollment-title">{{ __('School enrollment') }}</h2>
@forelse($enrollments as $enrollment)
<p><strong>{{ $enrollment->school->name }}</strong>@if($enrollment->isPracticeBooking()) · {{ __('Practice enrollment') }}@endif · {{ __('Enrollment') }}: {{ __($enrollment->enrollment_status ?? 'Active') }} · {{ __('Premium access') }}: {{ $enrollment->isEnrollmentActive() && $enrollment->school->status === 'Approved' && (!$enrollment->isPracticeBooking() || $enrollment->school->isPracticeBooking()) ? __('Included while enrollment is active') : __('Not included') }}</p>
@empty
<p>{{ __('You are not enrolled at a school yet.') }} <a href="{{ route('learn.schools') }}">{{ __('Find driving schools') }}</a></p>
@endforelse
<p>{{ __('Premium access') }}: {{ $premiumActive ? __('Active') : __('Not active') }}@if($schoolPremium) · {{ __('Included with your school enrollment, including the study chatbot and personalised revision.') }}@endif</p>
</section>
<p><a href="{{ route('learn.saved') }}">{{ __('Saved resources') }}</a></p>
@include('learner.progress')
<section class="card" id="practice-history"><div class="section-heading"><h2>{{ __('Your practice history') }}</h2><span>{{ trans_choice(':count completed session|:count completed sessions', $total, ['count' => $total]) }} · {{ __('Nepal time (GMT+5:45)') }}</span></div>@forelse($attempts as $attempt)<a class="practice-history-row" href="{{ route('learn.practice.attempt',$attempt) }}"><span class="practice-history-top"><span class="practice-history-date">{{ $attempt->completed_at->copy()->timezone('Asia/Kathmandu')->locale(app()->getLocale())->translatedFormat('d M Y, H:i') }}</span><span class="text-link">{{ __('View results →') }}</span></span><span class="practice-history-score">{{ $attempt->score }} / {{ count($attempt->questions) }} {{ __('correct') }}</span>@if(count($attempt->questions)>0)<span class="practice-history-bar"><span style="width:{{ (int) round($attempt->score/count($attempt->questions)*100) }}%"></span></span>@endif</a>@empty<div class="empty">{{ __('Your first session is waiting. Completed practice results will appear here.') }}</div>@endforelse{{ $attempts->links('pagination::simple-default') }}</section>
<p><a href="{{ route('learn.practice.archive') }}">{{ __('Practice archive') }}</a></p>
@endsection
