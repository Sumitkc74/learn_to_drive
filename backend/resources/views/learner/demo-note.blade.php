@if(config('demo.scenarios_enabled'))
<section class="card">
    <p><strong>{{ __('Reviewing the demo?') }}</strong> {{ __('A practice course is kept bookable for reviewers, with simulated payments and no real seat reserved. If the sample data looks used, an administrator can reset it from the admin dashboard.') }}</p>
    <p><a class="button" href="{{ route('learn.lessons') }}">{{ __('See bookable practice courses') }}</a></p>
</section>
@endif
