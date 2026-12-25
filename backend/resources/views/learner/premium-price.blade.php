@php($premiumAmountPaisa = (int) config('payments.amount_paisa'))
@php($premiumPrice = number_format($premiumAmountPaisa / 100, 2))
@php($premiumDays = (int) config('payments.days'))
@php($premiumConfigured = $premiumAmountPaisa > 0 && (config('payments.lifetime') || $premiumDays > 0))
@php($premiumPriceVariant = $variant ?? 'sentence')
@if($premiumPriceVariant === 'card')
@if($premiumConfigured)<p><strong>{{ __('Rs :amount', ['amount' => $premiumPrice]) }}</strong> @if(config('payments.lifetime')){{ __('· Lifetime access') }}@else{{ __('for :days days', ['days' => $premiumDays]) }}@endif</p>@else<p><strong>{{ __('Premium price is not set yet') }}</strong></p><p>{{ __('Checkout will be available once configured.') }}</p>@endif
@elseif($premiumPriceVariant === 'terms')
@if($premiumConfigured && config('payments.lifetime')){{ __('Premium is a one-time payment of Rs :amount for lifetime access that unlocks the study chatbot and revision modules.', ['amount' => $premiumPrice]) }}@elseif($premiumConfigured){{ __('Premium is a one-time payment of Rs :amount for :days days of access that unlocks the study chatbot and revision modules.', ['amount' => $premiumPrice, 'days' => $premiumDays]) }}@else{{ __('Premium unlocks the study chatbot and revision modules. The price and access period are shown on the Premium page before you pay.') }}@endif
@else
@if($premiumConfigured && config('payments.lifetime')){{ __('Premium is Rs :amount, a one-time payment for lifetime access, with no automatic renewal.', ['amount' => $premiumPrice]) }}@elseif($premiumConfigured){{ __('Premium is Rs :amount, a one-time payment for :days days of access, with no automatic renewal.', ['amount' => $premiumPrice, 'days' => $premiumDays]) }}@else{{ __('Premium pricing is not available right now. The price and access period will be shown before you pay.') }}@endif
@endif
