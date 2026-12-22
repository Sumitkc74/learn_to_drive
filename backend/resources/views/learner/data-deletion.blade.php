@extends('learner.layout')
@section('title',__('Request data deletion'))
@section('description', __('Request deletion of your Learn to Drive account data.'))
@section('content')
<div class="page-heading"><p class="eyebrow">{{ __('YOUR DATA, IN PLAIN WORDS') }}</p><h1>{{ __('Request data deletion') }}</h1><p class="lead">{{ __('Use this form if you cannot sign in. Tell us the email on your account and what you want deleted. We will contact you at that email to verify the request before deleting anything.') }}</p></div>
<section class="card"><form method="post" class="stack" action="{{ route('learn.data-deletion.store') }}">@csrf
<label>{{ __('Email address') }}<input type="email" name="email" required maxlength="255" autocomplete="email" value="{{ old('email') }}"></label>
<label>{{ __('What should we delete?') }}<textarea name="details" required maxlength="5000" rows="6">{{ old('details') }}</textarea></label>
<label aria-hidden="true" style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden">{{ __('Website') }}<input name="website" tabindex="-1" autocomplete="off"></label>
<button class="button">{{ __('Send deletion request') }}</button></form>
<p>{{ __('If you can sign in, you can also') }} <a href="{{ route('learn.support') }}">{{ __('open a support ticket') }}</a>.</p></section>
@endsection
