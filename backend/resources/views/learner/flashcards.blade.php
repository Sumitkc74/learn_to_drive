@extends('learner.layout')
@section('title',__('Traffic sign flashcards'))
@section('description', __('Test your memory with traffic sign flashcards. Guess first, then reveal the meaning.'))
@section('content')
<div class="page-heading"><a href="{{ route('learn.practice') }}">{{ __('← Practice') }}</a><p class="eyebrow">{{ __('LOOK · THINK · REVEAL') }}</p><h1>{{ __('Know the sign?') }}</h1><p class="lead">{{ __('Take a guess before revealing the answer. No timer, no pressure—just a new way to learn.') }}</p></div>
@include('learner.sign-source')
@forelse($signs as $sign)
<article class="card flashcard">
    <span class="badge">{{ __('Card') }} {{ $signs->currentPage() }} / {{ number_format($total) }}</span> <a class="badge" href="{{ route('learn.flashcards',['shuffle'=>1]) }}">{{ __('Shuffle') }}</a>
    <img class="flashcard-image" src="{{ $sign->getFirstMedia()->getUrl() }}" alt="{{ __('Traffic sign to identify') }}" width="300" height="270" loading="eager" fetchpriority="high">
    <details class="flashcard-answer"><summary>{{ __('Reveal the answer') }}</summary><div><h2>{{ \App\Support\LearnerContent::text($sign,'name') }}</h2><p class="prose">{{ $sign->description }}</p><a href="{{ route('learn.detail',['traffic-sign',$sign->id]) }}">{{ __('View sign details →') }}</a></div></details>
    <div class="flashcard-mark" data-flashcard-mark="{{ $sign->id }}">
        <button class="button secondary" type="button" data-mark="known">{{ __('I know this') }}</button>
        <button class="button secondary" type="button" data-mark="learning">{{ __('Still learning') }}</button>
        <span class="muted" data-mark-summary role="status"></span>
    </div>
    <div class="flashcard-navigation">@if($signs->previousPageUrl())<a class="button secondary" href="{{ $signs->previousPageUrl() }}">{{ __('← Previous') }}</a>@endif @if($signs->nextPageUrl())<a class="button" href="{{ $signs->nextPageUrl() }}">{{ __('Next sign →') }}</a>@else<a class="button" href="{{ route('learn.flashcards') }}">{{ __('Start again ↻') }}</a>@endif</div>
    @unless($signs->hasMorePages())<p class="muted" data-flashcard-summary>{{ __('You’ve reached the last available card. Revisit any signs you want to remember.') }}</p>@endunless
    <p><a class="button secondary" href="#" data-revise-learning hidden>{{ __('Revise signs I am still learning →') }}</a></p>
</article>
@empty<div class="empty"><h2>{{ __('More signs are on the way.') }}</h2><p>{{ __('Flashcards will appear here when traffic sign images are available.') }}</p><a href="{{ route('learn.library','question-bank') }}">{{ __('Explore question banks →') }}</a></div>@endforelse
<script>
(() => {
  const box = document.querySelector('[data-flashcard-mark]');
  if (!box) return;
  const id = box.dataset.flashcardMark;
  const summary = box.querySelector('[data-mark-summary]');
  const read = () => { try { return JSON.parse(localStorage.getItem('flashcardMarks') || '{}'); } catch { return {}; } };
  const render = () => {
    const marks = read();
    const known = Object.values(marks).filter(v => v === 'known').length;
    const learning = Object.values(marks).filter(v => v === 'learning').length;
    summary.textContent = known + learning ? known + ' known · ' + learning + ' still learning' : '';
    box.querySelectorAll('[data-mark]').forEach(b => b.setAttribute('aria-pressed', marks[id] === b.dataset.mark ? 'true' : 'false'));
  };
  box.querySelectorAll('[data-mark]').forEach(button => button.addEventListener('click', () => {
    const marks = read();
    marks[id] = button.dataset.mark;
    try { localStorage.setItem('flashcardMarks', JSON.stringify(marks)); } catch {}
    render();
  }));
  render();
  const revise = document.querySelector('[data-revise-learning]');
  const learningIds = Object.entries(read()).filter(([,v]) => v === 'learning').map(([k]) => k);
  if (revise && learningIds.length && !new URLSearchParams(location.search).has('ids')) {
    revise.href = location.pathname + '?ids=' + learningIds.join(',');
    revise.hidden = false;
  }
  const summaryEl = document.querySelector('[data-flashcard-summary]');
  if (summaryEl) {
    const marks = read();
    const known = Object.values(marks).filter(v => v === 'known').length;
    const learning = Object.values(marks).filter(v => v === 'learning').length;
    if (known + learning) summaryEl.textContent += ' ' + known + ' known · ' + learning + ' still learning.';
  }
})();
</script>
@endsection
