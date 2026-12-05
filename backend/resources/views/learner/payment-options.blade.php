@php($gateways=collect(['khalti','esewa'])->filter(fn($g)=>app(\App\Services\PremiumGateway::class)->ready($g)))
@php($manualMethods=app(\App\Http\Controllers\Learner\PaymentController::class)->manualMethods())
@php($pendingManual=auth()->check() ? \App\Models\PremiumPayment::where('user_id',auth()->id())->where('gateway','manual')->where('status','Pending')->first() : null)
@php($lifetimePaid=auth()->check() && \App\Models\PremiumPayment::userHasLifetimePaidPremium(auth()->id()))
@php($pendingRequest=auth()->check() ? \App\Models\SupportTicket::where('user_id',auth()->id())->where('subject','Premium upgrade request')->whereIn('status',['New','In Progress'])->first() : null)
<section class="card premium-upgrade"><h2>{{ __($premium?'Extend Premium':'Upgrade to Premium') }}</h2>
@if($gateways->isNotEmpty())
@if((int)config('payments.amount_paisa')>0)
@if(config('payments.lifetime'))<p><strong>{{ __('NPR') }} {{ number_format(config('payments.amount_paisa')/100,2) }}</strong> {{ __('· Lifetime access. One-time payment; no automatic renewal.') }}</p>@else<p><strong>{{ __('NPR') }} {{ number_format(config('payments.amount_paisa')/100,2) }}</strong> {{ __('for') }} {{ config('payments.days') }} {{ __('days. One-time payment; no automatic renewal.') }}</p>@endif
@unless(config('payments.live'))<p class="alert">{{ __('Sandbox checkout — test payments only.') }}</p>@endunless
@if($lifetimePaid)<p>{{ __('You already have lifetime Premium access.') }}</p>@else
@auth<div class="actions">@foreach($gateways as $gateway)<form method="post" action="{{ route('learn.payments.checkout') }}">@csrf<input type="hidden" name="gateway" value="{{ $gateway }}"><button class="button">{{ __('Pay with') }} {{ $gateway==='esewa'?'eSewa':'Khalti' }}</button></form>@endforeach</div>@endauth
@endif
@else
<p class="alert">{{ __('The price is not available right now. Please try again later.') }}</p>
@endif
@else
<p>{{ __('Online checkout (Khalti / eSewa) is coming soon. Premium is Rs 500, a one-time payment for lifetime access.') }}</p>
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
@if(!$lifetimePaid && config('payments.manual.enabled'))
<h3>{{ __(config('payments.manual.demo') ? 'Simulate a payment' : 'Pay manually') }}</h3>
@if($pendingManual)
<p>{{ __('Your manual payment is waiting for review.') }} <a href="{{ route('learn.payments.show',$pendingManual) }}">{{ __('View status →') }}</a></p>
@elseif($manualMethods)
@if((int)config('payments.amount_paisa')>0)
@if(config('payments.manual.demo'))<p class="alert">{{ __('Demo only — these are test accounts. Do not send real money.') }}</p>@endif
@if(config('payments.manual.demo'))
<p>{{ __('Simulate a NPR :amount payment. Choose a method and enter sample details.', ['amount' => number_format(config('payments.amount_paisa')/100,2)]) }}</p>
@else
<p>{{ __('Pay NPR :amount to one of these accounts, then submit your details below.', ['amount' => number_format(config('payments.amount_paisa')/100,2)]) }}</p>
@endif
<ul>
@if(in_array('esewa',$manualMethods))<li>{{ __('eSewa ID:') }} {{ config('payments.manual.esewa_id') }}</li>@endif
@if(in_array('khalti',$manualMethods))<li>{{ __('Khalti ID:') }} {{ config('payments.manual.khalti_id') }}</li>@endif
@if(in_array('bank',$manualMethods))<li>{{ __('Bank transfer:') }} {{ config('payments.manual.bank_details') }}</li>@endif
</ul>
@if(config('payments.manual.demo'))@include('learner.practice-notice')@endif
@auth<form method="post" data-submit-once action="{{ route('learn.payments.manual') }}" class="stack" enctype="multipart/form-data">@csrf
<label>{{ __('How did you pay?') }}<select name="method" required>@foreach($manualMethods as $method)<option value="{{ $method }}" @selected(old('method')===$method)>{{ $method==='esewa'?'eSewa':($method==='khalti'?'Khalti':__('Bank transfer')) }}</option>@endforeach</select></label>
<label>{{ __('Your name') }}<input name="sender_name" required maxlength="100" value="{{ old('sender_name') }}"></label>
<label>{{ __('Your account number / wallet number') }}<input name="sender" required maxlength="100" value="{{ old('sender') }}"></label>
<label>{{ __('Transaction reference') }}<input name="reference" required maxlength="100" value="{{ old('reference') }}"></label>
<label>{{ __('Note (optional)') }}<input name="note" maxlength="500" value="{{ old('note') }}"></label>
<x-upload-field name="screenshot" accept=".jpg,.jpeg,.png,.webp" :label="__('Payment screenshot (optional)')" :max-size-kb="5120" :invalid="$errors->has('screenshot')" />
<button class="button">{{ __(config('payments.manual.demo') ? 'Submit demo payment' : 'Submit manual payment') }}</button><p class="muted">{{ __('After you submit, your payment shows as Pending admin review. Once the admin approves it, Premium unlocks.') }}</p></form>@endauth
@else
<p class="alert">{{ __('The price is not available right now. Please try again later.') }}</p>
@endif
@else
<p>{{ __('Manual payment details are being set up. Contact support and we will help you upgrade.') }}</p>
@endif
@endif
@auth<p><a href="{{ route('learn.payments') }}">{{ __('Payment history & status →') }}</a></p>@if(auth()->user()->premium_until?->isFuture())<p>{{ __('Paid access ends') }} {{ auth()->user()->premium_until->timezone('Asia/Kathmandu')->locale(app()->getLocale())->translatedFormat('d M Y, H:i') }} {{ __('Nepal time (GMT+5:45).') }}</p>@endif
@endauth
</section>
