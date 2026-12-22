@extends('learner.layout')
@section('title',__($register?'Create an account':'Welcome back'))
@section('description', __($register?'Create a Learn to Drive account to save your practice and bookings.':'Sign in to Learn to Drive to continue your practice and bookings.'))
@section('content')
<div class="auth-panel card"><p class="eyebrow">{{ __('YOUR LEARNING JOURNEY') }}</p><h1>{{ __($register?'Let’s get started.':'Welcome back.') }}</h1><p>{{ isset($subtitle) ? __($subtitle) : __($register?'Save your practice results and keep in touch with our team.':'Sign in to continue practising.') }}</p>@include('learner.google-button')<p class="auth-divider">{{ __('or use your email') }}</p>@include('learner.auth-form')@unless($register)<p class="muted">{{ __('Administrators sign in here too, with their admin account.') }}</p>@endunless<p>@if($register){{ __('Already learning with us?') }} <a href="{{ route('learn.login') }}">{{ __('Sign in') }}</a>@else {{ __('New here?') }} <a href="{{ route('learn.register') }}">{{ __('Create an account') }}</a>@endif</p>@unless($register)<a href="{{ route('learn.password.request') }}">{{ __('Forgot password?') }}</a>@endunless</div>
@unless($register)@include('learner.demo-note')@endunless
@endsection
