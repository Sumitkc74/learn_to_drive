@extends('learner.layout')
@section('title',__('Premium'))
@section('description', __('See what Learn to Drive Premium includes and choose a plan.'))
@section('content')
@php($premium=auth()->check() && auth()->user()->hasPremium())
@guest
@include('learner.tier-comparison')
@if(config('payments.enabled') || config('payments.manual.enabled'))<p class="muted">{{ __('Request a manual upgrade after signup. Online checkout is coming soon.') }}</p>@endif
@else
<div class="page-heading"><p class="eyebrow">{{ __('LEARN FROM EVERY MISTAKE') }}</p><h1>{{ __('A little extra support.') }}<br>{{ __('A clearer way forward.') }}</h1><p class="lead">{{ __('Premium brings your difficult topics together and gives you a study assistant to help explain them.') }}</p></div>
@if($premium)<p class="badge">{{ __('Premium access active') }}</p>@endif
@endguest
@auth
@unless(config('payments.enabled'))
@if($premium)
<p class="muted">{{ __('You already have Premium.') }}</p>
@else
<p class="muted">{{ __('Premium is Rs 500, a one-time payment for lifetime access, with no automatic renewal.') }}
@if(config('payments.manual.enabled'))
@auth
{{ __(config('payments.manual.demo') ? 'You can simulate a payment below.' : 'You can pay manually below.') }}
@else
{{ __(config('payments.manual.demo') ? 'You can simulate a payment after creating an account.' : 'You can pay manually after creating an account.') }}
@endauth
@endif
@if(config('payments.manual.enabled') && !config('payments.manual.demo'))
{{ __('If something goes wrong with a payment, contact support and we will look into a refund.') }}
@endif
</p>
@endif
@endunless
@endauth
<p class="muted">{{ __('Students enrolled at an approved driving school get Premium while they are enrolled — no separate payment needed.') }}</p>
@auth
<div id="premium-checkout">@include('learner.payment-options')</div>
@endauth
@auth
<section class="section" aria-label="{{ __('Guest, free and Premium compared') }}">
<h2>{{ __('Guest, free and Premium') }}</h2>
<div class="compare-wrap"><table class="compare-table">
<thead><tr><th scope="col"></th><th scope="col">{{ __('Guest') }}</th><th scope="col">{{ __('Free account') }}</th><th scope="col">Premium</th></tr></thead>
<tbody>
<tr><th scope="row">{{ __('Library, signs, flashcards, notices') }}</th><td>✓</td><td>✓</td><td>✓</td></tr>
<tr><th scope="row">{{ __('Scored practice and mock exam') }}</th><td>{{ __('Samples') }}</td><td>✓</td><td>✓</td></tr>
<tr><th scope="row">{{ __('Saved progress and streaks') }}</th><td>—</td><td>✓</td><td>✓</td></tr>
<tr><th scope="row">{{ __('School booking') }}</th><td>—</td><td>✓</td><td>✓</td></tr>
<tr><th scope="row">{{ __('AI study assistant and weak-topic revision') }}</th><td>—</td><td>—</td><td>✓</td></tr>
</tbody></table></div></section>
@endauth
<section class="section" aria-label="{{ __('Premium preview') }}">
<h2>{{ __('See it before you decide') }}</h2>
<div class="grid">
<article class="card"><p class="eyebrow">{{ __('EXAMPLE · AI STUDY ASSISTANT') }}</p><p><strong>{{ __('You:') }}</strong> {{ __('Why is the answer “stop” at this sign?') }}</p><p><strong>{{ __('Assistant:') }}</strong> {{ __('Because the sign requires a complete stop before the line, even when the road looks clear. Check for traffic, then proceed when safe.') }}</p></article>
<article class="card"><p class="eyebrow">{{ __('EXAMPLE · WEAK-TOPIC REVISION') }}</p><p>{{ __('Your recent mistakes cluster around traffic signals. Premium builds a short revision set from those topics so you practise what you actually miss.') }}</p></article>
</div></section>
<p class="muted premium-note">{{ __('Regular practice and the learning library remain available without Premium. AI explanations can be mistaken; refer to published resources and current official guidance.') }}</p>
@endsection
