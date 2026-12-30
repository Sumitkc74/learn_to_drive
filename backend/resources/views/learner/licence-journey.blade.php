@extends('learner.layout')
@section('title', __('Licence journey checklist'))
@section('description', __('Step-by-step checklist for a new Nepal driving licence: online application, medical, written exam, trial, licence fee and card collection, with official sources.'))
@section('content')
<div class="page-heading"><p class="eyebrow">{{ __('NEW LICENCE, STEP BY STEP') }}</p><h1>{{ __('Licence journey checklist') }}</h1><p class="lead">{{ __('From the online application to collecting your licence card. Tick each step off as you finish it. Rules and fees can differ by province, so always confirm the current details on the official portal or at your transport office.') }}</p></div>

<p class="muted">{{ __('Sources checked on :date. Steps marked unverified could not be confirmed on an official page and must be checked with your transport office.', ['date' => '29 Dec 2026']) }}</p>

<ol class="stack">
<li class="card"><label><input type="checkbox"> <strong>{{ __('1. Apply online on your province portal') }}</strong></label>
<p>{{ __('Start at the official Department of Transport Management (DoTM) hub and choose your province, then choose New Driving License. Use only an official address ending in .gov.np.') }}</p>
<p><a class="button" href="https://edlvrs.dotm.gov.np/" target="_blank" rel="noopener noreferrer">{{ __('Open the official DoTM licence portal hub') }} ↗</a></p>
<p class="muted">{{ __('Reported, not verified on an official page: you may need your National ID number and a mobile number registered in your own name.') }}</p></li>

<li class="card"><label><input type="checkbox"> <strong>{{ __('2. Medical examination') }}</strong></label>
<p>{{ __('Complete the medical examination shown in your application. Where and by whom it must be done can differ by province — follow the instructions in your portal.') }}</p></li>

<li class="card"><label><input type="checkbox"> <strong>{{ __('3. Office approval and application fee') }}</strong></label>
<p>{{ __('Your transport office approves the application, then you pay the application fee. The amount is not shown here because fees differ by province and change — check the amount in your portal before paying, and never pay through a site that does not end in .gov.np.') }}</p></li>

<li class="card"><label><input type="checkbox"> <strong>{{ __('4. Written exam (likhit)') }}</strong></label>
<p>{{ __('Sit the written exam on your scheduled date. DoTM publishes the official 2082-83 question collections for Category B and Category A/K; practise from those collections.') }}</p>
<p><a href="{{ route('learn.practice') }}">{{ __('Practise written questions') }}</a> · <a href="https://www.dotm.gov.np/content/111/-b--written-examination-questions-for-class-2082-83/" target="_blank" rel="noopener noreferrer">{{ __('Official Category B questions 2082-83 (DoTM)') }} ↗</a> · <a href="https://www.dotm.gov.np/content/112/written-test-questions-2082-83-for--ak--class/" target="_blank" rel="noopener noreferrer">{{ __('Official Category A/K questions 2082-83 (DoTM)') }} ↗</a></p>
<p class="muted">{{ __('Unverified: the number of questions, time limit and pass mark are not stated here because they could not be confirmed on an official page. Check your admit card or transport office.') }}</p></li>

<li class="card"><label><input type="checkbox"> <strong>{{ __('5. Trial (practical driving test)') }}</strong></label>
<p>{{ __('After passing the written exam, take the practical trial for your category.') }}</p>
<p><a href="{{ route('learn.trial-prep') }}">{{ __('Prepare for the trial: course diagram, common mistakes and videos') }}</a></p></li>

<li class="card"><label><input type="checkbox"> <strong>{{ __('6. Licence fee') }}</strong></label>
<p>{{ __('Pay the licence fee shown in your portal. As with the application fee, the amount differs by province and category, so it is not listed here.') }}</p></li>

<li class="card"><label><input type="checkbox"> <strong>{{ __('7. Licence generation and card collection') }}</strong></label>
<p>{{ __('Your licence is generated and the card is printed. DoTM publishes lists of printed licences sent to transport offices; check the list or your portal, then collect your card from your office.') }}</p>
<p><a href="https://dotm.gov.np/category/details-of-printed-licenses/" target="_blank" rel="noopener noreferrer">{{ __('Printed licence lists (DoTM)') }} ↗</a></p>
<p class="muted">{{ __('Unverified: how long printing takes and exactly what to bring when collecting. Ask your transport office.') }}</p></li>
</ol>

<section class="card"><h2>{{ __('Sources') }}</h2>
<ul>
<li>{{ __('Official:') }} <a href="https://www.dotm.gov.np/content/111/-b--written-examination-questions-for-class-2082-83/" target="_blank" rel="noopener noreferrer">DoTM — Category B written examination questions 2082-83</a></li>
<li>{{ __('Official:') }} <a href="https://www.dotm.gov.np/content/112/written-test-questions-2082-83-for--ak--class/" target="_blank" rel="noopener noreferrer">DoTM — Category A/K written test questions 2082-83</a></li>
<li>{{ __('Official:') }} <a href="https://dotm.gov.np/category/details-of-printed-licenses/" target="_blank" rel="noopener noreferrer">DoTM — details of printed licences</a></li>
<li>{{ __('Official notices:') }} <a href="{{ config('services.dotm.notices_url', 'https://dotm.gov.np/') }}" target="_blank" rel="noopener noreferrer">dotm.gov.np</a></li>
<li>{{ __('Secondary (stage order and province portals; not official):') }} <a href="https://hamropedia.com/driving-licence-online-form/" target="_blank" rel="noopener noreferrer">hamropedia.com/driving-licence-online-form</a>; <a href="https://www.hamrolicense.com/blog/how-to-apply-driving-licence-online-nepal-2026" target="_blank" rel="noopener noreferrer">hamrolicense.com</a></li>
</ul>
<p class="muted">{{ __('Learn to Drive is not endorsed by DoTM. This checklist is a study aid, not an official notice.') }}</p></section>
@endsection
