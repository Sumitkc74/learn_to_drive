@extends('learner.layout')
@section('title',__('Privacy Policy'))
@section('description', __('How Learn to Drive collects, uses, and protects your data.'))
@section('content')
<div class="page-heading"><p class="eyebrow">{{ __('YOUR DATA, IN PLAIN WORDS') }}</p><h1>{{ __('Privacy Policy') }}</h1><p class="lead">{{ __('This policy explains what data Learn to Drive collects, why we collect it, who else sees it, and how to ask for it to be corrected or deleted.') }}</p></div>
<div class="card"><div class="prose">
<h2 class="legal-heading">{{ __('Who runs this service') }}</h2>
<p>{{ __('Learn to Drive is run by Sumit K C, an individual developer, not by a driving school or a government body. For privacy questions, contact us through the Help & feedback page.') }}</p>
<h2 class="legal-heading">{{ __('1. What we collect') }}</h2>
<p>{{ __('Account details: your name, email address, phone number, and password. Your password is stored scrambled so it cannot be read back. If you upload a profile photo, we keep that too.') }}</p>
<p>{{ __('Learning activity: your practice attempts and scores, mock exam results, saved bookmarks, and the notices you have read.') }}</p>
<p>{{ __('Bookings: your lesson bookings, waitlist entries, and private session requests.') }}</p>
<p>{{ __('Support messages and reports you send us through the Help & feedback page.') }}</p>
<h2 class="legal-heading">{{ __('2. Why we collect it') }}</h2>
<p>{{ __('We use your account details to create and run your account and to sign you in. We use your learning activity to show your progress and to build revision from the topics you got wrong. We use your bookings to arrange lessons with driving schools. We use your support messages to answer you. We use your photo for your profile and, for schools, for their public page.') }}</p>
<h2 class="legal-heading">{{ __('3. Who else sees your data') }}</h2>
<p>{{ __('Google Sign-In, only if you use it: Google shares your name and verified email address with us so we can create your account.') }}</p>
<p>{{ __('Cloudflare R2: profile and school photos and uploaded learning files are stored there.') }}</p>
<p>{{ __('Hosting and database: the app is hosted on Northflank and its database is hosted by Aiven. They process your data only to run the service.') }}</p>
<p>{{ __('Gemini, Google’s AI service: your study-chat questions, wrong-answer explanation requests, and content we send for screening and translation.') }}</p>
<p>{{ __('Map providers: school maps load map tiles from OpenStreetMap (tile.openstreetmap.de), with Esri World Street Map as a backup if those tiles fail. Loading a map shares your IP address and the map area you view with that provider; no account details are sent.') }}</p>
<p>{{ __('YouTube: tutorial videos play through YouTube’s privacy-enhanced embed.') }}</p>
<p>{{ __('Resend: verification, password-recovery, and other account emails are sent through Resend.') }}</p>
@php($offer=app(\App\Services\PremiumOffer::class))@if($offer->checkoutAvailable())<p>{{ __('Payments: Premium can be paid online through Khalti or eSewa where the Premium page shows checkout; they see the payment details needed to complete that payment. Manual and practice-mode payments collect no card or wallet details here.') }}</p>@elseif($offer->manualAvailable())<p>{{ __('Payments: Premium and school payments are currently manual or simulated in practice mode, so no card or wallet details are collected. Khalti and eSewa would only see payment details if online checkout opens and you choose to pay through them.') }}</p>@else<p>{{ __('Payments: Premium payment is not available right now, so no card or wallet details are collected for it. School practice-mode payments are simulated.') }}</p>@endif
<p>{{ __('Practice mode: some schools run in practice mode. Practice bookings and simulated payments update your account and notifications only; they do not reserve a real seat, contact a school, or move real money.') }}</p>
<h2 class="legal-heading">{{ __('4. Minimum age') }}</h2>
<p>{{ __('You must be at least 16 years old to create an account. In Nepal, the minimum licence age is 16 for Category A (motorcycle) and Category K (scooter or moped), 18 for Category B (car, jeep, or van), and 21 for heavy vehicles.') }}</p>
<h2 class="legal-heading">{{ __('5. Asking for your data to be corrected or deleted') }}</h2>
<p>{{ __('If you want your data corrected or deleted, open a support ticket and tell us what to change or delete.') }} <a href="{{ route('learn.support') }}">{{ __('Open a support ticket') }}</a></p>
<p>{{ __('If you cannot sign in, use the public deletion request form instead. We will contact you at the email you give us to verify the request before deleting anything.') }} <a href="{{ route('learn.data-deletion') }}">{{ __('Request data deletion without signing in') }}</a></p>
<h2 class="legal-heading">{{ __('6. How long we keep data') }}</h2>
<p>{{ __('Account, learning, booking, and payment records are kept while your account exists, so your progress and receipts stay available. If you ask us to delete your account, we delete these records; payment records we must keep for accounting may be kept longer, without your learning activity.') }}</p>
<p>{{ __('Some records are deleted automatically: demo accounts and their private demo copies after 24 hours, password-reset tokens after 7 days, idle sign-in sessions and failed background jobs after 30 days, read notifications and Premium study-chat turns after 180 days, and AI usage logs (provider, model, and status only, no prompt text) after 365 days.') }}</p>
<h2 class="legal-heading">{{ __('7. Cookies') }}</h2>
<p>{{ __('We use a small number of cookies that are needed for the site to work, such as keeping you signed in and remembering your language. See our') }} <a href="{{ route('learn.cookies') }}">{{ __('Cookie Policy') }}</a>.</p>
<h2 class="legal-heading">{{ __('8. Changes to this policy') }}</h2>
<p>{{ __('We may update this policy when the service changes. The current version always applies; the date of the last update is shown below.') }}</p>
<p class="muted">{{ __('Last updated: December 2026.') }}</p>
</div></div>
@endsection
