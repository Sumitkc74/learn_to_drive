@extends('learner.layout')
@section('title',__('Project demo'))
@section('description', __('A guided tour of Learn to Drive: licence exam practice, driving schools, booking, and the AI study assistant.'))
@section('content')
<div class="page-heading demo-page-heading"><p class="eyebrow">{{ __('PROJECT DEMO') }}</p><h1>{{ __('Learn to Drive, in five minutes.') }}</h1><p class="lead">{{ __('Nepal driving licence preparation in English and Nepali: official-pool practice, traffic signs, driving schools with real booking rules, and an AI study assistant for Premium members.') }}</p></div>

<section class="section demo-roles-section" id="demo-roles" aria-labelledby="demo-roles-title"><div class="section-heading"><div><p class="eyebrow">{{ __('TRY A ROLE') }}</p><h2 id="demo-roles-title">{{ __('Choose a demo role') }}</h2><p>{{ __('One private copy is shared across your role switches and expires within 24 hours. Sample school data is labelled and never changes the public listing.') }}</p></div></div>
<div class="grid demo-role-grid">
@php($demoWalkthroughs = [
    'learner' => [
        __('Open My learning to see the sample practice history and review plan.'),
        __('Take a short practice session, then review the questions you missed.'),
        __('Book the available sample course, then find it in My calendar.'),
    ],
    'premium' => [
        __('Open the revision modules built from the sample mistakes.'),
        __('Ask the AI study assistant a question — demo answers are capped.'),
        __('Check your sample booking in My calendar.'),
    ],
    'owner' => [
        __('Open the school dashboard for your sample school.'),
        __('See the sample learner bookings for the school.'),
        __('Check the sample courses, car and instructor.'),
    ],
    'instructor' => [
        __('Open your lesson times to see the sample courses and car.'),
        __('See which sample learners are booked.'),
        __('Open the teaching calendar and try publishing a lesson time.'),
    ],
    'admin' => [
        __('Open the dashboard — it shows only your demo copy.'),
        __('Check the users list and search, scoped to the demo copy.'),
        __('Notice changes are disabled: this role is read-only and real details stay hidden.'),
    ],
])
@foreach(\App\Services\DemoSessionService::ROLES as $key => $role)
<article class="card"><h3>{{ __($role['label']) }}</h3><p>{{ __('Try this: :try', ['try' => __($role['try'])]) }}</p>@isset($demoWalkthroughs[$key])<ol class="demo-walkthrough">@foreach($demoWalkthroughs[$key] as $step)<li>{{ $step }}</li>@endforeach</ol>@endisset<form method="post" data-loading-label="{{ __('Opening your demo…') }}" action="{{ route('learn.demo-login.role', $key) }}">@csrf<button class="button">{{ __('Try :role', ['role' => __($role['label'])]) }}</button></form></article>
@endforeach
</div>
<p class="muted">{{ __('Resetting the demo gives you a fresh copy but keeps the time left — it does not add another 24 hours.') }}</p><div class="actions"><a class="button secondary" href="{{ route('learn.practice') }}">{{ __('Start practising ↗') }}</a><a class="button secondary" href="{{ route('learn.schools') }}">{{ __('Find schools') }}</a><a class="text-link" href="https://github.com/Sumitkc74/learn_to_drive" target="_blank" rel="noopener">{{ __('GitHub repository ↗') }}</a></div></section>
<section class="section"><div class="section-heading"><div><p class="eyebrow">{{ __('TRY IT') }}</p><h2>{{ __('A short walkthrough') }}</h2></div></div>
<div class="grid">
<a class="card" href="{{ route('learn.practice') }}"><span class="badge">01</span><h3>{{ __('Mock examination') }}</h3><p>{{ __('25 timed questions with explanations after. Choose Category A/K or B for only that category’s official DoTM 2082-83 pool; All categories mixes both official pools with app-written general questions. Pass mark 60% (15 of 25); this is a study mock, not the official exam.') }}</p><span class="text-link">{{ __('Open practice →') }}</span></a>
<a class="card" href="{{ route('learn.flashcards') }}"><span class="badge">02</span><h3>{{ __('Traffic sign flashcards') }}</h3><p>{{ __('Guess the sign, reveal the meaning. Diagrams are the Nepal Department of Roads signs.') }}</p><span class="text-link">{{ __('Try flashcards →') }}</span></a>
<a class="card" href="{{ route('learn.schools') }}"><span class="badge">03</span><h3>{{ __('Driving schools') }}</h3><p>{{ __('Search sourced schools. In a demo session, sample instructors, cars, prices and courses are labelled and bookings are simulated.') }}</p><span class="text-link">{{ __('Browse schools →') }}</span></a>
<a class="card" href="{{ route('learn.lessons') }}"><span class="badge">04</span><h3>{{ __('Book a lesson') }}</h3><p>{{ __('Available courses with car, instructor, Nepal time and price. A practice course is kept bookable for reviewers.') }}</p><span class="text-link">{{ __('See courses →') }}</span></a>
<a class="card" href="{{ route('learn.premium') }}"><span class="badge">05</span><h3>{{ __('AI study assistant') }}</h3><p>{{ __('Premium members get a study chatbot in English or Nepali and revision modules built from their own mistakes.') }}</p><span class="text-link">{{ __('See Premium →') }}</span></a>
<a class="card" href="{{ route('learn.library.home') }}"><span class="badge">06</span><h3>{{ __('Learning library') }}</h3><p>{{ __('Question banks, tutorials, vision practice and current transport notices in one place.') }}</p><span class="text-link">{{ __('Open the library →') }}</span></a>
</div></section>

<section class="section"><div class="section-heading"><div><p class="eyebrow">{{ __('HOW IT IS BUILT') }}</p><h2>{{ __('Technology and architecture') }}</h2></div></div>
<div class="card"><p><strong>Laravel 12 · PHP 8.4 · PostgreSQL · Blade</strong> — {{ __('server-rendered learner and admin areas, a Flutter mobile app sharing the same API, media and backups on Cloudflare R2, email through Resend, and Gemini for the study chatbot with daily usage caps.') }}</p>
<div class="arch-flow" aria-label="{{ __('System architecture') }}">
<span>{{ __('Learner web + Flutter app') }}</span><b aria-hidden="true">→</b><span>{{ __('Laravel application') }}</span><b aria-hidden="true">→</b><span>{{ __('PostgreSQL') }}</span><b aria-hidden="true">·</b><span>{{ __('R2 media and backups') }}</span><b aria-hidden="true">·</b><span>{{ __('Gemini study chat') }}</span>
</div>
<p class="muted">{{ __('Booking rules — seats, instructor and vehicle conflicts, waitlists, swaps and package appointments — run in service classes with database transactions, covered by the automated test suite.') }}</p></div></section>

<section class="section"><div class="card"><h2>{{ __('Practice mode, honestly labelled') }}</h2><p>{{ __('School details are real; bookings and payments in practice mode are simulated and do not contact a school or reserve a seat.') }} @include('learner.premium-price') @if(app(\App\Services\PremiumOffer::class)->anyActionAvailable()){{ __('The Premium page labels whether payment is manual, simulated, or online checkout.') }}@endif</p>
<div class="actions"><a class="button" href="{{ route('learn.lessons') }}">{{ __('See bookable practice courses') }}</a><a class="button secondary" href="{{ route('learn.premium') }}">{{ __('Guest, free and Premium compared') }}</a></div></div></section>
<section class="section"><h2>{{ __('Inside the app') }}</h2>
<div class="grid screenshot-grid">
<article class="card screenshot-card"><img src="{{ asset('images/demo/home.jpg') }}" width="960" height="500" decoding="async" alt="{{ __('Homepage') }}" loading="lazy"><p>{{ __('Homepage') }}</p></article>
<article class="card screenshot-card"><img src="{{ asset('images/demo/practice.jpg') }}" width="960" height="500" decoding="async" alt="{{ __('Practice session') }}" loading="lazy"><p>{{ __('Practice session') }}</p></article>
<article class="card screenshot-card"><img src="{{ asset('images/demo/flashcards.jpg') }}" width="960" height="500" decoding="async" alt="{{ __('Traffic sign flashcards') }}" loading="lazy"><p>{{ __('Traffic sign flashcards') }}</p></article>
<article class="card screenshot-card"><img src="{{ asset('images/demo/schools.jpg') }}" width="960" height="308" decoding="async" alt="{{ __('Driving schools') }}" loading="lazy"><p>{{ __('Driving schools') }}</p></article>
<article class="card screenshot-card"><img src="{{ asset('images/demo/library.jpg') }}" width="960" height="500" decoding="async" alt="{{ __('Learning library') }}" loading="lazy"><p>{{ __('Learning library') }}</p></article>
<article class="card screenshot-card"><img src="{{ asset('images/demo/notices.jpg') }}" width="960" height="600" decoding="async" alt="{{ __('Transport notices') }}" loading="lazy"><p>{{ __('Transport notices') }}</p></article>
<article class="card screenshot-card"><img src="{{ asset('images/demo/question-banks.jpg') }}" width="960" height="500" decoding="async" alt="{{ __('Question banks') }}" loading="lazy"><p>{{ __('Question banks') }}</p></article>
<article class="card screenshot-card"><img src="{{ asset('images/demo/tutorials.jpg') }}" width="960" height="500" decoding="async" alt="{{ __('Tutorials') }}" loading="lazy"><p>{{ __('Tutorials') }}</p></article>
<article class="card screenshot-card"><img src="{{ asset('images/demo/admin-dashboard.jpg') }}" width="640" height="828" decoding="async" alt="{{ __('Admin dashboard') }}" loading="lazy"><p>{{ __('Admin dashboard') }}</p></article>
<article class="card screenshot-card"><img src="{{ asset('images/demo/admin-backups.jpg') }}" width="640" height="828" decoding="async" alt="{{ __('Admin backups') }}" loading="lazy"><p>{{ __('Admin backups') }}</p></article>
</div></section>
<section class="section"><h2>{{ __('Measured, not promised') }}</h2>
<div class="grid">
<article class="card"><h3>0.57–0.88s</h3><p>{{ __('Schools page server response, down from about 4.6s after fixing a media N+1.') }}</p></article>
<article class="card"><h3>45.9s → under 1s</h3><p>{{ __('School detail response after replacing 560+ seat queries with about 15.') }}</p></article>
@php($metrics=app(\App\Services\TestMetrics::class)->current())
<article class="card"><h3>{{ $metrics['tests']['total'] !== null ? number_format($metrics['tests']['total']) : '—' }}</h3><p>{{ __('Automated backend tests covering booking rules, payments, practice and content imports.') }}</p></article>
<article class="card"><h3>{{ $metrics['coverage']['line_percent'] !== null ? number_format($metrics['coverage']['line_percent'], 2).'%' : '—' }}</h3><p>{{ __('Backend line coverage (share of code lines run by the tests).') }}@if($metrics['coverage']['lines_covered'] !== null && $metrics['coverage']['lines_total'] !== null) {{ number_format($metrics['coverage']['lines_covered']) }} / {{ number_format($metrics['coverage']['lines_total']) }} {{ __('lines.') }}@endif</p></article>
</div>
<p class="muted">@if($metrics['generated_at'] === null){{ __('Test and coverage figures are not published yet. CI publishes them when it runs.') }}@elseif($metrics['is_fallback']){{ __('Test and coverage figures are a dated snapshot from :date, not a live count. CI publishes newer figures when it runs.', ['date' => \Illuminate\Support\Carbon::parse($metrics['generated_at'])->locale(app()->getLocale())->translatedFormat('d M Y')]) }}@else{{ __('Test and coverage figures published by CI on :date.', ['date' => \Illuminate\Support\Carbon::parse($metrics['generated_at'])->locale(app()->getLocale())->translatedFormat('d M Y')]) }}@endif
@if($metrics['ci']['status'] !== null){{ __($metrics['ci']['status'] === 'success' ? 'CI run passed for commit :commit.' : 'CI run failed for commit :commit.', ['commit' => $metrics['ci']['commit_sha'] !== null ? substr($metrics['ci']['commit_sha'], 0, 7) : '—']) }}@if($metrics['ci']['run_url'] !== null) <a href="{{ $metrics['ci']['run_url'] }}" target="_blank" rel="noopener">{{ __('View the CI run ↗') }}</a>@endif
@endif</p>
<p class="muted">{{ __('Tested commit: :commit.', ['commit' => $metrics['tested_commit'] !== null ? substr($metrics['tested_commit'], 0, 7) : __('not recorded')]) }} {{ __('Deployed commit: :commit.', ['commit' => $metrics['deployed_commit'] !== null ? substr($metrics['deployed_commit'], 0, 7) : __('not recorded')]) }}</p>
</section>
@endsection
