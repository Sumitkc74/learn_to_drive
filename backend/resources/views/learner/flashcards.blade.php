@extends('learner.layout')
@section('title',__('Traffic sign flashcards'))
@section('description', __('Test your memory with traffic sign flashcards. Guess first, then reveal the meaning.'))
@section('content')
<div class="page-heading"><a href="{{ route('learn.practice') }}">{{ __('← Practice') }}</a><p class="eyebrow">{{ __('LOOK · THINK · REVEAL') }}</p><h1>{{ __('Know the sign?') }}</h1><p class="lead">{{ __('Take a guess before revealing the answer. No timer, no pressure—just a new way to learn.') }}</p></div>
@include('learner.sign-source')
<p class="visually-hidden" role="status" aria-live="polite" data-flashcard-live></p>
@forelse($signs as $sign)
@include('learner.flashcard-card')
@empty<div class="empty"><h2>{{ __('More signs are on the way.') }}</h2><p>{{ __('Flashcards will appear here when traffic sign images are available.') }}</p><a href="{{ route('learn.library','question-bank') }}">{{ __('Explore question banks →') }}</a></div>@endforelse
<script src="{{ asset('js/learner-flashcards.js').'?v='.filemtime(public_path('js/learner-flashcards.js')) }}" defer></script>
@include('learner.review-sync')
@endsection
