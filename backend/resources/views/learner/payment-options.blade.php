@php($offer=app(\App\Services\PremiumOffer::class))
@php($gateways=collect($offer->gateways()))
@php($manualMethods=$offer->manualMethods())
@php($pendingManual=auth()->check() ? \App\Models\PremiumPayment::where('user_id',auth()->id())->where('gateway','manual')->where('status','Pending')->first() : null)
@php($lifetimePaid=auth()->check() && \App\Models\PremiumPayment::userHasLifetimePaidPremium(auth()->id()))
@php($pendingRequest=auth()->check() ? \App\Models\SupportTicket::where('user_id',auth()->id())->where('subject','Premium upgrade request')->whereIn('status',['New','In Progress'])->first() : null)
<section class="card premium-upgrade"><h2>{{ __($premium?'Extend Premium':'Upgrade to Premium') }}</h2>
@if($gateways->isNotEmpty())
@if(config('payments.lifetime'))<p><strong>{{ 'Rs' }} {{ number_format(config('payments.amount_paisa')/100, 2) }}</strong> {{ __('· Lifetime access. One-time payment; no automatic renewal.') }}</p>@else<p><strong>{{ 'Rs' }} {{ number_format(config('payments.amount_paisa')/100, 2) }}</strong> {{ __('for') }} {{ config('payments.days') }} {{ __('days. One-time payment; no automatic renewal.') }}</p>@endif
@unless(config('payments.live'))<p class="alert">{{ __('Sandbox checkout — test payments only.') }}</p>@endunless
@if($lifetimePaid)<p>{{ __('You already have lifetime Premium access.') }}</p>@else
@auth<div class="actions">@foreach($gateways as $gateway)<form method="post" action="{{ route('learn.payments.checkout') }}">@csrf<input type="hidden" name="gateway" value="{{ $gateway }}"><button class="button">{{ __('Pay with') }} {{ $gateway==='esewa'?'eSewa':'Khalti' }}</button></form>@endforeach</div>@endauth
@endif
@elseif($offer->priceConfigured())
<p>{{ __('Online eSewa/Khalti payment is coming soon. For now, contact the admin for Premium access — the admin handles payment and activates Premium after checking it.') }} @include('learner.premium-price')</p>
@else
<p>{{ __('Premium pricing is not available right now. The price and access period will be shown before you pay.') }}</p>
@endif
@if($gateways->isEmpty())
@unless($premium)@auth
@if($pendingRequest)
<p>{{ __('Your Premium request is with the admin team. No payment has been taken.') }} <a href="{{ route('learn.support.show',$pendingRequest) }}">{{ __('View status →') }}</a></p>
@else
<details class="premium-request"><summary class="button">{{ __('Request Premium upgrade') }}</summary>
<form action="{{ route('learn.premium.request') }}" method="post" class="stack">@csrf
<label>{{ __('Message to the admin team (optional)') }}<textarea name="message" rows="3" maxlength="2000" placeholder="{{ __('Anything you want the admin team to know (optional).') }}"></textarea></label>
<button class="button">{{ __('Send request') }}</button></form></details>
@endif
@endauth @endunless
@endif
@if(!$lifetimePaid && ($offer->manualAvailable() || $pendingManual))
<h3>{{ __($offer->manualDemo() ? 'Simulate a payment' : ($offer->manualReal() ? 'Contact the admin to pay' : 'Manual payment')) }}</h3>
@if($pendingManual)
<p>{{ __('Your manual payment is waiting for review.') }} <a href="{{ route('learn.payments.show',$pendingManual) }}">{{ __('View status →') }}</a></p>
@elseif($manualMethods)
@if($offer->manualDemo())<p class="alert">{{ __('Demo only — these are test accounts. Do not send real money.') }}</p>@endif
@if($offer->manualDemo())
<p>{{ __('Simulate a Rs :amount payment. Choose a method and enter sample details.', ['amount' => number_format(config('payments.amount_paisa')/100, 2)]) }}</p>
@else
<p>{{ __('Contact the admin for Premium access: pay Rs :amount to one of these accounts, then submit your details below. The admin checks the payment and activates Premium.', ['amount' => number_format(config('payments.amount_paisa')/100, 2)]) }}</p>
@endif
<ul>
@if(in_array('esewa',$manualMethods))<li>{{ __('eSewa ID:') }} {{ config('payments.manual.esewa_id') }}</li>@endif
@if(in_array('khalti',$manualMethods))<li>{{ __('Khalti ID:') }} {{ config('payments.manual.khalti_id') }}</li>@endif
@if(in_array('bank',$manualMethods))<li>{{ __('Bank transfer:') }} {{ config('payments.manual.bank_details') }}</li>@endif
</ul>
@if($offer->manualDemo())@include('learner.practice-notice')@endif
@auth<form method="post" data-submit-once action="{{ route('learn.payments.manual') }}" class="stack" enctype="multipart/form-data">@csrf
<label>{{ __('How did you pay?') }}<select name="method" required>@foreach($manualMethods as $method)<option value="{{ $method }}" @selected(old('method')===$method)>{{ $method==='esewa'?'eSewa':($method==='khalti'?'Khalti':__('Bank transfer')) }}</option>@endforeach</select></label>
<label>{{ __('Your name') }}<input name="sender_name" required maxlength="100" value="{{ old('sender_name') }}"></label>
<label>{{ __('Your account number / wallet number') }}<input name="sender" required maxlength="100" value="{{ old('sender') }}"></label>
<label>{{ __('Transaction reference') }}<input name="reference" required maxlength="100" value="{{ old('reference') }}"></label>
<label>{{ __('Note (optional)') }}<input name="note" maxlength="500" value="{{ old('note') }}"></label>
<x-upload-field name="screenshot" accept=".jpg,.jpeg,.png,.webp" :label="__('Payment screenshot (optional)')" :max-size-kb="5120" :invalid="$errors->has('screenshot')" />
<button class="button">{{ __($offer->manualDemo() ? 'Submit demo payment' : 'Submit manual payment') }}</button><p class="muted">{{ __('After you submit, your payment shows as Pending admin review. Once the admin approves it, Premium unlocks.') }}</p></form>@endauth
@endif
@endif
@auth<p><a href="{{ route('learn.payments') }}">{{ __('Payment history & status →') }}</a></p>@if(auth()->user()->premium_until?->isFuture())<p>{{ __('Paid access ends') }} {{ auth()->user()->premium_until->timezone('Asia/Kathmandu')->locale(app()->getLocale())->translatedFormat('d M Y, H:i') }} {{ __('Nepal time.') }}</p>@endif
@endauth
</section>
