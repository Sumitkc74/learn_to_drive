@if(($weakTopics ?? collect())->isNotEmpty())
<section class="card">
<h2>{{ __('Your weakest topics') }}</h2>
<p>{{ __('Ranked by questions answered incorrectly. Retry the questions you missed in your weakest topic, free.') }}</p>
<ol>
@foreach($weakTopics as $row)
<li><strong>{{ __($row['topic']) }}</strong> — {{ __(':wrong wrong of :answered answered (:rate% missed)', ['wrong'=>$row['wrong'],'answered'=>$row['answered'],'rate'=>$row['miss_rate']]) }}
<form action="{{ route('learn.practice.start') }}" method="post" class="actions">@csrf
<input type="hidden" name="mode" value="{{ auth()->user()?->hasPremium() ? 'personalized' : 'revision' }}">
<input type="hidden" name="category" value="{{ $row['topic'] }}">
<input type="hidden" name="count" value="10">
<button class="button secondary">{{ auth()->user()?->hasPremium() ? __('Practise weakest topic (10)') : __('Retry what I missed (10)') }}</button>
</form>
</li>
@endforeach
</ol>
@unless(auth()->user()?->hasPremium())
<p class="muted">{{ __('Premium adds a personalized mix of missed and related questions, plus the AI study coach.') }} <a href="{{ route('learn.premium') }}">{{ __('See Premium →') }}</a></p>
@endunless
<p><a href="{{ route('learn.revision') }}">{{ __('Review all questions I missed →') }}</a></p>
</section>
@endif
