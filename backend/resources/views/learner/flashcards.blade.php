@extends('learner.layout')
@section('title',__('Traffic sign flashcards'))
@section('description', __('Test your memory with traffic sign flashcards. Guess first, then reveal the meaning.'))
@section('content')
<div class="page-heading"><a href="{{ route('learn.practice') }}">{{ __('← Practice') }}</a><p class="eyebrow">{{ __('LOOK · THINK · REVEAL') }}</p><h1>{{ __('Know the sign?') }}</h1><p class="lead">{{ __('Take a guess before revealing the answer. No timer, no pressure—just a new way to learn.') }}</p></div>
@include('learner.sign-source')
@forelse($signs as $sign)
<article class="card flashcard">
    <nav class="directory-chips" aria-label="{{ __('Sign category') }}"><a class="directory-pill" href="{{ route('learn.flashcards') }}" @if(empty($category)) aria-current="page" @endif>{{ __('All categories') }}</a>@foreach(['Mandatory','Prohibitory','Warning','Information'] as $cat)<a class="directory-pill" href="{{ route('learn.flashcards',['category'=>$cat]) }}" @if(($category ?? null)===$cat) aria-current="page" @endif>{{ __($cat) }}</a>@endforeach</nav>
    <span class="badge">{{ __('Card') }} {{ $signs->currentPage() }} / {{ number_format($total) }}</span> <a class="badge" href="{{ route('learn.flashcards',['shuffle'=>1]) }}">{{ __('Shuffle') }}</a>
    <img class="flashcard-image" src="{{ $sign->getFirstMedia()->getUrl() }}" alt="{{ __('Traffic sign to identify') }}" width="300" height="270" loading="eager" fetchpriority="high">
    <details class="flashcard-answer"><summary>{{ __('Reveal the answer') }}</summary><div><h2>{{ \App\Support\LearnerContent::text($sign,'name') }}</h2><p class="prose">{{ $sign->description }}</p><a href="{{ route('learn.detail',['traffic-sign',$sign->id]) }}">{{ __('View sign details →') }}</a></div></details>
    <div class="flashcard-mark" data-flashcard-mark="{{ $sign->id }}">
        <button class="button secondary" type="button" data-mark="known" aria-pressed="false">{{ __('I know this') }}</button>
        <button class="button secondary" type="button" data-mark="learning" aria-pressed="false">{{ __('Still learning') }}</button>
        <span class="muted" data-mark-summary role="status" data-known-template="{{ __(':count known') }}" data-learning-template="{{ __(':count still learning') }}" data-due-template="{{ __(':count due for review') }}"></span>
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
  const stateOf = v => typeof v === 'string' ? v : v?.state;
  const render = () => {
    const marks = read();
    const known = Object.values(marks).filter(v => stateOf(v) === 'known').length;
    const learning = Object.values(marks).filter(v => stateOf(v) === 'learning').length;
    const due = Object.values(marks).filter(v => v && typeof v === 'object' && v.due <= Date.now()).length;
    summary.textContent = known + learning ? summary.dataset.knownTemplate.replace(':count', known) + ' · ' + summary.dataset.learningTemplate.replace(':count', learning) + (due ? ' · ' + summary.dataset.dueTemplate.replace(':count', due) : '') : '';
    box.querySelectorAll('[data-mark]').forEach(b => b.setAttribute('aria-pressed', stateOf(marks[id]) === b.dataset.mark ? 'true' : 'false'));
  };
  box.querySelectorAll('[data-mark]').forEach(button => button.addEventListener('click', () => {
    const marks = read();
    const prev = marks[id] && typeof marks[id] === 'object' ? marks[id] : { interval: 1 };
    const interval = button.dataset.mark === 'known' ? Math.min(30, (prev.interval || 1) * 2) : 1;
    marks[id] = { state: button.dataset.mark, interval, due: Date.now() + interval * 86400000 };
    try { localStorage.setItem('flashcardMarks', JSON.stringify(marks)); } catch {}
    render();
  }));
  render();
  const revise = document.querySelector('[data-revise-learning]');
  const learningIds = Object.entries(read()).filter(([,v]) => (typeof v === 'string' ? v : v?.state) === 'learning' || (v && typeof v === 'object' && v.due <= Date.now())).map(([k]) => k);
  if (revise && learningIds.length && !new URLSearchParams(location.search).has('ids')) {
    revise.href = location.pathname + '?ids=' + learningIds.join(',');
    revise.hidden = false;
  }
  const summaryEl = document.querySelector('[data-flashcard-summary]');
  if (summaryEl) {
    const marks = read();
    const known = Object.values(marks).filter(v => stateOf(v) === 'known').length;
    const learning = Object.values(marks).filter(v => stateOf(v) === 'learning').length;
    const due = Object.values(marks).filter(v => v && typeof v === 'object' && v.due <= Date.now()).length;
    const markSummary = document.querySelector('[data-mark-summary]'); if (known + learning && markSummary) summaryEl.textContent += ' ' + markSummary.dataset.knownTemplate.replace(':count', known) + ' · ' + markSummary.dataset.learningTemplate.replace(':count', learning) + '.';
  }
})();
</script>
@endsection
