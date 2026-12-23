@if(config('demo.scenarios_enabled'))
<section class="card">
    <p><strong>{{ __('Reviewing the demo?') }}</strong> {{ __('Practice bookings are simulated and no real seat is reserved.') }} <a href="{{ route('learn.demo') }}">{{ __('Take the five-minute tour →') }}</a></p>
    <p><a class="button" href="{{ route('learn.lessons') }}">{{ __('See bookable practice courses') }}</a></p>
</section>
@endif
