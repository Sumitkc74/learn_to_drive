@extends('learner.layout')
@section('title',__('Report a problem'))
@section('content')
<div class="auth-panel card"><p class="eyebrow">{{ __('HELP US IMPROVE') }}</p><h1>{{ __('Report a problem') }}</h1><p>{{ __($label) }}</p><p class="muted">{{ __('Tell us what looks wrong. You do not need an account to send a report.') }}</p><form method="post" class="stack">@csrf<label>{{ __('What needs checking?') }}<textarea name="message" required maxlength="5000" rows="6" placeholder="{{ __('Tell us what seems incorrect or isn’t working.') }}">{{ old('message') }}</textarea></label>@guest<label>{{ __('Your email (optional, only if you want a reply)') }}<input type="email" name="email" maxlength="255" value="{{ old('email') }}" autocomplete="email"></label>@endguest<button class="button">{{ __('Send report →') }}</button></form><p class="muted">{{ __('This report includes a reference to the content, so the admin team can investigate.') }}</p></div>
@endsection
