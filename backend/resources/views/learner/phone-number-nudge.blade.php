@php($phoneNudgeUser = auth()->user())
{{-- Demo accounts are seeded without a phone number on purpose:
     never prompt a demo visitor to complete a throwaway profile. --}}
@if($phoneNudgeUser && ! $phoneNudgeUser->is_demo && $phoneNudgeUser->role !== 'Admin' && blank($phoneNudgeUser->phoneNumber) && ! request()->cookie('phone_number_nudge_dismissed_'.$phoneNudgeUser->id))
<section class="phone-number-nudge" aria-labelledby="phone-number-nudge-title">
<div>
<h2 id="phone-number-nudge-title">{{ __('Add your phone number') }}</h2>
<p>{{ __('Complete your profile by adding a phone number. You can also do this later in Account settings.') }}</p>
</div>
<div class="phone-number-nudge-actions">
<a class="button small" href="{{ route('learn.settings', ['edit' => 'phoneNumber']) }}#edit-phoneNumber">{{ __('Add phone number') }}</a>
<form action="{{ route('learn.settings.phone-number-nudge.dismiss') }}" method="post">@csrf<button class="button small secondary" type="submit">{{ __('Not now') }}</button></form>
</div>
</section>
@endif
