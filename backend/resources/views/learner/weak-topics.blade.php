@if(($weakTopics ?? collect())->isNotEmpty())
<section class="card">
<h2>{{ __('Your weakest topics') }}</h2>
<p>{{ __('Ranked by questions answered incorrectly. Start a short 10-question test from your weakest topic.') }}</p>
<ol>
@foreach($weakTopics as $row)
<li><strong>{{ __($row['topic']) }}</strong> — {{ __(':wrong wrong of :answered answered (:rate% missed)', ['wrong'=>$row['wrong'],'answered'=>$row['answered'],'rate'=>$row['miss_rate']]) }}
@if(auth()->user()?->hasPremium())
<form action="{{ route('learn.practice.start') }}" method="post" class="actions">@csrf
<input type="hidden" name="mode" value="personalized">
<input type="hidden" name="category" value="{{ $row['topic'] }}">
<input type="hidden" name="count" value="10">
<button class="button secondary">{{ __('Practise weakest topic (10)') }}</button>
</form>
@endif
</li>
@endforeach
</ol>
@unless(auth()->user()?->hasPremium())
<p><a class="button" href="{{ route('learn.premium') }}">{{ __('Unlock weak-topic practice with Premium') }}</a></p>
@endunless
</section>
@endif
