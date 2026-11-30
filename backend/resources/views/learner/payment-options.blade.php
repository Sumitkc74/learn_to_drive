@php($gateways=collect(['khalti','esewa'])->filter(fn($g)=>app(\App\Services\PremiumGateway::class)->ready($g)))
@php($manualMethods=app(\App\Http\Controllers\Learner\PaymentController::class)->manualMethods())
@php($pendingManual=auth()->check() ? \App\Models\PremiumPayment::where('user_id',auth()->id())->where('gateway','manual')->where('status','Pending')->first() : null)
<section class="card premium-upgrade"><h2>{{ __($premium?'Extend Premium':'Upgrade to Premium') }}</h2>
@if($gateways->isNotEmpty())
@if((int)config('payments.amount_paisa')>0)
@if(config('payments.lifetime'))<p><strong>{{ __('NPR') }} {{ number_format(config('payments.amount_paisa')/100,2) }}</strong> {{ __('· Lifetime access. One-time payment; no automatic renewal.') }}</p>@else<p><strong>{{ __('NPR') }} {{ number_format(config('payments.amount_paisa')/100,2) }}</strong> {{ __('for') }} {{ config('payments.days') }} {{ __('days. One-time payment; no automatic renewal.') }}</p>@endif
@unless(config('payments.live'))<p class="alert">{{ __('Sandbox checkout — test payments only.') }}</p>@endunless
@auth<div class="actions">@foreach($gateways as $gateway)<form method="post" action="{{ route('learn.payments.checkout') }}">@csrf<input type="hidden" name="gateway" value="{{ $gateway }}"><button class="button">{{ __('Pay with') }} {{ $gateway==='esewa'?'eSewa':'Khalti' }}</button></form>@endforeach</div>@endauth
@else
<p class="alert">{{ __('The price is not available right now. Please try again later.') }}</p>
@endif
@else
<p>{{ __('Online checkout (Khalti / eSewa) is coming soon. Premium is Rs 500, a one-time payment for lifetime access.') }}</p>
@unless($premium)@auth<form action="{{ route('learn.premium.request') }}" method="post">@csrf<button class="button">{{ __('Request Premium upgrade') }}</button></form>@endauth @endunless
@endif
@if(!$premium && config('payments.manual.enabled'))
<h3>{{ __('Pay manually') }}</h3>
@if($pendingManual)
<p>{{ __('Your manual payment is waiting for review.') }} <a href="{{ route('learn.payments.show',$pendingManual) }}">{{ __('View status →') }}</a></p>
@elseif($manualMethods)
@if((int)config('payments.amount_paisa')>0)
@if(config('payments.manual.demo'))<p class="alert">{{ __('Demo only — these are test accounts. Do not send real money.') }}</p>@endif
<p>{{ __('Pay') }} <strong>{{ __('NPR') }} {{ number_format(config('payments.amount_paisa')/100,2) }}</strong> {{ __('to one of these accounts, then submit your transaction reference below. The admin team will check it and activate Premium.') }}</p>
<ul>
@if(in_array('esewa',$manualMethods))<li>{{ __('eSewa ID:') }} {{ config('payments.manual.esewa_id') }}</li>@endif
@if(in_array('khalti',$manualMethods))<li>{{ __('Khalti ID:') }} {{ config('payments.manual.khalti_id') }}</li>@endif
@if(in_array('bank',$manualMethods))<li>{{ __('Bank transfer:') }} {{ config('payments.manual.bank_details') }}</li>@endif
</ul>
@auth<form method="post" action="{{ route('learn.payments.manual') }}" class="stack">@csrf
<label>{{ __('How did you pay?') }}<select name="method" required>@foreach($manualMethods as $method)<option value="{{ $method }}" @selected(old('method')===$method)>{{ $method==='esewa'?'eSewa':($method==='khalti'?'Khalti':__('Bank transfer')) }}</option>@endforeach</select></label>
<label>{{ __('Transaction reference') }}<input name="reference" required maxlength="100" value="{{ old('reference') }}"></label>
<label>{{ __('Your wallet number / account name') }}<input name="sender" required maxlength="100" value="{{ old('sender') }}"></label>
<label>{{ __('Note (optional)') }}<input name="note" maxlength="500" value="{{ old('note') }}"></label>
<button class="button">{{ __('Submit manual payment') }}</button></form>@endauth
@else
<p class="alert">{{ __('The price is not available right now. Please try again later.') }}</p>
@endif
@else
<p>{{ __('Manual payment details are being set up. Contact support and we will help you upgrade.') }}</p>
@endif
@endif
@auth<p><a href="{{ route('learn.payments') }}">{{ __('Payment history & status →') }}</a></p>@if(auth()->user()->premium_until?->isFuture())<p>{{ __('Paid access ends') }} {{ auth()->user()->premium_until->timezone('Asia/Kathmandu')->locale(app()->getLocale())->translatedFormat('d M Y, H:i') }} {{ __('Nepal time.') }}</p>@endif
@endauth
</section>
