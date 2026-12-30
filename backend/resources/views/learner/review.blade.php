@extends('learner.layout')
@section('title',__('Review and study plan'))
@section('content')
<div class="page-heading"><p class="eyebrow">{{ __('REVIEW · STUDY PLAN') }}</p><h1>{{ __('Review what is due today') }}</h1><p class="lead">{{ __('Signs you are still learning and questions you missed come back after 1 day, then 3 days, then 7 days.') }}</p></div>

<section class="card" aria-labelledby="due-title">
<h2 id="due-title">{{ __('Due for review') }}</h2>
@if($summary['due'])
<p>{{ trans_choice(':count item is due now|:count items are due now', $summary['due'], ['count' => $summary['due']]) }} · {{ trans_choice(':count sign|:count signs', $summary['due_signs'], ['count' => $summary['due_signs']]) }} · {{ trans_choice(':count question|:count questions', $summary['due_questions'], ['count' => $summary['due_questions']]) }}</p>
@else
<p>{{ __('Nothing is due right now.') }}@if($summary['next_due_at']) {{ __('Your next review is due on :date.', ['date' => $summary['next_due_at']->copy()->timezone('Asia/Kathmandu')->locale(app()->getLocale())->translatedFormat('d M Y')]) }}@endif</p>
<p class="muted">{{ __('Mark a sign as “Still learning”, or miss a practice question, and it will appear here tomorrow.') }}</p>
@endif
@if($summary['due_questions'])
<form action="{{ route('learn.practice.start') }}" method="post">@csrf<input type="hidden" name="mode" value="review"><input type="hidden" name="count" value="{{ min(25, max(5, $summary['due_questions'])) }}"><button class="button">{{ __('Practise due questions →') }}</button></form>
@endif
@if($summary['due_signs'])
<p><a class="button secondary" href="{{ route('learn.flashcards', ['ids' => $due->where('item_type','sign')->pluck('item_id')->implode(',')]) }}">{{ __('Revise due signs →') }}</a></p>
@endif
@if($due->isNotEmpty())
<ul>
@foreach($due as $item)
<li>
@if($item->item_type === 'sign')
<strong>{{ __('Sign') }}:</strong> {{ \App\Support\LearnerContent::text($item->content, 'name') }}
<form action="{{ route('learn.review.sign', $item->item_id) }}" method="post" class="actions">@csrf<input type="hidden" name="state" value="known"><button class="button secondary">{{ __('I know this') }}</button></form>
<form action="{{ route('learn.review.sign', $item->item_id) }}" method="post" class="actions">@csrf<input type="hidden" name="state" value="learning"><button class="button secondary">{{ __('Still learning') }}</button></form>
@else
<strong>{{ __('Question') }}:</strong> {{ $item->content->question }}
@endif
</li>
@endforeach
</ul>
@endif
</section>

<section class="card" aria-labelledby="plan-title">
<h2 id="plan-title">{{ __('Your study plan') }}</h2>
@if($plan['needs_setup'])
<p>{{ __('Tell us your licence category and exam date. We will suggest what to study each day.') }}</p>
@elseif($plan['days_left'] === 0)
<p>{{ __('Your exam is today. Keep it light: review what is due and look at a few signs.') }}</p>
@elseif($plan['days_left'] < 0)
<p>{{ __('Your exam date has passed. Add your next exam date to update your plan.') }}</p>
@else
<p>{{ trans_choice(':count day until your exam|:count days until your exam', $plan['days_left'], ['count' => $plan['days_left']]) }} · {{ $plan['licence_category'] === 'A/K' ? __('Category A/K (motorcycle/scooter)') : __('Category B (car/jeep/van)') }}</p>
@endif
<h3>{{ __('Today') }}</h3>
<ul>
@if($plan['due_count'])<li>{{ trans_choice('Review :count due item first.|Review :count due items first.', $plan['due_count'], ['count' => $plan['due_count']]) }}</li>@endif
<li>{{ __('Practise :count questions.', ['count' => $plan['questions_today']]) }}@if($plan['focus_topic']) {{ __('Focus on :topic, your weakest topic.', ['topic' => __(preg_replace('/(?<!^)[A-Z]/', ' $0', $plan['focus_topic']))]) }}@endif</li>
<li>{{ __('Look at :count sign flashcards.', ['count' => $plan['signs_today']]) }}</li>
@if($plan['mock_today'])<li>{{ __('Take one 30-minute mock exam.') }}</li>@endif
</ul>
<div class="actions">
<form action="{{ route('learn.practice.start') }}" method="post">@csrf<input type="hidden" name="count" value="{{ $plan['questions_today'] }}">@if($plan['licence_category'])<input type="hidden" name="licence_category" value="{{ $plan['licence_category'] }}">@endif @if($plan['focus_topic'])<input type="hidden" name="category" value="{{ $plan['focus_topic'] }}">@endif<button class="button">{{ __('Start today’s practice →') }}</button></form>
<a class="button secondary" href="{{ route('learn.flashcards') }}">{{ __('Sign flashcards') }}</a>
@if($plan['mock_today'])<a class="button secondary" href="{{ route('learn.practice') }}#mock-exam">{{ __('Mock exam') }}</a>@endif
</div>
<form class="stack" action="{{ route('learn.review.plan') }}" method="post">@csrf
<label>{{ __('Licence category') }}<select name="licence_category"><option value="">{{ __('Choose a category') }}</option><option value="A/K" @selected(old('licence_category', $plan['licence_category']) === 'A/K')>{{ __('Category A/K (motorcycle/scooter)') }}</option><option value="B" @selected(old('licence_category', $plan['licence_category']) === 'B')>{{ __('Category B (car/jeep/van)') }}</option></select></label>
<label>{{ __('Exam date') }}<input type="date" name="exam_date" value="{{ old('exam_date', $plan['exam_date']?->toDateString()) }}" min="{{ now('Asia/Kathmandu')->toDateString() }}"></label>
<p class="muted">{{ __('You can change these any time. Leave them empty if you do not know yet.') }}</p>
<button class="button">{{ __('Save my study plan') }}</button>
</form>
</section>
@endsection
