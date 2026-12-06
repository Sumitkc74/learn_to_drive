@if(!empty($forcePractice) || !isset($school) || $school === null || ($school->booking_mode ?? 'practice') !== 'live')
<p class="alert" role="note">{{ __('Practice mode. This action updates your account and notifications. Payments are simulated, and practice bookings do not reserve a real seat or contact a school.') }}</p>
@endif
