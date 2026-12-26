<!doctype html>
<html lang="{{ app()->getLocale() }}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">@php($pageTitle = trim($__env->yieldContent('title', 'Learn to Drive')))
@php($pageDescription = trim($__env->yieldContent('description', __('Learn to Drive helps you prepare for Nepal’s driving licence exam with practice questions, traffic signs, and driving schools.'))))
<title>{{ $pageTitle === 'Learn to Drive' ? 'Learn to Drive' : $pageTitle.' · Learn to Drive' }}</title><meta name="description" content="{{ $pageDescription }}"><link rel="canonical" href="{{ url()->current() }}"><meta property="og:type" content="website"><meta property="og:site_name" content="Learn to Drive"><meta property="og:title" content="{{ $pageTitle === 'Learn to Drive' ? 'Learn to Drive' : $pageTitle.' · Learn to Drive' }}"><meta property="og:description" content="{{ $pageDescription }}"><meta property="og:url" content="{{ url()->current() }}"><link rel="icon" type="image/svg+xml" href="{{ asset('dist/img/logo.svg') }}"><link rel="manifest" href="/manifest.webmanifest"><link rel="apple-touch-icon" href="/icons/apple-touch-icon.png"><meta name="theme-color" content="#292929"><script>document.documentElement.classList.add('js');try{var t=localStorage.getItem('learner-theme');document.documentElement.dataset.theme=t?t:(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light')}catch(e){document.documentElement.dataset.theme='light'}</script><link rel="preload" as="style" href="{{ asset('css/learner.css').'?v='.filemtime(public_path('css/learner.css')) }}"><link rel="stylesheet" href="{{ asset('css/learner.css').'?v='.filemtime(public_path('css/learner.css')) }}"><style>.password-field{position:relative;display:block}
.password-field>input{padding-right:2.6rem}
.password-toggle{position:absolute;right:.35rem;top:50%;transform:translateY(-50%);border:0;background:transparent;cursor:pointer;font-size:1rem;line-height:1;padding:.35rem;opacity:.65;color:inherit;display:flex;align-items:center;justify-content:center}
.password-toggle svg{display:block;width:1.25rem;height:1.25rem}
.password-toggle:hover,.password-toggle:focus-visible{opacity:1}
.password-toggle.is-visible{opacity:1}</style>@yield('head')<script src="{{ asset('js/learner-theme.js').'?v='.filemtime(public_path('js/learner-theme.js')) }}" defer></script></head>
<body>@if(app()->environment('staging'))<p class="alert" role="note" style="margin:0;text-align:center">{{ __('Staging site for testing. Payments are simulated and data may be reset.') }}</p>@endif<a class="skip" href="#main">{{ __('Skip to content') }}</a><header class="header"><div class="nav-wrap"><button type="button" class="nav-toggle" data-nav-toggle aria-controls="main-nav" aria-expanded="false" aria-label="{{ __('Open menu') }}" data-open-label="{{ __('Open menu') }}" data-close-label="{{ __('Close menu') }}"><span aria-hidden="true"></span><span aria-hidden="true"></span><span aria-hidden="true"></span></button><a class="brand" href="{{ route(auth()->check() ? 'learn.account' : 'learn.home') }}"><img class="brand-logo" src="{{ asset('dist/img/logo.svg') }}" alt="" width="39" height="39"> Learn to Drive<span class="brand-tag">{{ __('NEPAL') }}</span></a><nav class="main-nav" id="main-nav" aria-label="{{ __('Main navigation') }}">
@php($libraryActive=request()->routeIs('learn.library.home') || (request()->routeIs('learn.library','learn.detail') && request()->route('type')!=='notice'))
@auth
<a href="{{ route('learn.account') }}" @if(request()->routeIs('learn.account')) aria-current="page" @endif>{{ __('My learning') }}</a>
@else
<a href="{{ route('learn.home') }}">{{ __('Home') }}</a>
@endauth
<a href="{{ route('learn.library.home') }}" @if($libraryActive) aria-current="page" @endif>{{ __('Library') }}</a>
<a href="{{ route('learn.schools') }}" @if(request()->routeIs('learn.schools')) aria-current="page" @endif>{{ __('Find schools') }}</a>
<a href="{{ route('learn.practice') }}" @if(request()->routeIs('learn.practice','learn.practice.*','learn.flashcards')) aria-current="page" @endif>{{ __('Practice') }}</a>
<a href="{{ route('learn.library','notice') }}" @if(request()->route('type')==='notice') aria-current="page" @endif>{{ __('Notices') }}</a>
@guest
<a href="{{ route('learn.premium') }}" @if(request()->routeIs('learn.premium','learn.premium.*')) aria-current="page" @endif>{{ __('Plans') }}</a>
@endguest
@auth
@if(auth()->user()->role==='Admin')<a href="{{ route('adminDashboard') }}">{{ __('Admin dashboard') }}</a>@endif
@if(auth()->user()->is_active && auth()->user()->schoolMembershipsForStaff()->whereHas('school', fn ($q) => $q->where('status', 'Approved'))->exists())
<a href="{{ route('learn.school.dashboard') }}" @if(request()->routeIs('learn.school.*')) aria-current="page" @endif>{{ __('My school') }}</a>
@endif

<details class="account-menu">
<summary @if(request()->routeIs('learn.settings','learn.settings.*','learn.premium','learn.premium.*','learn.payments*','learn.support*','learn.report')) class="account-menu-active" @endif>{{ __('Account') }} <span aria-hidden="true">▾</span></summary>
<div class="account-menu-panel"><span class="account-menu-name">{{ auth()->user()->name }}</span><a href="{{ route('learn.settings') }}" @if(request()->routeIs('learn.settings','learn.settings.*')) aria-current="page" @endif>{{ __('Account settings') }}</a><a href="{{ route('learn.premium') }}" @if(request()->routeIs('learn.premium','learn.premium.*','learn.payments*')) aria-current="page" @endif>{{ __('Premium') }}</a>
<a href="{{ route('learn.lessons.bookings') }}">{{ __('My driving bookings') }}</a>
<a href="{{ route('learn.school.centre') }}">{{ __('School centre') }}</a>
<a href="{{ route('learn.support') }}" @if(request()->routeIs('learn.support*','learn.report')) aria-current="page" @endif>{{ __('Help & feedback') }}</a><form action="{{ route('learn.logout') }}" method="post">@csrf<button type="submit">{{ __('Sign out') }}</button></form></div>
</details>
@else
<a class="button small" href="{{ route('learn.login') }}" data-auth-open="signin">{{ __('Sign in') }}</a>
@endauth
</nav><div class="nav-actions">@include('learner.notifications-bell')
<button type="button" class="theme-toggle" data-theme-toggle aria-label="{{ __('Toggle dark mode') }}" title="{{ __('Toggle dark mode') }}"><span aria-hidden="true">◐</span></button>@include('learner.language-switch')</div></div><div class="nav-overlay" data-nav-overlay hidden></div></header>
<main id="main" class="container">@if(session('success'))<div class="alert" role="status">{{ __(session('success')) }}</div>@endif @if(session('error'))<div class="alert error" role="alert">{{ __(session('error')) }}</div>@endif @if($errors->any())<div class="alert error" role="alert"><strong>{{ __('Please check the following:') }}</strong><ul>@foreach($errors->all() as $error)<li>{{ __($error) }}</li>@endforeach</ul></div>@endif @auth @if(session('mobile_login_id'))<p class="alert"><a href="{{ route('learn.mobile.connect',session('mobile_login_id')) }}">{{ __('Review pending mobile sign-in') }}</a></p>@endif @endauth @if(session('mobile_return_available') || session('mobile_login_id'))<p><a href="learntodrive://return">{{ __('Return to mobile app') }}</a></p>@endif @yield('content')</main>
<footer class="container footer"><div><strong>Learn to Drive</strong><p>{{ __('Small steps. Safer journeys.') }}</p></div><div>@guest<a href="{{ route('learn.support') }}">{{ __('Help & feedback') }}</a>@endguest<a href="{{ route('learn.terms') }}">{{ __('Terms and Conditions') }}</a><a href="{{ route('learn.privacy') }}">{{ __('Privacy Policy') }}</a><a href="{{ route('learn.cookies') }}">{{ __('Cookie Policy') }}</a><a href="{{ route('learn.changelog') }}">{{ __('Changelog') }}</a></div><p>{{ __('Learn to Drive is an independent study aid. It is not provided by the Government of Nepal or the Department of Transport Management. Official pool questions come from the DoTM 2082-83 collection; other practice questions are written for study and may not be the same as the real exam questions. Check official notices for current exam requirements.') }}</p></footer>@guest @unless(request()->routeIs('learn.login','learn.register')) @include('learner.auth-dialogs') @endunless @endguest
@if(auth()->check() && auth()->user()->hasPremium() && !request()->routeIs('learn.premium.chat','learn.mfa.*'))
@include('learner.chat-widget')
@endif
<script src="{{ asset('js/learner-auth.js').'?v='.filemtime(public_path('js/learner-auth.js')) }}" defer></script><script src="{{ asset('js/learner-navigation.js').'?v='.filemtime(public_path('js/learner-navigation.js')) }}" defer></script><script src="{{ asset('js/password-toggle.js').'?v='.filemtime(public_path('js/password-toggle.js')) }}" defer></script><script src="{{ asset('js/submit-once.js').'?v='.filemtime(public_path('js/submit-once.js')) }}" defer></script><script src="{{ asset('js/learner-skeleton.js').'?v='.filemtime(public_path('js/learner-skeleton.js')) }}" defer></script><script>if('serviceWorker' in navigator){window.addEventListener('load',()=>navigator.serviceWorker.register('/sw.js').catch(()=>{}))}</script></body></html>
