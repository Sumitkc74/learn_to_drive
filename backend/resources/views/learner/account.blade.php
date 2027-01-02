@extends('learner.layout')
@section('title',__('My learning'))
@section('content')
<div class="page-heading"><p class="eyebrow">{{ __('MY LEARNING') }}</p><h1>{{ __('Hello,') }} {{ auth()->user()->name }}.</h1><p class="lead">{{ __('Keep taking small steps forward.') }}</p></div>
<nav class="section-links" aria-label="{{ __('My learning') }}">
    <a href="{{ route('learn.calendar', ['scope' => 'mine']) }}">{{ __('Lesson calendar') }}</a>
    <a href="{{ route('learn.review') }}">{{ __('Review and study plan') }}</a>
    <a href="{{ route('learn.revision') }}">{{ __('Review my mistakes') }}</a>
    <a href="#daily-learning">{{ __('Your daily learning') }}</a>
    <a href="#practice-history">{{ __('Your practice history') }} ({{ $total }})</a>
    <a href="{{ route('learn.saved') }}">{{ __('Saved resources') }}</a>
    <a href="#enrollment-title">{{ __('School enrollment') }}</a>
</nav>
@include('learner.phone-number-nudge')
<section class="card next-step" aria-labelledby="next-step-title"><h2 id="next-step-title">{{ __('Recommended next step') }}</h2><p>{{ __($nextStep['reason'],['topic'=>$nextStep['topic'] ?? '']) }}</p>@if($total === 0)<p class="muted">{{ __('Practice here prepares you for the written licence exam. Driving lessons at a school teach you to drive the vehicle.') }}</p>@endif<a class="button" href="{{ $nextStep['url'] }}">{{ __($nextStep['label']) }}</a></section>
<section class="card" aria-labelledby="enrollment-title"><h2 id="enrollment-title">{{ __('School enrollment') }}</h2>
@forelse($enrollments as $enrollment)
<p><strong>{{ $enrollment->school->name }}</strong>@if($enrollment->isPracticeBooking()) · {{ __('Practice enrollment') }}@endif · {{ __('Enrollment') }}: {{ __($enrollment->enrollment_status ?? 'Active') }} · {{ __('Premium access') }}: {{ $enrollment->isEnrollmentActive() && $enrollment->school->status === 'Approved' && (!$enrollment->isPracticeBooking() || $enrollment->school->isPracticeBooking()) ? __('Included while enrollment is active') : __('Not included') }}</p>
@empty
<p>{{ __('You are not enrolled at a school yet.') }} <a href="{{ route('learn.schools') }}">{{ __('Find driving schools') }}</a></p>
@endforelse
<p>{{ __('Premium access') }}: {{ $premiumActive ? __('Active') : __('Not active') }}@if($schoolPremium) · {{ __('Included with your school enrollment, including the study chatbot and personalised revision.') }}@endif</p>
</section>
<section class="card" aria-labelledby="review-title"><h2 id="review-title">{{ __('Review and study plan') }}</h2>
@if(($reviewSummary['due'] ?? 0) > 0)<p>{{ trans_choice(':count item is due for review today.|:count items are due for review today.', $reviewSummary['due'], ['count' => $reviewSummary['due']]) }}</p>
@elseif($studyPlan['needs_setup'] ?? true)<p>{{ __('Add your licence category and exam date to get a simple daily study plan.') }}</p>
@elseif(($studyPlan['days_left'] ?? -1) >= 0)<p>{{ trans_choice(':count day until your exam. Today: practise :questions questions and look at :signs signs.|:count days until your exam. Today: practise :questions questions and look at :signs signs.', $studyPlan['days_left'], ['count' => $studyPlan['days_left'], 'questions' => $studyPlan['questions_today'], 'signs' => $studyPlan['signs_today']]) }}</p>
@else<p>{{ __('Nothing is due right now. Your next review will appear here when it is time.') }}</p>@endif
<a class="button secondary" href="{{ route('learn.review') }}">{{ __('Open review and study plan →') }}</a></section>
@include('learner.progress')
<section class="card" id="practice-history"><div class="section-heading"><h2>{{ __('Your practice history') }}</h2><span>{{ trans_choice(':count completed session|:count completed sessions', $total, ['count' => $total]) }} · {{ __('Nepal time') }}</span></div>@if(auth()->user()->is_demo)<p><span class="badge">{{ __('Sample activity') }}</span> {{ __('The sessions already here when you opened the demo were added to show history, streaks and review. Sessions you complete yourself are your own demo activity.') }}</p>@endif
@forelse($attempts as $attempt)<a class="practice-history-row" href="{{ route('learn.practice.attempt',$attempt) }}"><span class="practice-history-top"><span class="practice-history-date">{{ $attempt->completed_at->copy()->timezone('Asia/Kathmandu')->locale(app()->getLocale())->translatedFormat('d M Y, H:i') }}</span><span class="text-link">{{ __('View results →') }}</span></span><span class="practice-history-score">{{ $attempt->score }} / {{ count($attempt->questions) }} {{ __('correct') }}</span>@if(count($attempt->questions)>0)<span class="practice-history-bar"><span style="width:{{ (int) round($attempt->score/count($attempt->questions)*100) }}%"></span></span>@endif</a>@empty<div class="empty">{{ __('Your first session is waiting. Completed practice results will appear here.') }}</div>@endforelse{{ $attempts->links('pagination::simple-default') }}</section>
<p><a href="{{ route('learn.practice.archive') }}">{{ __('Practice archive') }}</a></p>
@endsection
