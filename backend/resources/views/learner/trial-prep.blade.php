@extends('learner.layout')
@section('title', __('Trial (practical test) preparation'))
@section('description', __('Prepare for the Nepal driving licence trial: an illustrative trial-course diagram, common mistakes to avoid, and where to find trial videos.'))
@section('content')
<div class="page-heading"><p class="eyebrow">{{ __('PRACTICAL TEST') }}</p><h1>{{ __('Trial preparation') }}</h1><p class="lead">{{ __('What a trial course usually includes, mistakes that cost marks, and where to watch trial practice. The exact course and marking differ by test centre and category.') }}</p>
<p><a href="{{ route('learn.licence-journey') }}">{{ __('← Back to the licence journey checklist') }}</a></p></div>

<section class="card"><h2>{{ __('Typical trial course (illustrative diagram)') }}</h2>
<p class="muted">{{ __('Illustrative only — this is not an official course layout. Your test centre layout, order of elements and marking may be different. Ask your driving school or test centre for the exact course.') }}</p>
<svg viewBox="0 0 640 360" role="img" aria-labelledby="trial-diagram-title trial-diagram-desc" style="max-width:100%;height:auto">
<title id="trial-diagram-title">{{ __('Illustrative trial course diagram') }}</title>
<desc id="trial-diagram-desc">{{ __('A loop showing a start point, a figure-eight, a slope, a parking bay, a narrow section and a stop line, in that order.') }}</desc>
<rect x="8" y="8" width="624" height="344" rx="16" fill="none" stroke="currentColor" stroke-width="2"/>
<path d="M70 300 H250 Q320 300 320 230 T390 160 H520 Q570 160 570 110 V70" fill="none" stroke="currentColor" stroke-width="26" opacity="0.15"/>
<path d="M70 300 H250 Q320 300 320 230 T390 160 H520 Q570 160 570 110 V70" fill="none" stroke="currentColor" stroke-width="2" stroke-dasharray="8 7"/>
<circle cx="70" cy="300" r="10" fill="currentColor"/>
<text x="52" y="332" font-size="14" fill="currentColor">{{ __('Start') }}</text>
<path d="M150 285 c-28-34 28-34 0 0 c-28 34 28 34 0 0" fill="none" stroke="currentColor" stroke-width="2"/>
<text x="105" y="252" font-size="14" fill="currentColor">{{ __('Figure-eight') }}</text>
<path d="M285 300 l45-28 h35 l-20 28 z" fill="none" stroke="currentColor" stroke-width="2"/>
<text x="282" y="332" font-size="14" fill="currentColor">{{ __('Slope / ramp') }}</text>
<rect x="430" y="128" width="86" height="44" fill="none" stroke="currentColor" stroke-width="2"/>
<text x="430" y="196" font-size="14" fill="currentColor">{{ __('Parking bay') }}</text>
<path d="M545 190 v-70 M585 190 v-70" stroke="currentColor" stroke-width="3"/>
<text x="508" y="216" font-size="14" fill="currentColor">{{ __('Narrow section') }}</text>
<path d="M545 70 h50" stroke="currentColor" stroke-width="5"/>
<text x="520" y="52" font-size="14" fill="currentColor">{{ __('Stop line') }}</text>
</svg>
<ul>
<li>{{ __('Figure-eight: slow, steady steering without touching the markers.') }}</li>
<li>{{ __('Slope / ramp: stop and move off again without rolling back.') }}</li>
<li>{{ __('Parking bay: park inside the lines, then leave the bay safely.') }}</li>
<li>{{ __('Narrow section and turns: keep a steady line and check mirrors.') }}</li>
<li>{{ __('Stop line: come to a complete stop where required.') }}</li>
</ul></section>

<section class="card"><h2>{{ __('Common mistakes to avoid') }}</h2>
<p class="muted">{{ __('General practice tips, not an official marking scheme.') }}</p>
<ul>
<li>{{ __('Touching or knocking a marker/cone by rushing the figure-eight or narrow section.') }}</li>
<li>{{ __('Rolling back on the slope, or stalling when moving off.') }}</li>
<li>{{ __('Parking outside the bay lines or needing many corrections.') }}</li>
<li>{{ __('Not stopping fully at the stop line, or stopping in the wrong place.') }}</li>
<li>{{ __('Forgetting mirrors, indicators and looking over your shoulder before turning or reversing.') }}</li>
<li>{{ __('Driving too fast for the course, or braking suddenly instead of slowing early.') }}</li>
<li>{{ __('Not wearing a seat belt (car) or helmet (motorcycle/scooter) where required.') }}</li>
</ul></section>

<section class="card"><h2>{{ __('Short videos') }}</h2>
<p>{{ __('No official DoTM trial-video channel could be verified on :date, so no video is embedded here as official. Use these labelled searches and check who uploaded a video before trusting it.', ['date' => '29 Dec 2026']) }}</p>
<ul>
<li><a href="https://www.youtube.com/results?search_query=Nepal+driving+licence+trial+test+figure+eight" target="_blank" rel="noopener noreferrer">{{ __('YouTube search: Nepal driving licence trial test (not official)') }} ↗</a></li>
<li><a href="https://www.youtube.com/results?search_query=Nepal+bike+trial+test+practice" target="_blank" rel="noopener noreferrer">{{ __('YouTube search: Nepal bike trial practice (not official)') }} ↗</a></li>
<li><a href="https://www.youtube.com/results?search_query=Nepal+car+trial+test+parking+slope" target="_blank" rel="noopener noreferrer">{{ __('YouTube search: Nepal car trial parking and slope (not official)') }} ↗</a></li>
</ul>
<p><a href="{{ route('learn.schools') }}">{{ __('Find a driving school to practise the trial') }}</a></p></section>
@endsection
