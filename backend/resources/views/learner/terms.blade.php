@extends('learner.layout')
@section('title',__('Terms and Conditions'))
@section('description', __('The terms for using Learn to Drive.'))
@section('content')
<div class="page-heading"><p class="eyebrow">{{ __('THE FINE PRINT, IN PLAIN WORDS') }}</p><h1>{{ __('Terms and Conditions') }}</h1><p class="lead">{{ __('These terms explain how Learn to Drive works and what we expect from each other. By creating an account, you agree to them.') }}</p><p>{{ __('Our Privacy Policy explains what data we collect and how to ask for it to be corrected or deleted.') }} <a href="{{ route('learn.privacy') }}">{{ __('Read the Privacy Policy') }}</a></p></div>
<div class="card"><div class="prose">
<h2 class="legal-heading">{{ __('1. What this service is') }}</h2>
<p>{{ __('Learn to Drive is a study app for Nepal’s driving licence exam. It offers a learning library, practice questions, mock exams, driving-school discovery and lesson booking, and an optional Premium plan with a study chatbot and revision modules.') }}</p>
<h2 class="legal-heading">{{ __('2. A study aid, not official material') }}</h2>
<p>{{ __('Our explanations are study aids. Official pool questions are reproduced from the Department of Transport Management 2082-83 question collection published at dotm.gov.np; other questions are written for this app. Learn to Drive is not endorsed by DoTM. Exam rules, fees and requirements change; always check the current official notices before you apply or sit an exam.') }}</p>
<h2 class="legal-heading">{{ __('3. Your account') }}</h2>
<p>{{ __('Give accurate details when you register, keep your password safe, and do not share your account. One account per person. You are responsible for what happens under your account.') }}</p>
<p>{{ __('You must be at least 16 years old to create an account. In Nepal, the minimum licence age is 16 for Category A (motorcycle) and Category K (scooter or moped), 18 for Category B (car, jeep, or van), and 21 for heavy vehicles.') }}</p>
<h2 class="legal-heading">{{ __('4. Premium') }}</h2>
<p>@include('learner.premium-price', ['variant' => 'terms']) {{ __('Pay only through the options shown on the Premium page. Where manual payment is shown, pay to the account or wallet details on that page, submit your transaction reference and payment details, and keep your receipt. Premium starts only after an admin reviews and approves a manual payment. If the Premium page labels payment as demo, simulated, or test accounts, do not send real money. There is no automatic renewal. If something goes wrong with a real payment, contact support and we will look into a refund.') }}</p>
<h2 class="legal-heading">{{ __('5. Practice mode and payments') }}</h2>
<p>{{ __('Some schools run in practice mode. Practice bookings and simulated payments do not reserve a real seat, contact a school, or move real money. Where manual payment is offered, follow the payment details shown at checkout and keep your receipt until the school or we confirm it. Online checkout is available only where the Premium or booking page shows it.') }}</p>
<h2 class="legal-heading">{{ __('6. School lessons') }}</h2>
<p>{{ __('Lesson times, prices and availability are set by the driving school, not by us. Booking a lesson is an arrangement between you and the school; we cannot guarantee a time slot or a vehicle.') }}</p>
<h2 class="legal-heading">{{ __('7. Acceptable use') }}</h2>
<p>{{ __('Use the app for learning. Do not abuse the service, copy or resell its content, misuse the AI chatbot, or interfere with other learners or schools.') }}</p>
<h2 class="legal-heading">{{ __('8. Liability') }}</h2>
<p>{{ __('The service is provided as-is for study purposes. We do our best to keep it accurate and available, but we are not liable for exam results, lesson changes, or losses from using the app.') }}</p>
<h2 class="legal-heading">{{ __('9. Changes to these terms') }}</h2>
<p>{{ __('We may update these terms when the service changes. The current version always applies; the date of the last update is shown below.') }}</p>
<p class="muted">{{ __('Last updated: December 2026.') }}</p>
</div></div>
@endsection
