@extends('learner.layout')
@section('title', 'Learn to Drive')
@section('description', __('Get ready for Nepal’s driving licence exam. Learn the signs, practise the questions, and take your next step with confidence.'))
@section('content')
<section class="hero"><div><p class="eyebrow">{{ __('NEPAL DRIVING LICENCE PREPARATION') }}</p><h1>{{ __('Pass the licence exam.') }}<br>{{ __('Learn to drive well') }}<span class="accent">.</span></h1><p class="lead">{{ __('Get ready for Nepal’s driving licence exam. Learn the signs, practise the questions, and take your next step with confidence.') }}</p><div class="actions"><a class="button" href="{{ route('learn.practice') }}">{{ __('Start practising ↗') }}</a>@guest<a class="text-link" href="{{ route('learn.practice') }}#free-samples">{{ __('Try five free questions') }}</a>@endguest<a class="text-link" href="{{ route('learn.library.home') }}">{{ __('Browse the library →') }}</a><a class="text-link" href="#offline-practice">{{ __('Download the offline study pack') }}</a></div>@if(app()->getLocale()!=='ne')<p class="muted" lang="ne">नेपालीमा प्रयोग गर्न माथि दायाँतिरको भाषा बटन थिचेर ‘नेपाली’ छान्नुहोस्।</p>@endif<p class="muted">{{ __('Practice here prepares you for the written licence exam. Driving lessons at a school teach you to drive the vehicle.') }}</p><div class="stats"><div><strong>{{ number_format($counts['questions']) }}</strong><span>{{ __('Practice questions') }}</span></div><div><strong>{{ number_format($counts['signs']) }}</strong><span>{{ __('Traffic signs') }}</span></div>@if($counts['banks'])<div><strong>{{ number_format($counts['banks']) }}</strong><span>{{ __('Question banks') }}</span></div>@endif</div></div>
<div class="road-art" aria-hidden="true"><div class="art-label">{{ __('ONE STEP CLOSER') }}</div><svg viewBox="0 0 420 400"><path d="M210 430V290Q210 230 290 230T365 150Q365 80 285 80H180Q100 80 100 0" fill="none" stroke="#3B3B3B" stroke-width="90"/><path d="M210 430V290Q210 230 290 230T365 150Q365 80 285 80H180Q100 80 100 0" fill="none" stroke="#FFDE17" stroke-width="3" stroke-dasharray="14 13"/><circle cx="110" cy="280" r="46" fill="#FFDE17"/><path d="M110 307V253m-18 20 18-20 18 20" fill="none" stroke="#2a2a2a" stroke-width="6"/><circle cx="296" cy="329" r="12" fill="#FFDE17"/></svg><div class="art-note">{{ __('LEARN · PRACTISE · PROGRESS') }}</div></div></section>


<section class="card demo-home-strip" aria-labelledby="demo-home-title"><div><p class="eyebrow">{{ __('TRY A ROLE') }}</p><h2 id="demo-home-title">{{ __('Try the demo, no sign-up needed') }}</h2><p>{{ __('Open a one-click demo as a learner, Premium member, school owner, instructor, or read-only admin.') }}</p></div><a class="button" href="{{ route('learn.demo') }}#demo-roles">{{ __('Choose a demo role') }}</a></section>

<section class="section"><div class="section-heading"><div><p class="eyebrow">{{ __('MORE THAN QUESTIONS') }}</p><h2>{{ __('Schools, booking and an AI study assistant') }}</h2></div></div>
<div class="grid">
<a class="card" href="{{ route('learn.schools') }}"><span class="badge">{{ __('DRIVING SCHOOLS') }}</span><h3>{{ __('Find a school near you.') }}</h3><p>{{ __('Find sourced school details, then check confirmed availability in Nepal time.') }}</p><span class="text-link">{{ __('Find schools →') }}</span></a>
<a class="card" href="{{ route('learn.premium') }}"><span class="badge">{{ __('PREMIUM') }}</span><h3>{{ __('Ask the AI study assistant.') }}</h3><p>{{ __('Explanations in English or Nepali, grounded in the learning library, with revision built from your mistakes.') }}</p><span class="text-link">{{ __('See Premium →') }}</span></a>
</div></section>

<section class="section learning-journey"><div class="section-heading"><div><p class="eyebrow">{{ __('NOT SURE WHERE TO START?') }}</p><h2>{{ __('Your next three steps') }}</h2></div></div><div class="grid">
<a class="card" href="{{ route('learn.flashcards') }}"><span class="badge">{{ __('01 · RECOGNISE') }}</span><h3>{{ __('Turn signs into second nature.') }}</h3><p>{{ __('Test your memory with traffic sign flashcards. Guess first, then reveal the meaning.') }}</p><span class="text-link">{{ __('Try flashcards →') }}</span></a>
@if($counts['banks'])
<a class="card" href="{{ route('learn.library','question-bank') }}"><span class="badge">{{ __('02 · UNDERSTAND') }}</span><h3>{{ __('Get familiar with the questions.') }}</h3><p>{{ __('Explore question-bank documents in English or Nepali, at your own pace.') }}</p><span class="text-link">{{ __('Open question banks →') }}</span></a>
@else
<a class="card" href="{{ route('learn.library.home') }}"><span class="badge">{{ __('02 · EXPLORE') }}</span><h3>{{ __('Explore the learning library.') }}</h3><p>{{ __('Browse tutorials, traffic signs and exam guidance at your own pace.') }}</p><span class="text-link">{{ __('Browse the library →') }}</span></a>
@endif
<a class="card" href="{{ route('learn.practice') }}"><span class="badge">{{ __('03 · PUT IT INTO PRACTICE') }}</span><h3>{{ __('Learn from every attempt.') }}</h3><p>{{ __('Answer a few questions, check your results, and review the explanations.') }}</p><span class="text-link">{{ __('Start practising →') }}</span></a>
</div></section>
@include('learner.offline-pack-card', ['offlinePackId' => 'offline-practice'])
@if(session('premium_offer'))
<dialog class="auth-dialog" id="premium-offer" aria-labelledby="premium-offer-title">
<button type="button" class="dialog-close" data-premium-offer-close aria-label="{{ __('Close') }}">@include('learner.icon',['icon'=>'close'])</button>
<p class="eyebrow">{{ __('YOUR ACCOUNT IS READY') }}</p><h2 id="premium-offer-title">{{ __('Your account is ready') }}</h2>
<p>{{ __('Get Premium for the Gemini study chatbot and personalised revision modules built from your mistakes.') }}</p>
<div class="actions"><a class="button" href="{{ route('learn.premium') }}">{{ __('View Premium') }}</a><button type="button" class="button secondary" data-premium-offer-close>{{ __('Not now') }}</button></div>
</dialog>
<script src="{{ asset('js/premium-offer.js').'?v='.filemtime(public_path('js/premium-offer.js')) }}" defer></script>
@endif
@endsection