@extends('learner.layout')
@section('title',__('Payment history'))
@section('content')
<div class="page-heading"><a href="{{ route('learn.premium') }}">{{ __('← Premium') }}</a><h1>{{ __('Payment history') }}</h1><p>{{ __('View your purchases and check interrupted payments.') }} {{ __('Dates are Nepal time (GMT+5:45).') }}</p></div><section class="card">@forelse($payments as $payment)<a class="notice-row" href="{{ route('learn.payments.show',$payment) }}"><span>{{ $payment->created_at->copy()->timezone('Asia/Kathmandu')->locale(app()->getLocale())->translatedFormat('d M Y') }}</span><strong>{{ __('NPR') }} {{ number_format($payment->amount_paisa/100,2) }} · {{ ucfirst($payment->gateway) }} {{ $payment->live?'':__('(test)') }}</strong><span>{{ __($payment->status) }} →
@if($payment->status === 'Pending' && $payment->gateway === 'manual')
{{ __('Next: the admin team reviews it. No action needed; do not pay again.') }}
@elseif($payment->status === 'Pending')
{{ __('Next: payment is checked automatically. No action needed; do not pay again.') }}
@elseif($payment->status === 'Paid' && ($payment->access_days === 0 || $payment->access_until?->isFuture()))
{{ __('Next: no action needed. Premium is active.') }}
@elseif($payment->status === 'Paid')
{{ __('Next: renew Premium from the Premium page if you still want access.') }}
@elseif($payment->status === 'Refunded')
{{ __('Next: no action needed. This payment was refunded.') }}
@elseif($payment->status === 'RefundRequested')
{{ __('Next: no action needed. A refund is being processed.') }}
@elseif($payment->status === 'Rejected')
{{ __('Next: submit a new manual payment from the Premium page if you still want Premium.') }}
@elseif($payment->status === 'Initiation failed')
{{ __('Next: try checkout again from the Premium page. No Premium access was added.') }}
@else
{{ __('Next: no action needed.') }}
@endif
</span></a>@empty<p>{{ __('No payment attempts yet.') }}</p>@endforelse{{ $payments->links('pagination::simple-default') }}</section>
@endsection
