@extends('learner.layout')
@section('title',__('Premium'))
@section('description', __('See what Learn to Drive Premium includes and choose a plan.'))
@section('content')
@php($premium=auth()->check() && auth()->user()->hasPremium())
@php($offer=app(\App\Services\PremiumOffer::class))
@guest
@include('learner.tier-comparison')
@if($offer->checkoutAvailable())<p class="muted">{{ __('Online checkout is available after signup.') }}</p>@elseif($offer->manualReal())<p class="muted">{{ __('Contact the admin for Premium access after signup. Online eSewa/Khalti payment is coming soon; the admin handles payment for now.') }}</p>@elseif($offer->manualDemo())<p class="muted">{{ __('Try the Premium payment demo after signup. No real money is required.') }}</p>@endif
@else
<div class="page-heading"><p class="eyebrow">{{ __('LEARN FROM EVERY MISTAKE') }}</p><h1>{{ __('A little extra support.') }}<br>{{ __('A clearer way forward.') }}</h1><p class="lead">{{ __('Premium brings your difficult topics together and gives you a study assistant to help explain them.') }}</p></div>
@if($premium)<p class="badge">{{ __('Premium access active') }}</p>@endif
@endguest
@auth
@if($premium)
<p class="muted">{{ __('You already have Premium.') }}</p>
@elseif($offer->priceConfigured())
<p class="muted">@include('learner.premium-price')
@if($offer->manualDemo())
{{ __('You can simulate a payment below.') }}
@elseif($offer->manualReal())
{{ __('Online eSewa/Khalti payment is coming soon. For now, contact the admin for Premium access below — the admin handles payment and activates Premium after checking it.') }}
@endif
@if($offer->manualReal() || ($offer->checkoutAvailable() && config('payments.live')))
{{ __('If something goes wrong with a payment, contact support and we will look into a refund.') }}
@endif
</p>
@else
<p class="muted">{{ __('Premium pricing is not available right now. The price and access period will be shown before you pay.') }}</p>
@endif
@endauth
<p class="muted">{{ __('Students enrolled at an approved driving school get Premium while they are enrolled — no separate payment needed.') }}</p>
@auth
<div id="premium-checkout">@include('learner.payment-options')</div>
@endauth
@auth
<section class="section" aria-label="{{ __('Guest, free and Premium compared') }}">
<h2>{{ __('Guest, free and Premium') }}</h2>
<div class="compare-wrap" tabindex="0" role="region" aria-label="{{ __('Guest, free and Premium compared') }}">
<table class="compare-table plan-comparison">
<thead><tr><th scope="col"></th><th scope="col">{{ __('Guest') }}</th><th scope="col">{{ __('Free account') }}</th><th scope="col">Premium</th></tr></thead>
<tbody>
<tr><th scope="row">{{ __('Library, signs, flashcards, notices') }}</th><td aria-label="{{ __('Included') }}"><span aria-hidden="true">✓</span></td><td aria-label="{{ __('Included') }}"><span aria-hidden="true">✓</span></td><td aria-label="{{ __('Included') }}"><span aria-hidden="true">✓</span></td></tr>
<tr><th scope="row">{{ __('Scored practice and mock exam') }}</th><td>{{ __('Samples') }}</td><td aria-label="{{ __('Included') }}"><span aria-hidden="true">✓</span></td><td aria-label="{{ __('Included') }}"><span aria-hidden="true">✓</span></td></tr>
<tr><th scope="row">{{ __('Saved progress and streaks') }}</th><td aria-label="{{ __('Not included') }}"><span aria-hidden="true">—</span></td><td aria-label="{{ __('Included') }}"><span aria-hidden="true">✓</span></td><td aria-label="{{ __('Included') }}"><span aria-hidden="true">✓</span></td></tr>
<tr><th scope="row">{{ __('School booking') }}</th><td aria-label="{{ __('Not included') }}"><span aria-hidden="true">—</span></td><td aria-label="{{ __('Included') }}"><span aria-hidden="true">✓</span></td><td aria-label="{{ __('Included') }}"><span aria-hidden="true">✓</span></td></tr>
<tr><th scope="row">{{ __('AI study assistant and personalized revision set') }}</th><td aria-label="{{ __('Not included') }}"><span aria-hidden="true">—</span></td><td aria-label="{{ __('Not included') }}"><span aria-hidden="true">—</span></td><td aria-label="{{ __('Included') }}"><span aria-hidden="true">✓</span></td></tr>
</tbody></table></div></section>
@endauth
<section class="section" aria-label="{{ __('Premium preview') }}">
<h2>{{ __('See it before you decide') }}</h2>
<div class="grid">
<article class="card"><p class="eyebrow">{{ __('EXAMPLE · AI STUDY ASSISTANT') }}</p><p><strong>{{ __('You:') }}</strong> {{ __('Why is the answer “stop” at this sign?') }}</p><p><strong>{{ __('Assistant:') }}</strong> {{ __('Because the sign requires a complete stop before the line, even when the road looks clear. Check for traffic, then proceed when safe.') }}</p></article>
<article class="card"><p class="eyebrow">{{ __('EXAMPLE · WEAK-TOPIC REVISION') }}</p><p>{{ __('Your recent mistakes cluster around traffic signals. Premium mixes those missed questions with related ones, so you practise the topic, not just the answers you remember.') }}</p></article>
</div></section>
<p class="muted premium-note">{{ __('Regular practice, retrying questions you missed and the learning library remain available without Premium. AI explanations can be mistaken; refer to published resources and current official guidance.') }}</p>
@endsection
