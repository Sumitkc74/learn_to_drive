@extends('learner.layout')
@section('title',__($attempt->completed_at?'Your results':'Practice session'))
@section('content')
<div class="page-heading"><p class="eyebrow">{{ __($attempt->completed_at?'SESSION COMPLETE':'TAKE YOUR TIME') }}</p><h1>{{ __($attempt->completed_at?'Here’s how you did.':'Let’s put it into practice.') }}</h1>@if($attempt->completed_at)<p class="lead">{{ __('You answered :score of :total correctly.', ['score'=>$attempt->score,'total'=>count($attempt->questions)]) }}</p>@if($attempt->mode==='mock' && count($attempt->questions)>0)
@php $mockTotal = count($attempt->questions); $mockNeeded = (int) ceil($mockTotal * 0.6); $mockPercent = (int) round($attempt->score / $mockTotal * 100); @endphp
<p class="badge">{{ __($attempt->score>=$mockNeeded ? 'Mock result: Pass. You scored :score of :total (:percent%). The pass mark is 60% (:needed of :total). This is a study mock, not an official result.' : 'Mock result: Not yet. You scored :score of :total (:percent%). The pass mark is 60% (:needed of :total). This is a study mock, not an official result.', ['score'=>$attempt->score,'total'=>$mockTotal,'percent'=>$mockPercent,'needed'=>$mockNeeded]) }}</p>@endif<a class="button" href="{{ route('learn.practice') }}">{{ __('Practise again →') }}</a>@else<p>{{ __(':count questions · Answer every question before submitting.', ['count'=>count($attempt->questions)]) }}</p>@endif</div>
<form method="post" class="stack" @unless($attempt->completed_at) data-draft-url="{{ route('learn.practice.draft',$attempt) }}" data-saving="{{ __('Saving answers...') }}" data-saved="{{ __('Answers saved.') }}" data-save-error="{{ __('Could not save. Use Save and continue later to retry.') }}" @endunless>@csrf
@foreach($attempt->questions as $q)<fieldset class="card question"><legend>{{ __('Question') }} {{ $loop->iteration }}</legend>@unless($attempt->completed_at)<button class="button secondary flag-button" type="button" data-flag aria-pressed="false" aria-label="{{ __('Flag for review, question :number', ['number' => $loop->iteration]) }}">{{ __('Flag for review') }}</button>@endunless
@php $collectionYear = \App\Models\Question::collectionYearForSource($q['source'] ?? null); @endphp
@if($collectionYear)<p><span class="badge">{{ __('Collection year :year (official pool)', ['year' => $collectionYear]) }}</span></p>
@endif
<h2>{{ $q['text'] }}</h2>@if($questions[$q['id']]->image_url)<img class="content-image" src="{{ $questions[$q['id']]->image_url }}" alt="{{ $questions[$q['id']]->image_alt }}">@endif
@foreach($q['options'] as $letter=>$option)
@if($attempt->completed_at)<div @class(['option','correct'=>$letter===$q['correct'],'incorrect'=>$letter===$attempt->answers[$q['id']] && $letter!==$q['correct']])><strong>{{ $letter }}</strong> {{ $option }} @if($letter===$q['correct'])<span>{{ __('✓ Correct answer') }}</span>@endif @if($letter===$attempt->answers[$q['id']])<span>{{ __('· Your answer') }}</span>@endif</div>
@else<label class="option"><input type="radio" name="answers[{{ $q['id'] }}]" value="{{ $letter }}" required @checked(old('answers.'.$q['id'],$attempt->answers[$q['id']] ?? null)===$letter)><strong>{{ $letter }}</strong> {{ $option }}</label>@endif
@endforeach
@if($attempt->completed_at)<div class="explanation"><strong>{{ __('Why?') }}</strong><p class="prose">{{ app(\App\Services\QuestionExplanationDisplay::class)->forSnapshot($q)['text'] }}</p></div>@endif
@if($attempt->completed_at && ($attempt->answers[$q['id']] ?? null) !== $q['correct'])
@if(session('explanation_'.$q['id']))<div class="explanation"><strong>{{ __('Why your answer was wrong') }}</strong><p class="prose">{{ session('explanation_'.$q['id']) }}</p></div>
@elseif(\App\Services\QuestionExplanationDisplay::isSourceOnly($q['explanation'] ?? null))<p><button class="button secondary" type="submit" name="question_id" value="{{ $q['id'] }}" formaction="{{ route('learn.practice.explain',$attempt) }}" formnovalidate aria-label="{{ auth()->user()->hasPremium() ? __('Explain my answer, question :number', ['number' => $loop->iteration]) : __('Explain my answer (Premium), question :number', ['number' => $loop->iteration]) }}">{{ auth()->user()->hasPremium() ? __('Explain my answer') : __('Explain my answer (Premium)') }}</button></p>@endif
@endif<a class="report-link" href="{{ route('learn.report',['question',$q['id']]) }}" target="_blank" rel="noopener" aria-label="{{ __('Report an issue with this question, question :number', ['number' => $loop->iteration]) }}">{{ __('Report an issue with this question ↗') }}</a></fieldset>@endforeach
@unless($attempt->completed_at)<p class="muted">{{ __('You can resume until :time.',['time'=>$attempt->expires_at->timezone('Asia/Kathmandu')->format('H:i')]) }} {{ __('Nepal time.') }}</p><p><span>{{ __('Time remaining') }}: </span><span data-session-countdown="{{ $attempt->expires_at->toIso8601String() }}" role="timer" data-server-now="{{ now()->toIso8601String() }}" data-auto-finalize="{{ $attempt->mode==='mock'?'true':'false' }}"></span></p><p id="draft-status" role="status" aria-live="polite"></p><p class="muted" data-answer-summary role="status" aria-live="polite" data-answered-template="{{ __(':answered of :total answered') }}" data-flagged-template="{{ __(':count flagged for review') }}"></p><button class="button secondary" type="submit" name="_method" value="PATCH" formaction="{{ route('learn.practice.draft',$attempt) }}" formnovalidate>{{ __('Save and continue later') }}</button><button class="button">{{ __('Check my answers →') }}</button>@endunless</form>
@if($attempt->completed_at)
<div class="actions">
@if(collect($attempt->questions)->contains(fn($q)=>($attempt->answers[$q['id']] ?? null) !== $q['correct']))
<form action="{{ route('learn.practice.start') }}" method="post">@csrf<input type="hidden" name="mode" value="revision"><input type="hidden" name="count" value="20"><button class="button">{{ __('Retry what I missed →') }}</button></form>
<a href="{{ route('learn.revision') }}">{{ __('Review my mistakes') }}</a>
@endif
@if(auth()->user()->hasPremium())<a href="{{ route('learn.premium.chat') }}">{{ __('Ask the Gemini study coach') }}</a>@endif
</div>
@endif
@unless($attempt->completed_at)<script>
(() => {
  const summary = document.querySelector('[data-answer-summary]');
  const update = () => {
    const groups = new Set([...document.querySelectorAll('input[type=radio][name^="answers"]')].map(i => i.name));
    const answered = new Set([...document.querySelectorAll('input[type=radio][name^="answers"]:checked')].map(i => i.name));
    const flagged = document.querySelectorAll('[data-flag][aria-pressed=true]').length;
    if (summary) summary.textContent = summary.dataset.answeredTemplate.replace(':answered', answered.size).replace(':total', groups.size) + (flagged ? ' · ' + summary.dataset.flaggedTemplate.replace(':count', flagged) : '');
  };
  document.querySelectorAll('[data-flag]').forEach(button => button.addEventListener('click', () => {
    const on = button.getAttribute('aria-pressed') !== 'true';
    button.setAttribute('aria-pressed', on ? 'true' : 'false');
    button.closest('fieldset')?.classList.toggle('flagged', on);
    update();
  }));
  document.addEventListener('change', update);
  update();
})();
</script><script src="{{ asset('js/learner-practice.js').'?v='.filemtime(public_path('js/learner-practice.js')) }}" defer></script>@endunless
<script src="{{ asset('js/learner-countdown.js').'?v='.filemtime(public_path('js/learner-countdown.js')) }}" defer></script>
@endsection

